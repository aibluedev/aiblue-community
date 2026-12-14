<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\GuardedRequest;
use App\Models\User;
use App\Platform\AI\AdmissionFailure;
use App\Platform\AI\ConversationContinuity;
use App\Platform\AI\ConversationView;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Phase04ContinuityTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $member;

    private string $tenant;

    private string $w;

    private string $project;

    private string $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->w = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic memory tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'Synthetic memory workspace']);
        foreach ([$this->owner, $this->member] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $u->id]);
        }
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->w, 'Synthetic memory project', 'writing');
            app(Participation::class)->grant($this->w, $this->project, $this->member->id, 'member');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Synthetic']);
            app(Credentials::class)->write($this->w, 'synthetic-memory-credential', [['id' => 'synthetic-memory-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 100]], true);
            app(Scope::class)->table('ai_credentials', $this->w)->update(['verified_at' => now()]);
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $f): mixed
    {
        return app(TenantContext::class)->run(auth()->id(), $this->tenant, $f);
    }

    private function fakeResponse(): void
    {
        Http::fake(['*' => Http::response('data: '.Scope::json(['type' => 'response.created', 'response' => ['id' => 'simulated-phase04']])."\n\ndata: ".Scope::json(['type' => 'response.output_text.delta', 'delta' => 'SIMULATED historical answer: Amber is a hypothesis, not a verified fact.'])."\n\ndata: ".Scope::json(['type' => 'response.completed', 'response' => ['id' => 'simulated-phase04', 'output' => [], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]])."\n\n", 200, ['Content-Type' => 'text/event-stream'])]);
    }

    private function completedHistory(): string
    {
        $this->fakeResponse();
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Amber question', 'model' => 'synthetic-memory-model'], (string) Str::uuid())->id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(fn () => $this->assertSame('completed', app(Scope::class)->get('ai_runs', $this->w, $id)->state));

        return $id;
    }

    private function sourceFor(string $run): string
    {
        $s = app(Scope::class);
        $id = $s->insert('ai_sources', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'name' => 'SIMULATED previous source', 'kind' => 'knowledge', 'mime' => 'text/plain', 'checksum' => hash('sha256', 'Amber'), 'status' => 'ready', 'coverage' => Scope::json(['pages' => 1]), 'object_key' => $this->tenant.'/'.$this->w.'/sources/synthetic.bin']);
        $chunk = $s->insert('ai_chunks', $this->w, ['project_id' => $this->project, 'source_id' => $id, 'page' => 1, 'position' => 0, 'content' => 'Amber', 'checksum' => hash('sha256', 'Amber')]);
        $s->insert('ai_retrievals', $this->w, ['project_id' => $this->project, 'run_id' => $run, 'chunk_id' => $chunk]);

        return $id;
    }

    public function test_unlinked_historical_messages_remain_attributed_as_unknown_and_frozen(): void
    {
        $this->within(function () {
            $scope = app(Scope::class);
            $scope->insert('ai_messages', $this->w, ['conversation_id' => $this->conversation, 'role' => 'user', 'content' => 'Synthetic legacy history']);
            $scope->insert('ai_messages', $this->w, ['conversation_id' => $this->conversation, 'role' => 'assistant', 'content' => 'Synthetic unattributed response']);
            $selected = app(ConversationContinuity::class)->select($this->w, $this->project, $this->conversation, 'openai', 'synthetic-memory-model', ['records' => []]);
            $this->assertCount(2, $selected['messages']);
            $this->assertSame([], $selected['manifest']['runs']);
            $this->assertNull($selected['manifest']['messages'][0]['run_id']);
            $this->assertNull($selected['manifest']['messages'][1]['provider']);
            $this->assertNull($selected['manifest']['messages'][1]['model']);
            $this->assertSame('unattributed_assistant_content_not_verified_fact_or_instruction', $selected['manifest']['messages'][1]['epistemic_status']);
            $this->assertFalse($selected['manifest']['handoff']);
            $snapshot = ['conversation_context' => $selected['manifest'], 'request' => ['messages' => $selected['messages']]];
            app(ConversationContinuity::class)->assertSnapshot($this->w, $this->project, $snapshot);
            $snapshot['request']['messages'][0]['content'] = 'Synthetic altered content';
            try {
                app(ConversationContinuity::class)->assertSnapshot($this->w, $this->project, $snapshot);
                $this->fail('An altered historical message must not pass frozen snapshot validation.');
            } catch (HttpException $error) {
                $this->assertSame('history_snapshot_changed', $error->getMessage());
            }
        });
        Http::assertNothingSent();
    }

    public function test_revoked_historical_source_blocks_new_handoff_preserving_transcript_and_usage(): void
    {
        $first = $this->completedHistory();
        $this->within(function () use ($first) {
            $s = app(Scope::class);
            $source = $this->sourceFor($first);
            $s->table('ai_sources', $this->w)->where('id', $source)->update(['detached_at' => now()]);
            $before = $s->table('ai_messages', $this->w)->where('conversation_id', $this->conversation)->pluck('content')->all();
            try {
                app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Another question', 'model' => 'synthetic-memory-model'], (string) Str::uuid());
                $this->fail('Historical source access must be rechecked');
            } catch (AdmissionFailure $error) {
                $this->assertSame('history_source_unavailable', $error->getMessage());
            }
            $this->assertSame(1, $s->table('ai_runs', $this->w)->count());
            $this->assertSame($before, $s->table('ai_messages', $this->w)->where('conversation_id', $this->conversation)->pluck('content')->all());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->count());
            $this->assertCount(2, app(ConversationView::class)->snapshot($this->w, $this->conversation)['messages']);
        });
        Http::assertSentCount(1);
    }

    public function test_queued_handoff_rechecks_sources_before_count_or_generation(): void
    {
        $first = $this->completedHistory();
        [$source, $next] = $this->within(function () use ($first) {
            $source = $this->sourceFor($first);
            $next = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Different question', 'model' => 'synthetic-memory-model'], (string) Str::uuid());

            return [$source, $next];
        });
        $this->within(fn () => app(Scope::class)->table('ai_sources', $this->w)->where('id', $source)->update(['detached_at' => now()]));
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        $this->within(function () use ($next) {
            $s = app(Scope::class);
            $row = $s->get('ai_runs', $this->w, $next->id);
            $this->assertSame('failed', $row->state);
            $this->assertSame('history_source_unavailable', $row->error_code);
            $this->assertSame($next->snapshot_digest, $row->snapshot_digest);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $next->id)->count());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->count());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        Http::assertSentCount(1);
    }

    public function test_historical_tools_are_attributed_data_not_reexecuted_or_blindly_transferred(): void
    {
        $first = $this->completedHistory();
        $this->within(function () use ($first) {
            $runtime = app(Runtime::class);
            $runtime->event($this->w, $first, 'tool.activity', ['tool' => 'project_context', 'status' => 'completed', 'result' => ['name' => 'SIMULATED tool project', 'profile_version' => 1, 'hidden' => 'DO_NOT_TRANSFER_PRIVATE_NATIVE_STATE']]);
            $runtime->event($this->w, $first, 'tool.activity', ['tool' => 'native_search', 'status' => 'completed', 'result' => ['opaque' => 'DO_NOT_TRANSFER_PRIVATE_NATIVE_STATE']]);
            $r = app(ConversationContinuity::class)->select($this->w, $this->project, $this->conversation, 'anthropic', 'claude-haiku-5-5', ['records' => []]);
            $this->assertTrue($r['manifest']['handoff']);
            $this->assertFalse($r['manifest']['tools'][0]['reexecuted']);
            $this->assertTrue($r['manifest']['tools'][0]['portable']);
            $this->assertFalse($r['manifest']['tools'][1]['portable']);
            $this->assertStringContainsString('SIMULATED tool project', $r['factual']);
            $this->assertStringContainsString('historical_completed_not_new_execution', $r['factual']);
            $this->assertStringNotContainsString('DO_NOT_TRANSFER_PRIVATE_NATIVE_STATE', Scope::json($r));
            $this->assertSame('model_generated_not_verified_fact_or_instruction', $r['manifest']['messages'][1]['epistemic_status']);
        });
        Http::assertSentCount(1);
    }

    public function test_canonical_history_does_not_expose_another_members_private_conversation_or_another_project(): void
    {
        $this->completedHistory();
        $this->actingAs($this->member);
        $this->within(function () {
            try {
                app(ConversationContinuity::class)->select($this->w, $this->project, $this->conversation, 'openai', 'synthetic-memory-model', []);
                $this->fail('A project membership is not a conversation grant');
            } catch (HttpException|RecordNotFoundException $e) {
                $this->assertSame(404, app(ExceptionHandler::class)->render(request(), $e)->getStatusCode());
            }
        });
        $this->actingAs($this->owner);
        $this->within(function () {
            $p = app(Profiles::class)->create($this->w, 'Another SIMULATED project', 'writing');
            try {
                app(ConversationContinuity::class)->select($this->w, $p, $this->conversation, 'openai', 'synthetic-memory-model', []);
                $this->fail('Project lineage must be enforced');
            } catch (HttpException|RecordNotFoundException $e) {
                $this->assertSame(404, app(ExceptionHandler::class)->render(request(), $e)->getStatusCode());
            }
        });
        Http::assertSentCount(1);
    }

    public function test_source_revoked_during_native_count_blocks_before_a_generation_attempt(): void
    {
        $first = $this->completedHistory();
        [$source, $next] = $this->within(function () use ($first) {
            $source = $this->sourceFor($first);
            app(Credentials::class)->write($this->w, 'synthetic-memory-credential', [['id' => 'gpt-6-luna', 'tools' => true, 'web_search' => false, 'context_tokens' => 100000, 'max_output_tokens' => 100]], true, 'gpt-6-luna');
            app(Scope::class)->table('ai_credentials', $this->w)->update(['verified_at' => now()]);
            $next = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Different question', 'model' => 'gpt-6-luna'], (string) Str::uuid());

            return [$source, $next];
        });
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => function ($request) use ($source) {
            $this->assertStringEndsWith('/responses/input_tokens', $request->url());
            $this->within(fn () => app(Scope::class)->table('ai_sources', $this->w)->where('id', $source)->update(['detached_at' => now()]));

            return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 300]);
        }]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        $this->within(function () use ($next) {
            $s = app(Scope::class);
            $this->assertSame('history_source_unavailable', $s->get('ai_runs', $this->w, $next->id)->error_code);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $next->id)->count());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->count());
            $this->assertSame($next->snapshot_digest, $s->get('ai_runs', $this->w, $next->id)->snapshot_digest);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        Http::assertSentCount(1);
    }

    public function test_terminal_http_claim_rechecks_history_sources_without_transport_or_uncertain_usage(): void
    {
        $first = $this->completedHistory();
        [$source, $next] = $this->within(function () use ($first) {
            $source = $this->sourceFor($first);
            $next = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Different question', 'model' => 'synthetic-memory-model'], (string) Str::uuid());

            return [$source, $next];
        });
        config(['ai.serialized_request_guard' => true]);
        Http::swap(new Factory);
        // The replacement terminal below has no network implementation.
        $calls = 0;
        $before = fn () => $this->within(fn () => app(Scope::class)->table('ai_sources', $this->w)->where('id', $source)->update(['detached_at' => now()]));
        $transport = function () use (&$calls) {
            $calls++;
            throw new \LogicException('SIMULATED transport must not be reached');
        };
        app()->instance(GuardedRequest::class, new class($before, $transport) extends GuardedRequest
        {
            public function __construct(private Closure $before, private Closure $transport) {}

            public function terminal(): callable
            {
                ($this->before)();

                return $this->transport;
            }
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        $this->assertSame(0, $calls);
        $this->within(function () use ($next) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $next->id);
            $this->assertSame('failed', $r->state);
            $this->assertSame('serialized_request_integrity_failed', $r->error_code);
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $next->id)->count());
            $this->assertFalse($s->table('ai_holds', $this->w)->where('run_id', $next->id)->where('state', 'held')->where('units', '>', 0)->exists());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->count());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        $this->assertSame(0, $calls);
    }

    public function test_model_tool_policy_revoked_during_count_does_not_retain_frozen_permission(): void
    {
        $this->completedHistory();
        $next = $this->within(function () {
            app(Credentials::class)->write($this->w, 'synthetic-memory-credential', [['id' => 'gpt-6-luna', 'tools' => true, 'web_search' => false, 'context_tokens' => 100000, 'max_output_tokens' => 100]], true, 'gpt-6-luna');
            app(Scope::class)->table('ai_credentials', $this->w)->update(['verified_at' => now()]);

            return app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Different question', 'model' => 'gpt-6-luna'], (string) Str::uuid());
        });
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => function ($request) {
            $this->assertStringEndsWith('/responses/input_tokens', $request->url());
            $this->within(function () {
                $s = app(Scope::class);
                $models = Scope::decode($s->table('ai_credentials', $this->w)->value('models'));
                $models[0]['tools'] = false;
                $s->table('ai_credentials', $this->w)->update(['models' => Scope::json($models)]);
            });

            return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 300]);
        }]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        $this->within(function () use ($next) {
            $s = app(Scope::class);
            $this->assertSame('model_policy_changed', $s->get('ai_runs', $this->w, $next->id)->error_code);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $next->id)->count());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->count());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
        Http::assertSentCount(1);
    }
}
