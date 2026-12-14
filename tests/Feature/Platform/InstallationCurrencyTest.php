<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Credits\CreditSettings;
use App\Platform\Identity\PaymentEvents;
use App\Platform\Installation\CommercialSettings;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class InstallationCurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time(), 'locale' => 'pt_BR']);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    public function test_operator_saves_reloads_and_audits_default_without_converting_existing_prices_or_events(): void
    {
        $policy = app(CreditSettings::class)->publishPolicy(['name' => 'SIMULATED original EUR BYOK policy', 'kind' => 'byok', 'debit_enabled' => false, 'authorized' => true, 'currency' => 'EUR', 'rounding' => 'ceil', 'credit_value' => '0.000000001', 'max_credits_per_attempt' => 100, 'account_scope' => 'installation', 'waive_free' => true, 'excluded_costs' => [], 'effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String()]);
        $payment = app(PaymentEvents::class)->record(['schema_version' => 1, 'provider' => 'synthetic', 'external_id' => 'SIMULATED-record-only', 'type' => 'payment.reported', 'user_id' => $this->operator->id, 'scope' => 'installation', 'amount_minor' => 997, 'currency' => 'JPY']);
        $beforePolicy = json_encode(DB::table('credit_pricing_policies')->where('id', $policy)->first(), JSON_THROW_ON_ERROR);
        $beforePayment = json_encode(DB::table('foundation_payment_events')->where('id', $payment)->first(), JSON_THROW_ON_ERROR);
        $settings = app(CommercialSettings::class)->configuration();
        $this->assertSame('USD', $settings['default_currency']);
        $this->put('/operator/installation/currency', ['version' => $settings['version'], 'default_currency' => 'BRL'])->assertRedirect()->assertSessionHas('status', 'installation_currency_updated');
        $this->get('/operator/installation')->assertOk()->assertInertia(fn (Assert $page) => $page->component('management/installation')->where('commercial.default_currency', 'BRL')->where('commercial.currencies.JPY', 0)->where('commercial.currencies.KWD', 3));
        $next = app(CommercialSettings::class)->configuration();
        $this->assertNotSame($settings['version'], $next['version']);
        $this->assertSame($beforePolicy, json_encode(DB::table('credit_pricing_policies')->where('id', $policy)->first(), JSON_THROW_ON_ERROR));
        $this->assertSame($beforePayment, json_encode(DB::table('foundation_payment_events')->where('id', $payment)->first(), JSON_THROW_ON_ERROR));
        $event = DB::table('management_events')->where('type', 'installation.currency.updated.v1')->sole();
        $this->assertNull($event->tenant_id);
        $this->assertNull($event->workspace_id);
        $this->assertFalse(json_decode($event->data, true)['historical_values_converted']);
        // The same selection is a no-op, without an extra event or version.
        app(CommercialSettings::class)->save(['version' => $next['version'], 'default_currency' => 'BRL']);
        $this->assertSame($next['version'], app(CommercialSettings::class)->configuration()['version']);
        $this->assertSame(1, DB::table('management_events')->where('type', 'installation.currency.updated.v1')->count());
        Http::assertNothingSent();
    }

    public function test_unsupported_currency_and_stale_updates_preserve_current_default(): void
    {
        $v = app(CommercialSettings::class)->configuration()['version'];
        $this->putJson('/operator/installation/currency', ['version' => $v, 'default_currency' => 'ZZZ'])->assertUnprocessable()->assertJsonValidationErrors('default_currency');
        $this->putJson('/operator/installation/currency', ['version' => $v, 'default_currency' => 'JPY'])->assertRedirect();
        $this->putJson('/operator/installation/currency', ['version' => $v, 'default_currency' => 'KWD'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame('JPY', app(CommercialSettings::class)->configuration()['default_currency']);
        $this->assertSame(1, DB::table('management_events')->where('type', 'installation.currency.updated.v1')->count());
    }

    public function test_members_inactive_operators_missing_mfa_and_recent_auth_are_denied(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);
        $this->get('/operator/installation')->assertForbidden();
        $this->putJson('/operator/installation/currency', ['version' => 'not-usable', 'default_currency' => 'BRL'])->assertForbidden();
        try {
            app(CommercialSettings::class)->configuration();
            $this->fail('Service bypassed operator authorization');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $inactive = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'account_status' => 'suspended']);
        $this->actingAs($inactive)->getJson('/operator/installation')->assertForbidden();
        $noMfa = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => null]);
        $this->actingAs($noMfa)->get('/operator/installation')->assertRedirect('/settings/security');
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => 0])->get('/operator/installation')->assertRedirect('/user/confirm-password');
        $this->assertSame('USD', DB::table('installation_settings')->where('id', 1)->value('default_currency'));
        Http::assertNothingSent();
    }
}
