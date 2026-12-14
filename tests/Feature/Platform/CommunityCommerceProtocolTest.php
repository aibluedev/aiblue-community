<?php

namespace Tests\Feature\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Models\User;
use App\Platform\Commerce\CommunityCommerceEnrollment;
use App\Platform\Commerce\CommunityCommerceProtocol as Protocol;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommunityCommerceProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const INSTALLATION = '278147bb-de91-42fe-9490-1d3195f27893';

    private const OFFER = 'a5aba8eb-b05d-4cb4-9e63-5af7189d02e7';

    private string $secretKey;

    private string $publicKey;

    private string $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $key = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($key);
        $this->publicKey = base64_encode(sodium_crypto_sign_publickey($key));
        $this->catalog = Protocol::CATALOG.'?installation='.self::INSTALLATION;
    }

    public function test_installation_origin_rejects_ports_outside_http_range(): void
    {
        $this->assertTrue(Protocol::installationOrigin('https://example.test'));
        $this->assertTrue(Protocol::installationOrigin('https://example.test:65535'));
        $this->assertTrue(Protocol::installationOrigin('http://localhost:1'));
        $this->assertFalse(Protocol::installationOrigin('https://example.test:0'));
        $this->assertFalse(Protocol::installationOrigin('https://example.test:65536'));
        $this->assertFalse(Protocol::installationOrigin('http://localhost:99999'));
    }

    public function test_standalone_does_not_serve_first_party_commerce(): void
    {
        $this->getJson($this->catalog)->assertNotFound();
        $this->postJson(Protocol::ENROLLMENT)->assertNotFound();
    }

    public function test_verified_installation_sees_only_current_billing_offer_and_nonce_cannot_replay(): void
    {
        $authority = $this->mock(CommunityCommerceAuthority::class);
        $authority->shouldReceive('verifiedDeliveryKey')->with(self::INSTALLATION)->twice()->andReturn($this->publicKey);
        $offer = ['offer_id' => self::OFFER, 'product_id' => 'official.billing', 'amount' => 11900, 'currency' => 'USD',
            'cadence' => 'one_time', 'expires_at' => time() + 3600];
        $authority->shouldReceive('catalog')->with(self::INSTALLATION, $this->publicKey)->once()->andReturn([
            'mode' => 'sandbox', 'offers' => [
                [...$offer, 'private_reference' => 'remove from public projection'],
                [...$offer, 'offer_id' => (string) Str::uuid(), 'expires_at' => time() - 100],
            ],
        ]);
        $headers = $this->proof(fn ($timestamp, $nonce) => Protocol::catalogMessage(self::INSTALLATION, $timestamp, $nonce));
        $this->getJson($this->catalog, $headers)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['schema' => 'aiblue.community-offers.v1', 'installation' => self::INSTALLATION, 'mode' => 'sandbox', 'offers' => [$offer]]);
        $this->getJson($this->catalog, $headers)->assertForbidden();
    }

    public function test_optional_test_action_projection_is_bound_and_invalid_metadata_preserves_the_legacy_offer_only(): void
    {
        // Synthetic authority metadata, never real qualification, licensing or payment.
        config(['app.url' => 'https://catalog.example.test']);
        $expiry = time() + 300;
        $offer = ['offer_id' => self::OFFER, 'product_id' => 'official.billing', 'amount' => 11900, 'currency' => 'USD', 'cadence' => 'one_time', 'expires_at' => $expiry];
        $subject = ['offer_id' => self::OFFER, 'product_id' => 'official.billing', 'amount' => 11900, 'currency' => 'USD', 'months' => null, 'checkout_url' => 'https://catalog.example.test/official-store/offers/'.self::OFFER.'?installation='.self::INSTALLATION, 'action' => 'buy', 'mode' => 'sandbox', 'expires_at' => $expiry];
        $action = ['schema' => 'aiblue.offer-action.v1', 'subject' => $subject, 'binding_sha256' => hash('sha256', json_encode($subject, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 'qualification' => ['state' => 'accepted', 'receipt_sha256' => hash('sha256', 'SYNTHETIC_TEST_ONLY_QUALIFICATION')]];
        $invalid = [...$action, 'private_reference' => 'MUST_NOT_LEAVE_AUTHORITY'];
        $authority = $this->mock(CommunityCommerceAuthority::class);
        $authority->shouldReceive('verifiedDeliveryKey')->with(self::INSTALLATION)->twice()->andReturn($this->publicKey);
        $authority->shouldReceive('catalog')->with(self::INSTALLATION, $this->publicKey)->twice()->andReturn(
            ['mode' => 'sandbox', 'offers' => [[...$offer, 'purchase_action' => $action]]],
            ['mode' => 'sandbox', 'offers' => [[...$offer, 'purchase_action' => $invalid]]],
        );
        $headers = fn () => $this->proof(fn ($timestamp, $nonce) => Protocol::catalogMessage(self::INSTALLATION, $timestamp, $nonce));
        $this->getJson($this->catalog, $headers())->assertOk()->assertExactJson(['schema' => 'aiblue.community-offers.v1', 'installation' => self::INSTALLATION, 'mode' => 'sandbox', 'offers' => [[...$offer, 'purchase_action' => $action]]]);
        $response = $this->getJson($this->catalog, $headers())->assertOk()->assertExactJson(['schema' => 'aiblue.community-offers.v1', 'installation' => self::INSTALLATION, 'mode' => 'sandbox', 'offers' => [$offer]]);
        $this->assertStringNotContainsString('MUST_NOT_LEAVE_AUTHORITY', $response->getContent());
    }

    public function test_catalog_rejects_expired_wrong_selector_and_wrong_key(): void
    {
        $authority = $this->mock(CommunityCommerceAuthority::class);
        $authority->shouldReceive('verifiedDeliveryKey')->with(self::INSTALLATION)->twice()->andReturn($this->publicKey);
        $authority->shouldReceive('catalog')->never();
        $message = fn ($timestamp, $nonce) => Protocol::catalogMessage(self::INSTALLATION, $timestamp, $nonce);
        $this->getJson($this->catalog.'&extra=1', $this->proof($message))->assertForbidden();
        $this->getJson($this->catalog, $this->proof($message, time() - 100))->assertForbidden();
        $foreign = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->getJson($this->catalog, $this->proof($message, key: $foreign))->assertForbidden();
    }

    public function test_enrollment_stages_valid_proof_but_cannot_retarget_or_grant_catalog_access(): void
    {
        $authority = $this->mock(CommunityCommerceAuthority::class);
        $origin = 'http://localhost:8093';
        $id = (string) Str::uuid();
        $authority->shouldReceive('stageEnrollment')->with(self::INSTALLATION, $origin, $this->publicKey)->once()
            ->andReturn(['status' => 'pending', 'enrollment_id' => $id, 'pairing_available' => false]);
        $authority->shouldReceive('verifiedDeliveryKey')->with(self::INSTALLATION)->once()->andReturnNull();
        $request = ['installation' => self::INSTALLATION, 'origin' => $origin, 'delivery_key' => $this->publicKey];
        $headers = $this->proof(fn ($time, $nonce) => Protocol::enrollmentMessage(self::INSTALLATION, $origin, $this->publicKey, $time, $nonce));
        $this->postJson(Protocol::ENROLLMENT, [...$request, 'origin' => 'https://different.example.test'], $headers)->assertForbidden();
        $this->postJson(Protocol::ENROLLMENT, $request, $headers)->assertAccepted()->assertExactJson(['status' => 'pending', 'enrollment_id' => $id, 'pairing_available' => false]);
        $this->postJson(Protocol::ENROLLMENT, $request, $headers)->assertForbidden();
        $this->getJson($this->catalog, $this->proof(fn ($time, $nonce) => Protocol::catalogMessage(self::INSTALLATION, $time, $nonce)))->assertForbidden();
    }

    public function test_local_enrollment_sends_only_its_bootstrapped_identity_and_checks_the_response(): void
    {
        $directory = sys_get_temp_dir().'/aiblue-commerce-test-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $file = $directory.'/commerce-delivery.key';
            config(['installer.path' => $directory, 'ai.installation_id' => self::INSTALLATION,
                'official_modules.delivery_key_file' => $file, 'app.url' => 'https://installation.example.test',
                'official_modules.commerce_origin' => 'https://store.example.test']);
            $identity = app(CommunityDeliveryIdentity::class);
            $identity->prepare();
            Http::preventStrayRequests();
            Http::fake(['https://store.example.test'.Protocol::ENROLLMENT => Http::sequence()
                ->push(['status' => 'pending', 'enrollment_id' => self::OFFER], 202)
                ->push(['status' => 'pending', 'enrollment_id' => self::OFFER, 'pairing_available' => false], 202)]);
            $this->assertSame(['status' => 'pending', 'enrollment_id' => self::OFFER], app(CommunityCommerceEnrollment::class)->stage($identity));
            Http::assertSent(function (Request $request) use ($identity) {
                $key = sodium_crypto_sign_publickey_from_secretkey($identity->key());
                $data = $request->data();
                $message = Protocol::enrollmentMessage(self::INSTALLATION, config('app.url'), base64_encode($key),
                    $request->header('X-AiBlue-Time')[0], $request->header('X-AiBlue-Nonce')[0]);

                return $request->url() === 'https://store.example.test'.Protocol::ENROLLMENT
                    && $data === ['installation' => self::INSTALLATION, 'origin' => config('app.url'), 'delivery_key' => base64_encode($key)]
                    && sodium_crypto_sign_verify_detached(base64_decode($request->header('X-AiBlue-Signature')[0], true), $message, $key);
            });
            $this->postJson('/settings/extensions/commerce-enrollment')->assertUnauthorized();
            $operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
            $this->actingAs($operator)->withSession(['auth.password_confirmed_at' => time()]);
            $this->postJson('/settings/extensions/commerce-enrollment')->assertAccepted()
                ->assertJsonPath('status', 'pending')->assertJsonMissingPath('pairing_url');
            Http::assertSentCount(2);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function proof(callable $message, ?int $timestamp = null, ?string $key = null): array
    {
        $timestamp = (string) ($timestamp ?? time());
        $nonce = bin2hex(random_bytes(16));

        return ['X-AiBlue-Time' => $timestamp, 'X-AiBlue-Nonce' => $nonce,
            'X-AiBlue-Signature' => base64_encode(sodium_crypto_sign_detached($message($timestamp, $nonce), $key ?? $this->secretKey))];
    }
}
