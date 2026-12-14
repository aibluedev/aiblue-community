<?php

namespace Tests\Feature\Platform;

use App\Jobs\SyncModelCatalog;
use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Scope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Synthetic metadata only. No live provider calls, new generation grants or credit operations. */
class ModelCatalogSyncTest extends TestCase
{
    use DatabaseMigrations;

    private User $operator;

    private string $tenant;

    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        config(['queue.default' => 'database']);
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'email_verified_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic sync']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic sync']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->operator->id]);
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(\Closure $callback): mixed
    {
        return app(TenantContext::class)->run($this->operator->id, $this->tenant, $callback);
    }

    private function write(string $provider = 'openai', string $model = 'fixture-static'): void
    {
        $this->within(function () use ($provider, $model) {
            app(Credentials::class)->write($this->workspace, 'SYNTHETIC-private-key-not-queued', [['id' => $model, 'tools' => false,
                'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, $model, $provider);
            app(Scope::class)->table('ai_credentials', $this->workspace)->where('provider', $provider)->update(['verified_at' => now()]);
        });
    }

    private function metadata(string $provider = 'openai'): array
    {
        return $this->within(fn () => app(Credentials::class)->metadata($this->workspace, $provider));
    }

    private function configure(bool $enabled = true, string $provider = 'openai'): array
    {
        $metadata = $this->metadata($provider);

        return $this->within(fn () => app(Credentials::class)->configureDiscoverySync($this->workspace, $provider, $enabled, 86400,
            $metadata['configuration_version'], $metadata['discovery']['sync']['revision'] ?? null));
    }

    private function execute(string $revision, string $provider = 'openai'): void
    {
        Auth::forgetGuards();
        $this->assertNull(auth()->user(), 'A worker must not need or impersonate an authenticated operator session');
        (new SyncModelCatalog($this->operator->id, $this->tenant, $this->workspace, $provider, $revision))
            ->handle(app(TenantContext::class), app(Credentials::class));
        $this->assertNull(auth()->user());
    }

    public static function providers(): array
    {
        return [
            ['openai', 'fixture-static', 'https://api.openai.com/v1/models'],
            ['anthropic', 'claude-sonnet-5-5', 'https://api.anthropic.com/v1/models'],
            ['gemini', 'gemini-3.8-flash', 'https://generativelanguage.googleapis.com/v1beta/models'],
            ['xai', 'grok-4.7', 'https://api.x.ai/v1/models'],
        ];
    }

    #[DataProvider('providers')]
    public function test_opt_in_scoped_metadata_job_uses_each_existing_adapter_without_auth_or_policy_mutation(string $provider, string $model, string $url): void
    {
        $this->write($provider, $model);
        $before = $this->metadata($provider);
        $this->assertArrayNotHasKey('sync', $before['discovery'] ?? []);
        $configured = $this->configure(provider: $provider);
        $sync = $configured['discovery']['sync'];
        Queue::assertPushed(SyncModelCatalog::class, function ($job) use ($sync, $provider) {
            $payload = json_encode($job);
            $this->assertStringNotContainsString('private-key', $payload);
            $this->assertStringNotContainsString('password', $payload);

            return $job->tenant === $this->tenant && $job->workspace === $this->workspace
                && $job->principal === $this->operator->id && $job->provider === $provider
                && $job->revision === $sync['revision'] && $job->connection === 'database';
        });
        Http::fake(function ($request, $options) use ($provider, $model, $url) {
            $this->assertSame('GET', $request->method());
            $this->assertSame($url, strtok($request->url(), '?'));
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(15, $options['timeout']);
            $rows = [['id' => $model, 'max_input_tokens' => 32000, 'max_tokens' => 1000],
                ['id' => 'fixture-pending-text', 'max_input_tokens' => 32000, 'max_tokens' => 1000]];
            if ($provider === 'gemini') {
                return Http::response(['models' => array_map(fn ($row) => ['name' => 'models/'.$row['id'],
                    'inputTokenLimit' => 32000, 'outputTokenLimit' => 1000, 'supportedGenerationMethods' => ['generateContent']], $rows)]);
            }

            return Http::response(['data' => $rows, 'has_more' => false]);
        });
        $this->travel(61)->seconds();
        $this->execute($sync['revision'], $provider);
        $after = $this->metadata($provider);
        foreach (['configuration_version', 'models', 'default_model', 'spending_enabled', 'token_limit', 'budget_used', 'budget_reserved', 'verified_at', 'fingerprint'] as $field) {
            $this->assertSame($before[$field], $after[$field], $field);
        }
        $entry = collect($after['discovery']['registry']['models'])->firstWhere('id', 'fixture-pending-text');
        $this->assertSame('pending_review', $entry['state']);
        $this->assertFalse($entry['operator_configured']);
        $this->assertSame('current', $after['discovery']['registry']['status']);
        $delay = now()->diffInSeconds($after['discovery']['sync']['next_at']);
        $this->assertGreaterThanOrEqual(86400, $delay);
        $this->assertLessThanOrEqual(95040, $delay);
        Queue::assertPushed(SyncModelCatalog::class, 2);
        Http::assertSentCount(1);
    }

    public function test_disabled_by_default_explicit_consent_has_cas_and_never_queries_metadata_during_save(): void
    {
        $this->write();
        Queue::assertNothingPushed();
        $version = $this->metadata()['configuration_version'];
        try {
            $this->within(fn () => app(Credentials::class)->configureDiscoverySync($this->workspace, 'openai', true, 86400, str_repeat('a', 64), null));
            $this->fail('Stale configuration must be rejected');
        } catch (HttpException $failure) {
            $this->assertSame(409, $failure->getStatusCode());
        }
        $off = $this->configure(false);
        $this->assertFalse($off['discovery']['sync']['enabled']);
        $this->assertSame($version, $off['configuration_version']);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_sync_queue_and_arbitrary_intervals_fail_closed_without_touching_existing_models(): void
    {
        $this->write();
        config(['queue.default' => 'sync']);
        try {
            $this->configure();
            $this->fail('No synchronous recurrence');
        } catch (HttpException $failure) {
            $this->assertSame('catalog_sync_durable_queue_required', $failure->getMessage());
        }
        $version = $this->metadata()['configuration_version'];
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Credentials::class)->configureDiscoverySync($this->workspace, 'openai', true, 1, $version, null));
    }

    public function test_key_replacement_and_config_revision_change_revoke_old_worker_before_http(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        $this->travel(61)->seconds();
        $this->within(fn () => app(Credentials::class)->configureModels($this->workspace,
            [['id' => 'fixture-static', 'tools' => false, 'web_search' => false, 'context_tokens' => 12000, 'max_output_tokens' => 200]],
            true, 'fixture-static', 'openai', 1000000));
        $this->execute($sync['revision']);
        $this->assertSame('configuration_changed', $this->metadata()['discovery']['sync']['status']);
        $this->assertFalse($this->metadata()['discovery']['sync']['enabled']);
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        $this->write();
        $this->execute($sync['revision']);
        Http::assertNothingSent();
        Queue::assertPushed(SyncModelCatalog::class, 1);
    }

    public function test_duplicate_and_early_queue_delivery_make_only_one_observation_and_one_next_job(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'fixture-static']]])]);
        $this->execute($sync['revision']);
        Http::assertNothingSent();
        $this->travel(61)->seconds();
        $this->execute($sync['revision']);
        $this->execute($sync['revision']);
        Http::assertSentCount(1);
        Queue::assertPushed(SyncModelCatalog::class, 2);
    }

    public function test_failure_retains_last_good_and_execution_verification_with_bounded_backoff_and_recovery(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'fixture-static']]])]);
        $this->travel(61)->seconds();
        $this->execute($sync['revision']);
        $good = $this->metadata();
        $this->travelTo(CarbonImmutable::parse($good['discovery']['sync']['next_at'])->addSecond());
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/models' => Http::failedConnection()]);
        $this->execute($sync['revision']);
        $failed = $this->metadata();
        $this->assertSame('stale', $failed['discovery']['registry']['status']);
        $this->assertSame($good['discovery']['last_successful'], $failed['discovery']['last_successful']);
        $this->assertSame($good['verified_at'], $failed['verified_at']);
        $this->assertSame('backoff', $failed['discovery']['sync']['status']);
        $this->assertSame(1, $failed['discovery']['sync']['failures']);
        $seconds = now()->diffInSeconds($failed['discovery']['sync']['next_at']);
        $this->assertGreaterThanOrEqual(300, $seconds);
        $this->assertLessThanOrEqual(330, $seconds);
        $this->travelTo(CarbonImmutable::parse($failed['discovery']['sync']['next_at'])->addSecond());
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'fixture-static']]])]);
        $this->execute($sync['revision']);
        $this->assertSame(0, $this->metadata()['discovery']['sync']['failures']);
        $this->assertSame('current', $this->metadata()['discovery']['registry']['status']);
    }

    public function test_revoked_live_operator_and_cross_tenant_job_never_read_the_credential(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        $this->travel(61)->seconds();
        $this->operator->forceFill(['is_operator' => false])->save();
        $this->execute($sync['revision']);
        $other = (string) Str::uuid();
        (new SyncModelCatalog($this->operator->id, $other, $this->workspace, 'openai', $sync['revision']))
            ->handle(app(TenantContext::class), app(Credentials::class));
        Http::assertNothingSent();
        Queue::assertPushed(SyncModelCatalog::class, 1);
    }

    public function test_revoked_workspace_membership_and_mfa_each_stop_before_http(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        $this->travel(61)->seconds();
        $this->operator->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->execute($sync['revision']);
        $this->operator->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->within(fn () => DB::table('workspace_memberships')->where('workspace_id', $this->workspace)->update(['access_status' => 'suspended']));
        $this->execute($sync['revision']);
        Http::assertNothingSent();
    }

    public function test_disabled_consent_and_revoked_tenant_admin_cannot_be_reused_by_old_jobs(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        $off = $this->configure(false);
        $this->assertNotSame($sync['revision'], $off['discovery']['sync']['revision']);
        $this->travel(61)->seconds();
        $this->execute($sync['revision']);
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        $next = $this->configure()['discovery']['sync'];
        $this->within(fn () => DB::table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->operator->id)->update(['role' => 'member']));
        $this->travel(61)->seconds();
        $this->execute($next['revision']);
        Http::assertNothingSent();
    }

    public function test_pagination_uses_only_fixed_provider_endpoints_and_caps_accepted_metadata(): void
    {
        $this->write('anthropic', 'claude-sonnet-5-5');
        $sync = $this->configure(provider: 'anthropic')['discovery']['sync'];
        $seen = [];
        Http::fake(function ($request) use (&$seen) {
            $seen[] = $request->url();
            $this->assertSame('https://api.anthropic.com/v1/models', strtok($request->url(), '?'));
            if (count($seen) === 1) {
                return Http::response(['data' => [['id' => 'claude-sonnet-5-5']], 'has_more' => true, 'last_id' => 'https://not-a-provider.invalid/never-follow']);
            }

            return Http::response(['data' => [['id' => 'fixture-second-page']], 'has_more' => false]);
        });
        $this->travel(61)->seconds();
        $this->execute($sync['revision'], 'anthropic');
        $this->assertCount(2, $seen);
        $this->assertContains('fixture-second-page', $this->metadata('anthropic')['discovery']['available_models']);
    }

    public function test_http_redirect_or_oversized_metadata_is_not_accepted_or_retried_in_the_request(): void
    {
        $this->write();
        $sync = $this->configure()['discovery']['sync'];
        Http::fake(['api.openai.com/v1/models' => Http::response([], 302, ['Location' => 'https://not-a-provider.invalid'])]);
        $this->travel(61)->seconds();
        $this->execute($sync['revision']);
        $state = $this->metadata()['discovery']['sync'];
        $this->assertSame('backoff', $state['status']);
        Http::assertSentCount(1);
        $this->travelTo(CarbonImmutable::parse($state['next_at'])->addSecond());
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => array_fill(0, 1001, ['id' => 'fixture-static'])])]);
        $this->execute($sync['revision']);
        $this->assertSame(2, $this->metadata()['discovery']['sync']['failures']);
        Http::assertSentCount(1);
    }

    public function test_successful_empty_catalog_marks_withdrawal_without_switching_or_enabling_a_replacement(): void
    {
        $this->write();
        $before = $this->metadata();
        $sync = $this->configure()['discovery']['sync'];
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);
        $this->travel(61)->seconds();
        $this->execute($sync['revision']);
        $after = $this->metadata();
        $this->assertSame('current', $after['discovery']['registry']['status']);
        $this->assertSame('unavailable', $after['discovery']['registry']['models'][0]['state']);
        $this->assertSame([], $after['discovery']['available_models']);
        foreach (['models', 'default_model', 'spending_enabled', 'verified_at', 'token_limit', 'budget_used', 'budget_reserved'] as $field) {
            $this->assertSame($before[$field], $after[$field]);
        }
        $this->assertSame(0, $after['discovery']['sync']['failures']);
        Http::assertSentCount(1);
    }

    public function test_stale_consent_cannot_revive_a_disabled_delegation_with_unchanged_model_configuration(): void
    {
        $this->write();
        $first = $this->configure();
        $revision = $first['discovery']['sync']['revision'];
        $version = $first['configuration_version'];
        $disabled = $this->configure(false);
        $this->assertSame($version, $disabled['configuration_version']);
        $this->assertNotSame($revision, $disabled['discovery']['sync']['revision']);
        foreach ([$revision, null] as $staleRevision) {
            try {
                $this->within(fn () => app(Credentials::class)->configureDiscoverySync($this->workspace, 'openai', true, 86400, $version, $staleRevision));
                $this->fail('Stale or initial consent cannot revive a revoked policy');
            } catch (HttpException $failure) {
                $this->assertSame(409, $failure->getStatusCode());
                $this->assertSame('catalog_sync_consent_changed_reload', $failure->getMessage());
            }
            $this->assertSame($disabled['discovery']['sync'], $this->metadata()['discovery']['sync']);
        }
        Queue::assertPushed(SyncModelCatalog::class, 1);
        Http::assertNothingSent();
        $renewed = $this->configure();
        $this->assertTrue($renewed['discovery']['sync']['enabled']);
        $this->assertSame($version, $renewed['configuration_version']);
        Queue::assertPushed(SyncModelCatalog::class, 2);
    }

    public function test_sync_http_write_requires_recent_auth_and_exact_workspace_context(): void
    {
        $this->write();
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/credentials/openai/discovery-sync';
        $version = $this->metadata()['configuration_version'];
        $this->postJson($path, ['enabled' => true, 'interval_seconds' => 86400, 'expected_configuration_version' => $version, 'expected_sync_revision' => null])
            ->assertOk()->assertJsonPath('discovery.sync.enabled', true)->assertJsonPath('models.0.id', 'fixture-static');
        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->postJson($path, ['enabled' => false, 'interval_seconds' => 86400, 'expected_configuration_version' => $version, 'expected_sync_revision' => $this->metadata()['discovery']['sync']['revision']])->assertStatus(423);
        Http::assertNothingSent();
    }
}
