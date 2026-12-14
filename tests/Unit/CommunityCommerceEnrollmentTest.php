<?php

namespace Tests\Unit;

use App\Contracts\CommunityCommerceAuthority;
use App\Models\User;
use App\Platform\Commerce\CommunityCommerceEnrollment;
use App\Platform\Commerce\CommunityCommerceProtocol as Protocol;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use App\Platform\Modules\BillingLicenseDelivery;
use App\Platform\Modules\CommunityExtensionOffers;
use App\Platform\Modules\PurchasedLicenseDelivery;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommunityCommerceEnrollmentTest extends TestCase
{
    private const CENTRAL = 'https://platform.aiblue.dev';

    private const SITE = 'https://installation.example.test:18443';

    private string $directory;

    private string $installation;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/aiblue-existing-installation-'.Str::uuid();
        mkdir($this->directory, 0700);
        $this->installation = (string) Str::uuid();
        $this->keyFile = $this->directory.'/commerce-delivery.key';
        $this->app->instance('env', 'production');
        config([
            'installer.path' => $this->directory,
            'database.connections.migrator.password' => null,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'ai.installation_id' => $this->installation,
            'app.url' => self::SITE,
            'official_modules.commerce_origin' => null,
            'official_modules.commerce_catalog_mode' => null,
            'official_modules.delivery_key_file' => $this->keyFile,
        ]);
        app(CommunityDeliveryIdentity::class)->prepare();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_existing_sealed_installation_enrolls_its_original_identity_before_catalog_activation(): void
    {
        touch($this->directory.'/sealed');
        $keySha = hash_file('sha256', $this->keyFile);
        $pending = (string) Str::uuid();
        Http::fake([self::CENTRAL.Protocol::ENROLLMENT => Http::sequence()
            ->push(['status' => 'pending', 'enrollment_id' => $pending], 202)
            ->push(['status' => 'verified', 'enrollment_id' => $pending], 200)]);
        $operator = new User;
        $operator->forceFill(['id' => 1, 'is_operator' => true, 'account_status' => 'active',
            'email_verified_at' => now(), 'two_factor_confirmed_at' => null]);

        $token = Str::random(40);
        $this->actingAs($operator)->withSession(['_token' => $token, 'auth.password_confirmed_at' => time()]);
        $this->postJson('/settings/extensions/commerce-enrollment', ['_token' => $token])->assertRedirect('/settings/security');
        Http::assertNothingSent();
        $operator->two_factor_confirmed_at = now();
        $this->postJson('/settings/extensions/commerce-enrollment', ['_token' => $token])->assertAccepted()
            ->assertExactJson(['status' => 'pending', 'enrollment_id' => $pending,
                'pairing_url' => self::CENTRAL.'/official-store/community-enroll#'.$pending]);
        $this->postJson('/settings/extensions/commerce-enrollment', ['_token' => $token])->assertOk()
            ->assertExactJson(['status' => 'verified', 'enrollment_id' => $pending]);

        $key = app(CommunityDeliveryIdentity::class)->key();
        $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($key));
        sodium_memzero($key);
        Http::assertSent(fn (Request $request) => $request->url() === self::CENTRAL.Protocol::ENROLLMENT
            && $request->data() === ['installation' => $this->installation, 'origin' => self::SITE, 'delivery_key' => $public]);
        Http::assertSentCount(2);
        $this->assertSame($keySha, hash_file('sha256', $this->keyFile));
        $this->assertSame($this->installation, config('ai.installation_id'));
        $this->assertNull(config('official_modules.commerce_origin'));
    }

    public function test_implicit_origin_requires_sealed_community_installation_and_respects_explicit_disable(): void
    {
        $enrollment = app(CommunityCommerceEnrollment::class);
        $this->assertNull($enrollment->origin());
        touch($this->directory.'/sealed');
        $this->assertSame(self::CENTRAL, $enrollment->origin());
        config(['official_modules.commerce_origin' => '']);
        $this->assertNull($enrollment->origin());
        config(['official_modules.commerce_origin' => 'https://store.example.test']);
        $this->assertSame('https://store.example.test', $enrollment->origin());
        config(['official_modules.commerce_origin' => null, 'app.url' => 'http://localhost:8093']);
        $this->assertNull($enrollment->origin());
        config(['app.url' => self::SITE]);
        $this->mock(CommunityCommerceAuthority::class);
        $this->assertNull($enrollment->origin());
    }

    public function test_existing_installation_uses_same_central_for_delivery_and_opt_in_catalog(): void
    {
        touch($this->directory.'/sealed');
        $order = (string) Str::uuid();
        $catalog = self::CENTRAL.Protocol::CATALOG.'?installation='.$this->installation;
        $delivery = self::CENTRAL.'/official-store/delivery/billing';
        Http::fake([
            $catalog => Http::response(['schema' => 'aiblue.community-offers.v1',
                'installation' => $this->installation, 'mode' => 'sandbox', 'offers' => []]),
            $delivery => Http::response([], 202),
        ]);
        $offers = app(CommunityExtensionOffers::class);
        $this->assertNull($offers->available());
        Http::assertNothingSent();

        $this->assertNull(app(PurchasedLicenseDelivery::class)->fetch($order));
        $secret = app(CommunityDeliveryIdentity::class)->key();
        $public = sodium_crypto_sign_publickey_from_secretkey($secret);
        sodium_memzero($secret);
        Http::assertSent(function (Request $request) use ($delivery, $order, $public) {
            $data = $request->data();
            if ($request->url() !== $delivery || $request->method() !== 'POST'
                || $data['installation'] !== $this->installation || $data['order'] !== $order) {
                return false;
            }

            return sodium_crypto_sign_verify_detached(base64_decode($data['signature'], true),
                BillingLicenseDelivery::message($this->installation, $order, $data['time'], $data['nonce']), $public);
        });
        config(['official_modules.commerce_catalog_mode' => 'sandbox']);
        $this->assertSame([], $offers->available());
        Http::assertSent(fn (Request $request) => $request->url() === $catalog && $request->method() === 'GET');
        Http::assertSentCount(2);
    }
}
