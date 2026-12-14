<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Scope;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Provider data and credentials are synthetic. No provider generation or real HTTP is permitted. */
class ModelRegistryDiscoveryTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private string $tenant;

    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic registry']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic registry']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->owner->id]);
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(fn () => app(Credentials::class)->write($this->workspace, 'synthetic-private-registry-key', [
            ['id' => 'gpt-6-luna', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200],
        ], true, 'gpt-6-luna'));
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $operation): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $operation);
    }

    private function discover(array $ids): array
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => array_map(fn ($id) => ['id' => $id, 'max_input_tokens' => 32000, 'max_tokens' => 1000], $ids)])]);

        return $this->within(fn () => app(Credentials::class)->inspect($this->workspace));
    }

    public function test_new_discovery_is_pending_and_does_not_change_configured_models_default_or_budget(): void
    {
        $before = $this->within(fn () => (array) app(Scope::class)->table('ai_credentials', $this->workspace)->first());
        $result = $this->discover(['gpt-6-luna', 'synthetic-future-model']);
        $this->assertTrue($result['verified']);
        $this->assertSame('current', $result['registry']['status']);
        $entries = array_column($result['registry']['models'], null, 'id');
        $this->assertSame('approved', $entries['gpt-6-luna']['state']);
        $this->assertSame('pending_review', $entries['synthetic-future-model']['state']);
        $this->assertFalse($entries['synthetic-future-model']['operator_configured']);
        $after = $this->within(fn () => (array) app(Scope::class)->table('ai_credentials', $this->workspace)->first());
        foreach (['models', 'default_model', 'secret', 'spending_enabled', 'token_limit', 'budget_used', 'budget_reserved'] as $field) {
            $this->assertSame($before[$field], $after[$field], $field);
        }
        try {
            $this->within(fn () => app(Credentials::class)->model($this->workspace, 'synthetic-future-model'));
            $this->fail('Discovery must not grant model execution');
        } catch (HttpException $exception) {
            $this->assertSame('model_not_permitted', $exception->getMessage());
        }
        $this->assertStringNotContainsString('synthetic-private', Scope::json($result));
        Http::assertSentCount(1);
    }

    public function test_failed_refresh_retains_stale_last_successful_limits_but_blocks_execution(): void
    {
        $this->discover(['gpt-6-luna']);
        $snapshot = $this->within(fn () => app(Credentials::class)->metadata($this->workspace)['discovery']['last_successful']);
        foreach (['transport', 'http'] as $failure) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['api.openai.com/*' => $failure === 'transport' ? Http::failedConnection() : Http::response([], 503)]);
            $result = $this->within(fn () => app(Credentials::class)->inspect($this->workspace));
            $this->assertFalse($result['verified']);
            $this->assertSame([], $result['available_models']);
            $this->assertSame('stale', $result['registry']['status']);
            $this->assertSame('unavailable', $result['registry']['models'][0]['state']);
            $stored = $this->within(fn () => app(Credentials::class)->metadata($this->workspace));
            $this->assertSame($snapshot, $stored['discovery']['last_successful']);
            $this->assertSame($snapshot['model_limits'], $stored['discovery']['model_limits']);
            $this->assertSame('gpt-6-luna', $stored['default_model']);
            try {
                $this->within(fn () => app(Credentials::class)->connection($this->workspace, 'openai'));
                $this->fail('Stale discovery must not authorize execution');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
            Http::assertSentCount(1);
        }
    }

    public function test_successful_empty_response_withdraws_models_and_does_not_revive_last_successful_catalog(): void
    {
        $this->discover(['gpt-6-luna']);
        $empty = $this->discover([]);
        $this->assertFalse($empty['verified']);
        $this->assertSame('current', $empty['registry']['status']);
        $this->assertSame('unavailable', $empty['registry']['models'][0]['state']);
        $this->assertFalse($empty['registry']['models'][0]['last_known_available']);
        $stored = $this->within(fn () => app(Credentials::class)->metadata($this->workspace));
        $this->assertSame([], $stored['discovery']['last_successful']['available_models']);
        $this->assertSame('gpt-6-luna', $stored['models'][0]['id']);
    }

    public function test_disabled_configuration_is_not_enabled_by_discovery(): void
    {
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['spending_enabled' => false]));
        $result = $this->discover(['gpt-6-luna']);
        $this->assertSame('disabled', $result['registry']['models'][0]['state']);
        $this->assertFalse($this->within(fn () => app(Credentials::class)->metadata($this->workspace)['spending_enabled']));
    }

    public function test_legacy_successful_catalog_is_retained_without_trusting_an_old_failed_observation(): void
    {
        $legacy = ['at' => '2026-11-25T12:00:00+00:00', 'diagnostic' => ['category' => 'configuration'],
            'available_models' => ['gpt-6-luna'], 'suggested_models' => [],
            'model_limits' => ['gpt-6-luna' => ['context_limit' => 32000, 'output_limit' => 1000]]];
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['discovery' => Scope::json($legacy)]));
        Http::fake(['api.openai.com/*' => Http::response([], 503)]);
        $result = $this->within(fn () => app(Credentials::class)->inspect($this->workspace));
        $this->assertSame('stale', $result['registry']['status']);
        $stored = $this->within(fn () => app(Credentials::class)->metadata($this->workspace)['discovery']);
        $this->assertSame($legacy['at'], $stored['last_successful']['at']);
        $this->assertSame($legacy['model_limits'], $stored['model_limits']);
        $this->assertArrayNotHasKey('last_successful', $stored['last_successful']);
        $legacy['diagnostic']['category'] = 'transport';
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['discovery' => Scope::json($legacy)]));
        $result = $this->within(fn () => app(Credentials::class)->inspect($this->workspace));
        $this->assertSame('unavailable', $result['registry']['status']);
    }

    public function test_configuration_replaced_during_http_is_not_verified_or_given_old_catalog(): void
    {
        $this->discover(['gpt-6-luna']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => function () {
            // Separate committed writer, matching the existing canonical in-flight discovery test.
            DB::connection('migrator')->table('ai_credentials')->where('workspace_id', $this->workspace)->where('provider', 'openai')->update([
                'secret' => Crypt::encryptString('synthetic-replacement-registry-key'),
                'fingerprint' => substr(hash('sha256', 'synthetic-replacement-registry-key'), 0, 16),
                'verified_at' => null, 'discovery' => null, 'spending_enabled' => false,
            ]);

            return Http::response(['data' => [['id' => 'gpt-6-luna']]]);
        }]);
        try {
            $this->within(fn () => app(Credentials::class)->inspect($this->workspace));
            $this->fail('Concurrent key replacement must invalidate the whole observation');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame('provider_configuration_changed_reconnect', $exception->getMessage());
        }
        $stored = $this->within(fn () => app(Credentials::class)->metadata($this->workspace));
        $this->assertNull($stored['verified_at']);
        $this->assertNull($stored['discovery']);
        $this->assertFalse($stored['spending_enabled']);
        Http::assertSentCount(1);
    }

    public function test_first_failure_has_no_trusted_catalog_and_other_tenant_cannot_inspect_it(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 503)]);
        $result = $this->within(fn () => app(Credentials::class)->inspect($this->workspace));
        $this->assertSame('unavailable', $result['registry']['status']);
        $this->assertNull($result['registry']['observed_at']);
        $other = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $otherTenant = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $otherTenant, 'name' => 'Other']);
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $otherTenant, 'user_id' => $other->id, 'role' => 'admin']);
        $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()]);
        try {
            app(TenantContext::class)->run($other->id, $otherTenant, fn () => app(Credentials::class)->inspect($this->workspace));
            $this->fail('Cross-tenant discovery must be denied');
        } catch (HttpException $exception) {
            $this->assertContains($exception->getStatusCode(), [403, 404]);
        }
        Http::assertSentCount(1);
    }
}
