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
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Actual database queue serialization/pop/Worker::process; HTTP metadata fake, zero generation. */
class ModelCatalogQueueDeliveryTest extends TestCase
{
    use DatabaseMigrations;

    private User $operator;

    private string $tenant;

    private string $workspace;

    private int $processed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'pgsql', 'queue.connections.database.queue' => 'default']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->operator = User::factory()->create(['is_operator' => true, 'email_verified_at' => now(), 'two_factor_confirmed_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic durable metadata delivery']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic durable metadata delivery']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->operator->id]);
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            app(Credentials::class)->write($this->workspace, 'SYNTHETIC-SECRET-NEVER-QUEUED', [['id' => 'fixture-model', 'tools' => false,
                'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, 'fixture-model');
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });
        $this->assertInstanceOf(DatabaseQueue::class, Queue::connection('database'));
        $role = DB::selectOne('SELECT current_user AS name, rolsuper AS super, rolbypassrls AS bypass FROM pg_roles WHERE rolname=current_user');
        $this->assertSame('platform_runtime', $role->name);
        $this->assertFalse($role->super);
        $this->assertFalse($role->bypass);
        Event::listen(JobProcessed::class, function (JobProcessed $event) {
            $this->assertSame('database', $event->connectionName);
            $this->assertSame(SyncModelCatalog::class, $event->job->resolveName());
            $this->processed++;
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(\Closure $operation): mixed
    {
        return app(TenantContext::class)->run($this->operator->id, $this->tenant, $operation);
    }

    private function metadata(): array
    {
        return $this->within(fn () => app(Credentials::class)->metadata($this->workspace));
    }

    private function consent(bool $enabled): array
    {
        $current = $this->metadata();

        return $this->within(fn () => app(Credentials::class)->configureDiscoverySync($this->workspace, 'openai', $enabled, 3600,
            $current['configuration_version'], $current['discovery']['sync']['revision'] ?? null));
    }

    private function consumeOne(): void
    {
        Auth::forgetGuards();
        $this->assertNull(auth()->user());
        $queue = Queue::connection('database');
        $job = $queue->pop('default');
        $this->assertNotNull($job, 'Expected delayed metadata job to become due');
        app('queue.worker')->process('database', $job, new WorkerOptions(sleep: 0, timeout: 180, maxTries: 3));
        $this->assertTrue($job->isDeleted(), 'Actual worker must finish and acknowledge the database job');
        $this->assertFalse($job->hasFailed());
        $this->assertNull(auth()->user(), 'The worker must not recreate the interactive operator session');
    }

    public function test_real_delayed_database_job_deserializes_scoped_context_and_schedules_one_next_delivery_without_session(): void
    {
        $before = $this->metadata();
        $this->assertSame(0, Queue::connection('database')->size('default'));
        $configured = $this->consent(true);
        $this->assertSame(1, Queue::connection('database')->size('default'));
        $stored = DB::table('jobs')->sole();
        $payload = json_decode($stored->payload, true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame(SyncModelCatalog::class, $payload['displayName']);
        $this->assertStringNotContainsString('SYNTHETIC-SECRET', $stored->payload);
        $this->assertStringNotContainsString('auth.password_confirmed_at', $stored->payload);
        $this->assertNull(Queue::connection('database')->pop('default'), 'An early worker cannot run the opted-in metadata request');
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method());
            $this->assertSame('https://api.openai.com/v1/models', $request->url());

            return Http::response(['data' => [['id' => 'fixture-model'], ['id' => 'fixture-discovered-not-enabled']]]);
        });
        $this->travelTo(CarbonImmutable::parse($configured['discovery']['sync']['next_at'])->addSecond());
        $this->consumeOne();
        $after = $this->metadata();
        $this->assertSame('current', $after['discovery']['registry']['status']);
        $this->assertNotNull($after['discovery']['sync']['last_attempt_at']);
        $this->assertSame(1, $this->processed);
        $this->assertSame(1, Queue::connection('database')->size('default'), 'Exactly one next delayed delivery remains');
        $this->assertNull(Queue::connection('database')->pop('default'));
        $this->assertNotEquals($stored->id, DB::table('jobs')->sole()->id);
        $pending = collect($after['discovery']['registry']['models'])->firstWhere('id', 'fixture-discovered-not-enabled');
        $this->assertSame('pending_review', $pending['state']);
        $this->assertFalse($pending['operator_configured']);
        foreach (['configuration_version', 'models', 'default_model', 'spending_enabled', 'token_limit', 'budget_used', 'budget_reserved', 'verified_at'] as $key) {
            $this->assertSame($before[$key], $after[$key], $key);
        }
        Http::assertSentCount(1);
        // A second genuine queue delivery proves the chain survives real serialization/acknowledgment.
        $this->travelTo(CarbonImmutable::parse($after['discovery']['sync']['next_at'])->addSecond());
        $this->consumeOne();
        $this->assertSame(2, $this->processed);
        $this->assertSame(1, Queue::connection('database')->size('default'));
        Http::assertSentCount(2);
    }

    public function test_revocation_before_real_database_delivery_acknowledges_stale_job_without_http_or_rescheduling(): void
    {
        $enabled = $this->consent(true);
        $disabled = $this->consent(false);
        $this->assertFalse($disabled['discovery']['sync']['enabled']);
        $this->assertSame(1, Queue::connection('database')->size('default'), 'The already queued old revision is retained until normal consumption');
        $this->travelTo(CarbonImmutable::parse($enabled['discovery']['sync']['next_at'])->addSecond());
        $this->consumeOne();
        $this->assertSame(1, $this->processed);
        $this->assertSame(0, Queue::connection('database')->size('default'));
        $this->assertSame($disabled['discovery']['sync'], $this->metadata()['discovery']['sync']);
        Http::assertNothingSent();
    }
}
