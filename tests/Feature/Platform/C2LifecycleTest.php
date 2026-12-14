<?php

namespace Tests\Feature\Platform;

use App\Jobs\ExecuteAIRun;
use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Profiles;
use App\Platform\AI\Provider;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Deterministic no-cost lifecycle checkpoints. Fixtures never register in the normal application. */
class C2LifecycleTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $other;

    private string $tenant;

    private string $workspace;

    private string $project;

    private string $conversation;

    private C2ScriptedProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->other = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'C2 synthetic tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'C2 SIMULATION ONLY']);
        foreach ([$this->owner, $this->other] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $u->id]);
        }
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->within(function () {
            $s = app(Scope::class);
            $this->project = app(Profiles::class)->create($this->workspace, 'C2 Community simulation', 'writing');
            $this->conversation = $s->insert('ai_conversations', $this->workspace, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'C2 synthetic conversation']);
            foreach (self::providers() as [$provider,$model]) {
                app(Credentials::class)->write($this->workspace, 'synthetic-no-provider-key', [['id' => $model, 'tools' => true, 'web_search' => true, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, null, $provider);
            }
            $s->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });
        $this->provider = new C2ScriptedProvider;
        $this->app->instance(Provider::class, $this->provider);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $fn): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $fn);
    }

    private function root(): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
    }

    private function payload(string $p, string $m): array
    {
        return ['conversation_id' => $this->conversation, 'provider' => $p, 'model' => $m, 'input' => 'C2 synthetic no-cost request.', 'web_search' => false];
    }

    private function submit(string $p = 'openai', string $m = 'synthetic-c2-model', ?string $key = null): string
    {
        return $this->postJson($this->root().'/projects/'.$this->project.'/runs', $this->payload($p, $m), ['Idempotency-Key' => $key ?? (string) Str::uuid()])->assertAccepted()->json('id');
    }

    private function execute(string $run): void
    {
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->workspace, $run);
    }

    private function stop(string $run): void
    {
        $this->postJson($this->root().'/projects/'.$this->project.'/runs/'.$run.'/cancel')->assertOk()->assertJsonPath('display_state', 'stopped');
    }

    public static function providers(): array
    {
        return ['OpenAI' => ['openai', 'synthetic-c2-model'], 'Claude' => ['anthropic', 'claude-haiku-5-5'], 'Gemini' => ['gemini', 'gemini-3.8-flash'], 'xAI' => ['xai', 'grok-4.7']];
    }

    #[DataProvider('providers')]
    public function test_queued_stop_refresh_replay_and_idempotent_resubmit_never_dispatch(string $p, string $m): void
    {
        $key = (string) Str::uuid();
        $run = $this->submit($p, $m, $key);
        $digest = $this->within(fn () => app(Scope::class)->get('ai_runs', $this->workspace, $run)->snapshot_digest);
        $this->stop($run);
        $this->stop($run);
        $this->assertSame($run, $this->submit($p, $m, $key));
        for ($i = 0; $i < 2; $i++) {
            $this->get($this->root().'/projects/'.$this->project.'/chat/'.$this->conversation)->assertOk();
            $this->getJson($this->root().'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('runs.0.display_state', 'stopped')->assertJsonPath('runs.0.usage_pending', false);
            $this->get($this->root().'/runs/'.$run.'/events')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $this->execute($run);
        }
        $this->within(function () use ($run, $digest) {
            $s = app(Scope::class);
            $this->assertSame($digest, $s->get('ai_runs', $this->workspace, $run)->snapshot_digest);
            $this->assertSame(0, $s->table('ai_attempts', $this->workspace)->count());
            $this->assertSame(0, $s->table('ai_usage', $this->workspace)->count());
            $this->assertSame(0, $s->get('ai_projects', $this->workspace, $this->project)->budget_reserved);
            $this->assertSame(1, $s->table('ai_events', $this->workspace)->where('type', 'run.stop_requested')->count());
        });
        $this->assertSame(0, $this->provider->calls);
        Http::assertNothingSent();
        Queue::assertPushed(ExecuteAIRun::class, 1);
    }

    public function test_stop_during_mock_input_count_prevents_attempt_and_generation(): void
    {
        $this->within(fn () => app(Credentials::class)->write($this->workspace, 'synthetic-key', [['id' => 'gpt-6-luna', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, 'gpt-6-luna'));
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]));
        $run = $this->submit('openai', 'gpt-6-luna');
        Http::fake(['api.openai.com/v1/responses/input_tokens' => function () use ($run) {
            $this->stop($run);

            return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 100]);
        }]);
        $this->execute($run);
        $this->execute($run);
        $this->within(function () use ($run) {
            $this->assertSame('cancelled', app(Scope::class)->get('ai_runs', $this->workspace, $run)->state);
            $this->assertSame(0, DB::table('ai_attempts')->count());
            $this->assertSame(0, DB::table('ai_usage')->count());
        });
        $this->assertSame(0, $this->provider->calls);
        Http::assertSentCount(1);
    }

    #[DataProvider('providers')]
    public function test_streaming_stop_preserves_partial_and_citation_freezes_late_events_and_replay(string $p, string $m): void
    {
        $run = $this->submit($p, $m);
        $this->provider->script = function ($request, $emit, $cancelled) use ($run) {
            $emit('provider.accepted', ['response_id' => 'synthetic-c2-stream']);
            $emit('message.delta', ['text' => 'C2 SIMULATION: retained partial.']);
            $emit('citation.added', ['kind' => 'web', 'url' => 'https://example.test/c2-kept', 'title' => 'Synthetic C2 citation']);
            $this->stop($run);
            $this->assertTrue($cancelled());
            $emit('message.delta', ['text' => 'LATE MUST NOT APPEAR']);
            $emit('citation.added', ['kind' => 'web', 'url' => 'https://example.test/c2-late', 'title' => 'Late ignored']);

            return C2ScriptedProvider::known([['id' => 'synthetic-tool', 'name' => 'project_context', 'arguments' => '{}']]);
        };
        $this->execute($run);
        $this->execute($run);
        $view = $this->getJson($this->root().'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('runs.0.state', 'cancelled')->assertJsonPath('runs.0.display_state', 'stopped')->assertJsonPath('runs.0.usage_pending', false)->assertJsonPath('messages.1.content', 'C2 SIMULATION: retained partial.')->assertJsonCount(1, 'citations');
        $this->get($this->root().'/runs/'.$run.'/events')->assertOk()->assertDontSee('LATE MUST NOT APPEAR')->assertSee('c2-kept');
        $cursor = $this->within(fn () => DB::table('ai_events')->where('run_id', $run)->max('sequence'));
        $this->get($this->root().'/runs/'.$run.'/events', ['Last-Event-ID' => (string) $cursor])->assertOk()->assertDontSee('event:');
        $this->within(function () {
            $this->assertSame(1, DB::table('ai_usage')->count());
            $this->assertSame(15, (int) DB::table('ai_usage')->sum('units'));
            $this->assertSame(0, DB::table('ai_events')->where('type', 'tool.activity')->count());
        });
        $this->assertSame(1, $this->provider->calls);
        Http::assertNothingSent();
        $this->provider->script = null;
        $next = $this->submit($p, $m);
        $this->execute($next);
        $this->assertSame(2, $this->provider->calls);
    }

    #[DataProvider('providers')]
    public function test_stop_in_simulated_native_tool_phase_retains_uncertain_hold_and_never_continues(string $p, string $m): void
    {
        $run = $this->submit($p, $m);
        $this->provider->script = function ($request, $emit, $cancelled) use ($run) {
            $emit('provider.accepted', ['response_id' => 'synthetic-c2-tool']);
            $emit('message.delta', ['text' => 'C2 SIMULATION: before tool.']);
            $emit('tool.activity', ['tool' => 'project_context', 'status' => 'in_progress']);
            $this->stop($run);
            $this->assertTrue($cancelled());

            return ['outcome' => 'uncertain', 'code' => 'synthetic_c2_interrupted_tool'];
        };
        $this->execute($run);
        $this->execute($run);
        $this->getJson($this->root().'/conversations/'.$this->conversation)->assertJsonPath('runs.0.state', 'reconciling')->assertJsonPath('runs.0.display_state', 'stopped')->assertJsonPath('runs.0.usage_pending', true)->assertJsonPath('messages.1.content', 'C2 SIMULATION: before tool.');
        $this->get($this->root().'/runs/'.$run.'/events')->assertOk();
        $this->within(function () {
            $this->assertSame(0, DB::table('ai_usage')->count());
            $this->assertGreaterThan(0, (int) DB::table('ai_holds')->where('state', 'held')->sum('units'));
            $this->assertSame(0, DB::table('ai_events')->where('type', 'tool.activity')->whereRaw("data->>'status' = ?", ['completed'])->count());
        });
        $this->assertSame(1, $this->provider->calls);
        Http::assertNothingSent();
    }

    public function test_completed_local_tool_is_preserved_but_stop_before_continuation_count_prevents_second_dispatch(): void
    {
        $this->within(fn () => app(Credentials::class)->write($this->workspace, 'synthetic-key', [['id' => 'gpt-6-luna', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, 'gpt-6-luna'));
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]));
        $run = $this->submit('openai', 'gpt-6-luna');
        $counts = 0;
        Http::fake(['api.openai.com/v1/responses/input_tokens' => function () use ($run, &$counts) {
            if (++$counts === 2) {
                $this->stop($run);
            }

            return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 100]);
        }]);
        $this->provider->script = fn () => C2ScriptedProvider::known([['id' => 'synthetic-local-tool', 'name' => 'project_context', 'arguments' => '{}']]);
        $this->execute($run);
        $this->execute($run);
        $this->within(function () use ($run) {
            $this->assertSame('cancelled', app(Scope::class)->get('ai_runs', $this->workspace, $run)->state);
            $this->assertSame(1, DB::table('ai_events')->where('type', 'tool.activity')->whereRaw("data->>'status' = ?", ['completed'])->count());
            $this->assertSame(1, DB::table('ai_attempts')->count());
            $this->assertSame(1, DB::table('ai_usage')->count());
        });
        $this->assertSame(1, $this->provider->calls);
        Http::assertSentCount(2);
    }

    #[DataProvider('providers')]
    public function test_near_completion_both_race_orders_have_one_receipt_and_consistent_terminal_state(string $p, string $m): void
    {
        $run = $this->submit($p, $m);
        $this->provider->script = function ($request, $emit) use ($run) {
            $emit('provider.accepted', ['response_id' => 'synthetic-c2-last-token']);
            $emit('message.delta', ['text' => 'C2 SIMULATION: final visible chunk.']);
            $this->stop($run);

            return C2ScriptedProvider::known();
        };
        $this->execute($run);
        $this->execute($run);
        $this->getJson($this->root().'/conversations/'.$this->conversation)->assertJsonPath('runs.0.state', 'cancelled')->assertJsonPath('messages.1.content', 'C2 SIMULATION: final visible chunk.');
        $this->provider->script = null;
        $next = $this->submit($p, $m);
        $this->execute($next);
        $this->postJson($this->root().'/projects/'.$this->project.'/runs/'.$next.'/cancel')->assertJsonPath('requested', false)->assertJsonPath('state', 'completed');
        $this->within(fn () => $this->assertSame(2, DB::table('ai_usage')->count()));
        $this->assertSame(2, $this->provider->calls);
    }

    public static function receiptRaces(): array
    {
        return ['stopped' => [true], 'delivery failure without stop' => [false]];
    }

    #[DataProvider('receiptRaces')]
    public function test_terminal_receipt_survives_a_late_uncertain_transport_result(bool $stop): void
    {
        $run = $this->submit('gemini', 'gemini-3.8-flash');
        $this->provider->script = function ($request, $emit) use ($run, $stop) {
            $emit('provider.accepted', ['response_id' => 'synthetic-c2-terminal']);
            $emit('message.delta', ['text' => 'C2 SIMULATION: known terminal receipt.']);
            $emit('provider.receipt', ['protocol' => 'GenerateContent/v1beta', 'response_id' => 'synthetic-c2-terminal', 'usage' => C2ScriptedProvider::known()['usage']]);
            if ($stop) {
                $this->stop($run);
            }

            return ['outcome' => 'uncertain', 'code' => 'synthetic_c2_late_transport'];
        };
        $this->execute($run);
        $this->execute($run);
        $this->getJson($this->root().'/conversations/'.$this->conversation)->assertJsonPath('runs.0.state', $stop ? 'cancelled' : 'failed')->assertJsonPath('runs.0.usage_pending', false)->assertJsonPath('messages.1.content', 'C2 SIMULATION: known terminal receipt.');
        $this->within(function () {
            $this->assertSame('receipt_received', DB::table('ai_attempts')->value('state'));
            $this->assertNotNull(DB::table('ai_attempts')->value('usage'));
            $this->assertSame(1, DB::table('ai_usage')->count());
            $this->assertSame(15, (int) DB::table('ai_usage')->sum('units'));
            $this->assertSame(0, (int) DB::table('ai_holds')->where('state', 'held')->sum('units'));
        });
        $this->assertSame(1, $this->provider->calls);
        Http::assertNothingSent();
    }

    public function test_concurrent_queued_stops_release_once_and_replay_cannot_dispatch(): void
    {
        $run = $this->submit();
        DB::purge('pgsql');
        DB::purge('migrator');
        $children = [];
        $gates = [];
        for ($i = 0; $i < 2; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $this->assertNotFalse($pair);
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($pair[0]);
                stream_set_timeout($pair[1], 5);
                $ready = fread($pair[1], 1);
                fclose($pair[1]);
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    if ($ready !== '1') {
                        exit(4);
                    }
                    $this->within(fn () => app(Runtime::class)->cancel($this->workspace, $run));
                    exit(0);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            fclose($pair[1]);
            $children[] = $pid;
            $gates[] = $pair[0];
        }
        foreach ($gates as $gate) {
            fwrite($gate, '1');
            fclose($gate);
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->within(function () use ($run) {
            $s = app(Scope::class);
            $this->assertSame('cancelled', $s->get('ai_runs', $this->workspace, $run)->state);
            $this->assertSame(0, (int) $s->get('ai_projects', $this->workspace, $this->project)->budget_reserved);
            $this->assertSame(1, $s->table('ai_events', $this->workspace)->where('run_id', $run)->where('type', 'run.stop_requested')->count());
            $this->assertSame(1, $s->table('ai_events', $this->workspace)->where('run_id', $run)->where('type', 'run.cancelled')->count());
            $this->assertSame(0, $s->table('ai_attempts', $this->workspace)->count());
            $this->assertSame(0, $s->table('ai_usage', $this->workspace)->count());
        });
        $this->get($this->root().'/runs/'.$run.'/events')->assertOk();
        $this->execute($run);
        $this->execute($run);
        $this->assertSame(0, $this->provider->calls);
        Http::assertNothingSent();
    }

    public function test_same_project_membership_does_not_authorize_cancel_refresh_or_replay_of_private_run(): void
    {
        $run = $this->submit();
        $this->actingAs($this->other);
        $this->postJson($this->root().'/projects/'.$this->project.'/runs/'.$run.'/cancel')->assertNotFound();
        $this->getJson($this->root().'/conversations/'.$this->conversation)->assertNotFound();
        $this->get($this->root().'/runs/'.$run.'/events')->assertNotFound();
        $this->actingAs($this->owner);
        $this->stop($run);
        $this->execute($run);
        $this->assertSame(0, $this->provider->calls);
    }
}

final class C2ScriptedProvider implements Provider
{
    public int $calls = 0;

    public ?Closure $script = null;

    public static function known(array $calls = []): array
    {
        return ['outcome' => 'completed', 'response_id' => 'synthetic-c2-known', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'total_tokens' => 15, 'input_tokens_details' => ['cached_tokens' => 0]], 'calls' => $calls, 'continuation' => 'W10=', 'web_calls' => 0];
    }

    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        $this->calls++;
        if ($this->script) {
            return ($this->script)($request, $emit, $cancelled);
        }
        $emit('provider.accepted', ['response_id' => 'synthetic-c2-complete']);
        $emit('message.delta', ['text' => 'C2 SIMULATION: completed.']);

        return self::known();
    }
}
