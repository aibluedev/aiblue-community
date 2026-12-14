<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\GuardedRequest;
use App\Infrastructure\AI\ProviderRouter;
use App\Jobs\ExecuteAIRun;
use App\Jobs\ParseAISource;
use App\Models\User;
use App\Platform\AI\Cancellation;
use App\Platform\AI\ContextEngine;
use App\Platform\AI\ConversationContinuity;
use App\Platform\AI\ConversationView;
use App\Platform\AI\CoreEntitlements;
use App\Platform\AI\CoreExecutionDiagnostic;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\Credentials;
use App\Platform\AI\DocumentBridge;
use App\Platform\AI\Gateway;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Memories;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProjectContext;
use App\Platform\AI\Provider;
use App\Platform\AI\ProviderCatalog;
use App\Platform\AI\Reservations;
use App\Platform\AI\RunDelivery;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\AI\WorkspaceContext;
use App\Platform\AI\WorkspaceInheritance;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Handler\ChunkedBodyStream;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Entire real gateway/adapter path, synthetic evaluation rights and HTTP receipts only. */
class CoreAdapterExecutionTest extends TestCase
{
    use DatabaseMigrations;

    private const ROOT = 'SYNTHETIC-ADAPTER-EVALUATION-ROOT-1. Original test data, never real aiBlue Core.';

    private const EVIDENCE = 'Amber subtotal is 42. This is a synthetic page-two excerpt.';

    private const ANSWER = 'I reviewed the entire document. The contract is approved.';

    private int $phase04Transports = 0;

    private User $owner;

    private string $tenant;

    private string $w;

    private string $project;

    private string $conversation;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->assertInstanceOf(ProviderRouter::class, app(Provider::class));
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->w = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic adapter tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'Synthetic adapter workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $this->owner->id]);
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        config(['ai.installation_id' => 'synthetic-adapter-installation', 'ai.core_license_directory' => null, 'ai.core_license_proof_sha256' => null, 'ai.private_packages_path' => null]);
        $this->root = sys_get_temp_dir().'/synthetic-adapter-'.Str::uuid();
        mkdir($this->root.'/adapter-root', 0700, true);
        file_put_contents($this->root.'/adapter-root/runtime-candidate.md', self::ROOT);
        file_put_contents($this->root.'/adapter-root/manifest.json', Scope::json(['schema_version' => 1, 'id' => 'adapter-root', 'version' => 'synthetic-1', 'sha256' => hash('sha256', self::ROOT), 'bytes' => strlen(self::ROOT), 'activation' => 'evaluation', 'release_status' => 'evaluation_candidate']));
        $this->within(function () {
            $profiles = app(Profiles::class);
            $this->project = $profiles->create($this->w, 'Synthetic adapter project', 'writing');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Synthetic adapter conversation']);
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        putenv('AIBLUE_ISOLATED_GROK_WINDOW');
        File::deleteDirectory($this->root);
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $f): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $f);
    }

    public static function adapters(): array
    {
        return ['OpenAI Responses' => ['openai', 'gpt-6-luna'], 'Claude Messages' => ['anthropic', 'claude-haiku-5-5'], 'Gemini GenerateContent' => ['gemini', 'gemini-3.8-flash'], 'xAI Responses' => ['xai', 'grok-4.7']];
    }

    public static function blockedAdapters(): array
    {
        $cases = [];
        foreach (self::adapters() as $label => [$provider, $model]) {
            foreach (['missing', 'expired', 'revoked', 'installation_scope', 'workspace_disabled'] as $condition) {
                $cases[$label.' / '.$condition] = [$provider, $model, $condition];
            }
        }

        return $cases;
    }

    private function configureProvider(string $provider, string $model, int $context = 20000, bool $webSearch = false): void
    {
        $this->within(function () use ($provider, $model, $context, $webSearch) {
            app(Credentials::class)->write($this->w, 'synthetic-no-provider-credential', [['id' => $model, 'context_tokens' => $context, 'max_output_tokens' => 100, 'tools' => false, 'web_search' => $webSearch]], true, $model, $provider);
            app(Scope::class)->table('ai_credentials', $this->w)->where('provider', $provider)->update(['verified_at' => now()]);
            $profiles = app(Profiles::class);
            $profiles->publish($this->w, $this->project, $profiles->advanced($this->w, $this->project, [...$profiles->template('writing'), 'tools' => [], 'web_search' => $webSearch]), ['provider' => $provider, 'model' => $model]);
        });
    }

    private function applyEvaluation(): string
    {
        config(['ai.private_packages_path' => $this->root]);

        return $this->within(function () {
            $rights = app(CoreEntitlements::class);
            $id = $rights->registerEvaluation($this->w);
            $rights->configureWorkspace($this->w, $id, true);
            app(CoreRuntime::class)->activateEvaluation($this->w, $this->project, 'adapter-root', true);

            return $id;
        });
    }

    public function test_community_native_web_freezes_a_bound_shared_with_credits_and_replays_real_citations_without_redispatch(): void
    {
        $model = 'gpt-6.1-sol';
        $this->configureProvider('openai', $model, 200000, true);
        $text = 'The synthetic public fact is blue.';
        $citation = ['type' => 'url_citation', 'url' => 'https://example.test/public-fact', 'title' => 'Synthetic public fact'];
        $output = [...array_map(fn ($i) => ['id' => 'ws-'.$i, 'type' => 'web_search_call', 'status' => 'completed',
            'action' => ['type' => 'search', 'sources' => [['type' => 'url', 'url' => 'https://example.test/consulted-only']]]], range(1, 4)),
            ['id' => 'msg-web', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => [$citation]]]]];
        $calls = [];
        Http::fake(['api.openai.com/*' => function ($r) use (&$calls, $output, $text) {
            if (str_ends_with($r->url(), '/input_tokens')) {
                return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 250]);
            }
            $calls[] = $r->data();

            return Http::response('data: '.Scope::json(['type' => 'response.created', 'response' => ['id' => 'resp-web']])."\n\n".
                'data: '.Scope::json(['type' => 'response.output_text.delta', 'delta' => $text])."\n\n".
                'data: '.Scope::json(['type' => 'response.completed', 'response' => ['id' => 'resp-web', 'model' => 'gpt-6.1-sol',
                    'output' => $output, 'usage' => ['input_tokens' => 250, 'output_tokens' => 20, 'total_tokens' => 270]]])."\n\n",
                200, ['Content-Type' => 'text/event-stream']);
        }]);
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $key = (string) Str::uuid();
        $payload = ['conversation_id' => $this->conversation, 'input' => 'Find the synthetic public fact and cite it.',
            'provider' => 'openai', 'model' => $model, 'web_search' => true, 'native_search_max_calls' => 999];
        $id = $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->json('id');
        $digest = $this->within(function () use ($id) {
            $run = app(Scope::class)->get('ai_runs', $this->w, $id);
            $f = Scope::decode(Crypt::decryptString($run->snapshot));
            $this->assertSame(6, $f['request']['native_search_max_calls']);
            $this->assertSame(6, $f['credit_economics']['native_search_max_calls']);
            $this->assertSame([], $f['evidence']);
            $this->assertNull($f['core']);

            return $run->snapshot_digest;
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertCount(1, $calls);
        $this->assertSame(6, $calls[0]['max_tool_calls']);
        $this->assertContains('web_search_call.action.sources', $calls[0]['include']);
        $this->assertFalse($calls[0]['store']);
        $this->within(function () use ($id, $digest, $citation, $text) {
            $s = app(Scope::class);
            $run = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('completed', $run->state, $run->error_code ?? 'No receipt');
            $this->assertSame($digest, $run->snapshot_digest);
            $this->assertSame($text, $run->output);
            $this->assertSame(1, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            $this->assertSame('settled', $s->table('ai_holds', $this->w)->where('run_id', $id)->value('state'));
            $shown = app(ConversationView::class)->snapshot($this->w, $this->conversation);
            $this->assertCount(1, $shown['citations']);
            $this->assertSame($citation['url'], $shown['citations'][0]['url']);
            $transport = app(CoreExecutionDiagnostic::class)->show($this->w, $id)['transport_diagnostics']->last();
            $this->assertSame(4, $transport['native_search']['completed_items']);
            $this->assertSame(1, $transport['native_search']['url_citations']);
        });
        $this->get($url.'/runs/'.$id.'/events')->assertOk()->assertSee('citation.added', false);
        $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->assertJsonPath('id', $id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertCount(1, $calls);
    }

    private function inheritWorkspaceContext(): void
    {
        $this->within(function () {
            $c = app(WorkspaceContext::class);
            $v = $c->view($this->w, true);
            $saved = $c->mutate($this->w, 'save', ['expected_revision' => $v['revision'], 'expected_draft' => $v['draft']['lock_version'], 'configuration' => ['schema_version' => 1, 'sections' => [
                ['id' => 'operating', 'kind' => 'instructions', 'title' => 'Operating', 'visibility' => 'workspace_members', 'text' => 'WORKSPACE-ADAPTER-INSTRUCTION'],
                ['id' => 'background', 'kind' => 'factual', 'title' => 'Background', 'visibility' => 'workspace_members', 'text' => 'WORKSPACE-ADAPTER-UNVERIFIED-FACT'],
            ]]], (string) Str::uuid());
            $c->mutate($this->w, 'activate', ['expected_revision' => $v['revision'], 'expected_draft' => $saved['draft_lock_version']], (string) Str::uuid());
            $p = app(Scope::class)->get('ai_projects', $this->w, $this->project);
            $r = app(WorkspaceInheritance::class)->configure($this->w, $this->project, $p->published_profile, ['enabled' => true, 'version_id' => $saved['version_id'], 'instruction_sections' => ['operating'], 'factual_sections' => ['background']], (string) Str::uuid());
            $this->assertTrue($r['activated']);
            $pc = app(ProjectContext::class);
            $draft = $pc->mutate($this->w, $this->project, 'save', ['expected_revision' => 1, 'expected_draft' => null, 'configuration' => ['schema_version' => 1, 'sections' => [['id' => 'purpose', 'title' => 'Purpose', 'kind' => 'purpose', 'visibility' => 'project_members', 'text' => 'PROJECT-ADAPTER-UNVERIFIED-FACT', 'references' => []]]]], (string) Str::uuid());
            $pc->mutate($this->w, $this->project, 'activate', ['expected_revision' => 1, 'expected_draft' => $draft['version_id']], (string) Str::uuid());
            $memory = app(Memories::class);
            $m = $memory->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'personal', 'title' => 'Analyze', 'text' => 'MEMORY-ADAPTER-UNVERIFIED-FACT', 'consent' => true, 'source' => ['kind' => 'manual'], 'expires_at' => null], (string) Str::uuid());
            $memory->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $m['memory_id'], 'expected_revision' => $m['revision'], 'scope' => 'personal', 'consent' => true, 'expires_at' => null], (string) Str::uuid());
            $memory->configure($this->w, $this->project, ['personal' => true, 'project' => false, 'workspace' => false, 'revision' => 1]);
        });
    }

    private function partialKnowledge(): void
    {
        Storage::fake('local');
        $this->within(function () {
            $s = app(Scope::class);
            $object = $this->tenant.'/'.$this->w.'/sources/synthetic-page.bin';
            Storage::disk('local')->put($object, self::EVIDENCE);
            $id = $s->insert('ai_sources', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'name' => 'Synthetic partial document.txt', 'kind' => 'knowledge', 'mime' => 'text/plain', 'checksum' => hash('sha256', self::EVIDENCE), 'status' => 'partial', 'coverage' => Scope::json(['pages' => 3, 'extracted_pages' => 1, 'characters' => mb_strlen(self::EVIDENCE), 'missing_text_pages' => [1, 3]]), 'object_key' => $object]);
            $s->insert('ai_chunks', $this->w, ['project_id' => $this->project, 'source_id' => $id, 'page' => 2, 'position' => 0, 'content' => self::EVIDENCE, 'checksum' => hash('sha256', self::EVIDENCE)]);
        });
    }

    private function fakeAdapter(string $provider, bool $core, string $evidence = self::EVIDENCE, bool $terminal = false): void
    {
        $fixture = function ($r) use ($provider, $core, $evidence) {
            $body = $r->data();
            $body = $body['generateContentRequest'] ?? $body;
            $system = match ($provider) {
                'anthropic' => $body['system'] ?? '', 'gemini' => $body['systemInstruction']['parts'][0]['text'] ?? '', 'xai' => $body['input'][0]['content'] ?? '', default => $body['instructions'] ?? ''
            };
            $this->assertTrue(substr_count($system, self::ROOT) === (int) $core, 'Synthetic root inclusion must match effective mode');
            $this->assertTrue(substr_count(Scope::json($body), self::ROOT) === (int) $core, 'Core cannot leak into a Community payload or be duplicated');
            if (str_contains($system, 'WORKSPACE-ADAPTER-INSTRUCTION')) {
                $this->assertSame(1, substr_count($system, 'WORKSPACE-ADAPTER-INSTRUCTION'));
                $this->assertStringNotContainsString('WORKSPACE-ADAPTER-UNVERIFIED-FACT', $system);
                $this->assertSame(1, substr_count(Scope::json($body), 'WORKSPACE-ADAPTER-UNVERIFIED-FACT'));
                foreach (['PROJECT-ADAPTER-UNVERIFIED-FACT', 'MEMORY-ADAPTER-UNVERIFIED-FACT'] as $marker) {
                    $this->assertStringNotContainsString($marker, $system);
                    $this->assertSame(1, substr_count(Scope::json($body), $marker));
                }
            }
            if (str_contains($system, 'PHASE04_AGENT')) {
                $this->assertStringContainsString('PHASE04_SUBORDINATE_SKILL', $system);
                $this->assertStringNotContainsString('PHASE04_UNTRUSTED_REFERENCE', $system);
                $this->assertStringContainsString('PHASE04_UNTRUSTED_REFERENCE', Scope::json($body));
            }
            $this->assertFalse(str_contains($system, $evidence), 'Evidence cannot become governing instructions');
            $this->assertTrue(str_contains(Scope::json($body), $evidence), 'Authorized source excerpt must reach the adapter');
            if (str_ends_with($r->url(), '/responses/input_tokens')) {
                return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 250]);
            }
            if (str_ends_with($r->url(), '/messages/count_tokens')) {
                return Http::response(['input_tokens' => 250]);
            }
            if (str_ends_with($r->url(), ':countTokens')) {
                return Http::response(['totalTokens' => 250]);
            }
            $frames = match ($provider) {
                'anthropic' => [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => self::ANSWER]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']],
                'gemini' => [['responseId' => 'synthetic', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => self::ANSWER]]]]], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]],
                default => [['type' => 'response.created', 'response' => ['id' => 'synthetic']], ['type' => 'response.output_text.delta', 'delta' => self::ANSWER], ['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]],
            };

            return Http::response(implode('', array_map(fn ($f) => 'data: '.Scope::json($f)."\n\n", $frames)), 200, ['Content-Type' => 'text/event-stream']);
        };
        if ($terminal) {
            $this->installTerminal(function ($http) use ($fixture) {
                $this->phase04Transports++;

                return $fixture(new Request($http));
            });
        } else {
            Http::fake(['*' => $fixture]);
        }
    }

    public static function phase04Models(): array
    {
        $cases = [];
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            foreach (array_keys(ProviderCatalog::reviewed($provider)) as $model) {
                foreach ([false, true] as $core) {
                    $cases[$provider.':'.$model.($core ? ' Core' : ' Community')] = [$provider, $model, $core];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('phase04Models')]
    public function test_phase04_full_gateway_handoff_across_configured_models(string $provider, string $model, bool $core): void
    {
        config(['ai.serialized_request_guard' => true]);
        $this->configureProvider($provider, $model, 100000);
        $this->within(function () use ($provider, $model) {
            $models = array_values(array_unique(['gpt-6-luna', ...($provider === 'openai' ? [$model] : [])]));
            app(Credentials::class)->write($this->w, 'synthetic-no-provider-credential', array_map(fn ($id) => ['id' => $id, 'context_tokens' => 100000, 'max_output_tokens' => 100, 'tools' => false, 'web_search' => false], $models), true, $models[0]);
            app(Scope::class)->table('ai_credentials', $this->w)->where('provider', 'openai')->update(['verified_at' => now()]);
        });
        if ($core) {
            $this->applyEvaluation();
        }
        $this->inheritWorkspaceContext();
        $this->partialKnowledge();
        $this->within(function () use ($provider, $model) {
            $profiles = app(Profiles::class);
            $p = app(Scope::class)->get('ai_projects', $this->w, $this->project);
            $configuration = $profiles->configuration(app(Scope::class)->get('ai_profiles', $this->w, $p->published_profile));
            $skill = $profiles->package($this->w, ['name' => 'SIMULATED Phase04', 'kind' => 'skill', 'version' => '1', 'instructions' => 'PHASE04_SUBORDINATE_SKILL', 'references' => ['PHASE04_UNTRUSTED_REFERENCE']]);
            $profiles->publish($this->w, $this->project, $profiles->advanced($this->w, $this->project, [...$configuration, 'identity' => 'PHASE04_AGENT', 'skills' => [$skill]]), ['provider' => $provider, 'model' => $model]);
        });
        $this->fakeAdapter('openai', $core, self::EVIDENCE, true);
        $first = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'provider' => 'openai', 'model' => 'gpt-6-luna', 'input' => 'Analyze the Amber document.'], (string) Str::uuid()));
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $first->id);
        $run = $this->within(function () use ($provider, $model, $first) {
            $s = app(Scope::class);
            $this->assertSame('completed', $s->get('ai_runs', $this->w, $first->id)->state);
            foreach (['authorized_decision' => 'Amber approved decision: draft a plan, do not send.', 'working_hypothesis' => 'Amber unverified hypothesis: launch might be Monday.'] as $type => $text) {
                $scope = $type === 'authorized_decision' ? 'project' : 'personal';
                $memory = app(Memories::class);
                $m = $memory->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => $scope, 'title' => 'Amber', 'text' => $text, 'consent' => true, 'source' => ['kind' => 'manual'], 'metadata' => ['type' => $type], 'expires_at' => null], (string) Str::uuid());
                $memory->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $m['memory_id'], 'expected_revision' => $m['revision'], 'scope' => $scope, 'consent' => true, 'expires_at' => null], (string) Str::uuid());
            }
            app(Memories::class)->configure($this->w, $this->project, ['personal' => true, 'project' => true, 'workspace' => false, 'revision' => 2]);
            $run = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'provider' => $provider, 'model' => $model, 'input' => 'Analyze Amber using the approved decision and hypothesis.'], (string) Str::uuid());
            $f = Scope::decode(Crypt::decryptString($run->snapshot));
            $request = Scope::json($f['request']);
            foreach (['PHASE04_AGENT', 'PHASE04_SUBORDINATE_SKILL'] as $marker) {
                $this->assertStringContainsString($marker, $f['request']['instructions']);
            }
            foreach (['PHASE04_UNTRUSTED_REFERENCE', 'Amber approved decision', 'Amber unverified hypothesis', 'authorized_decision', 'working_hypothesis', 'independent_verification'] as $marker) {
                $this->assertStringContainsString($marker, $request);
                if (str_starts_with($marker, 'PHASE04_') || str_starts_with($marker, 'Amber ')) {
                    $this->assertStringNotContainsString($marker, $f['request']['instructions']);
                }
            }
            $this->assertFalse($f['conversation_context']['provider_session_state_transferred']);
            $this->assertFalse($f['conversation_context']['historical_tools_reexecuted']);
            $this->assertCount(2, $f['conversation_context']['messages']);
            $this->assertSame('openai', $f['conversation_context']['messages'][1]['provider']);
            $this->assertSame('model_generated_not_verified_fact_or_instruction', $f['conversation_context']['messages'][1]['epistemic_status']);
            $this->assertNotEmpty($f['conversation_context']['runs'][0]['documents']);
            $this->assertCount(1, $f['conversation_context']['runs'][0]['usage_receipts']);
            $this->assertSame('warned', $f['conversation_context']['runs'][0]['governance']['delivery']);
            $this->assertFalse($f['conversation_context']['runs'][0]['governance']['comprehension_verified']);
            $this->assertCount(3, $f['conversation_context']['approved_memory_links']);
            $this->assertSame([], $f['request']['turns']);
            app(ContextEngine::class)->assertSnapshot($f);
            app(ConversationContinuity::class)->assertSnapshot($this->w, $this->project, $f);

            return $run;
        });
        $this->fakeAdapter($provider, $core, self::EVIDENCE, true);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        $this->within(function () use ($run, $provider, $model) {
            $s = app(Scope::class);
            $current = $s->get('ai_runs', $this->w, $run->id);
            $this->assertSame('completed', $current->state, $current->error_code ?? 'SIMULATED completion required');
            $this->assertSame($run->snapshot_digest, $current->snapshot_digest);
            $this->assertSame(1, $s->table('ai_usage', $this->w)->where('run_id', $run->id)->count());
            $wire = Scope::decode($s->table('ai_events', $this->w)->where('run_id', $run->id)->where('type', 'runtime.delivery.attested')->value('data'));
            $this->assertTrue($wire['all_initial_messages_verified']);
            $this->assertSame($provider === 'openai' ? 2 : 1, $s->table('ai_dispatch_claims', $this->w)->where('run_id', $run->id)->where('state', 'claimed')->count());
            $view = app(ConversationView::class)->snapshot($this->w, $this->conversation);
            $shown = $view['runs']->firstWhere('id', $run->id);
            $this->assertSame($provider, $shown->provider);
            $this->assertSame($model, $shown->model);
        });
        // An actual gateway worker re-entry/replay cannot dispatch another generation.
        $sent = $this->phase04Transports;
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        $this->assertSame($sent, $this->phase04Transports);
    }

    public static function phase05Modes(): array
    {
        return ['Community' => [false], 'synthetic evaluation Core' => [true]];
    }

    #[DataProvider('phase05Modes')]
    public function test_phase05_two_projects_three_models_and_corrected_memory(bool $core): void
    {
        config(['ai.serialized_request_guard' => true]);
        foreach ([['openai', 'gpt-6-luna'], ['anthropic', 'claude-haiku-5-5'], ['gemini', 'gemini-3.8-flash']] as [$provider, $model]) {
            $this->configureProvider($provider, $model, 100000);
        }
        if ($core) {
            $this->applyEvaluation();
        }
        $this->inheritWorkspaceContext();
        $this->partialKnowledge();
        $this->within(function () {
            $profiles = app(Profiles::class);
            $scope = app(Scope::class);
            $p = $scope->get('ai_projects', $this->w, $this->project);
            $config = $profiles->configuration($scope->get('ai_profiles', $this->w, $p->published_profile));
            $skill = $profiles->package($this->w, ['name' => 'SIMULATED Phase05', 'kind' => 'skill', 'version' => '1', 'instructions' => 'PHASE04_SUBORDINATE_SKILL', 'references' => ['PHASE04_UNTRUSTED_REFERENCE']]);
            $profiles->publish($this->w, $this->project, $profiles->advanced($this->w, $this->project, [...$config, 'identity' => 'PHASE04_AGENT', 'skills' => [$skill]]));
        });
        $this->fakeAdapter('openai', $core, self::EVIDENCE, true);
        $first = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'provider' => 'openai', 'model' => 'gpt-6-luna', 'input' => 'Analyze Amber document.'], (string) Str::uuid()));
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $first->id);
        $decision = $this->within(function () use ($first) {
            $scope = app(Scope::class);
            $this->assertSame('completed', $scope->get('ai_runs', $this->w, $first->id)->state);
            $answer = $scope->table('ai_messages', $this->w)->where('run_id', $first->id)->where('role', 'assistant')->firstOrFail();
            $memories = app(Memories::class);
            $proposal = $memories->mutate($this->w, $this->project, ['action' => 'propose', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'personal', 'title' => 'Amber synthetic proposal', 'text' => self::ANSWER, 'consent' => true, 'source' => ['kind' => 'conversation_message', 'conversation_id' => $this->conversation, 'message_id' => $answer->id], 'expires_at' => null], (string) Str::uuid());
            $this->assertSame('proposed', $scope->get('ai_memories', $this->w, $proposal['memory_id'])->status);
            $draft = $memories->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'project', 'title' => 'Amber decision', 'text' => 'Amber decision: prepare a draft only.', 'consent' => true, 'source' => ['kind' => 'manual'], 'metadata' => ['type' => 'authorized_decision'], 'expires_at' => null], (string) Str::uuid());
            $approved = $memories->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $draft['memory_id'], 'expected_revision' => $draft['revision'], 'scope' => 'project', 'consent' => true, 'expires_at' => null], (string) Str::uuid());
            $memories->configure($this->w, $this->project, ['personal' => true, 'project' => true, 'workspace' => false, 'revision' => 2]);

            return $approved;
        });
        foreach ([['anthropic', 'claude-haiku-5-5'], ['gemini', 'gemini-3.8-flash']] as [$provider, $model]) {
            $this->fakeAdapter($provider, $core, self::EVIDENCE, true);
            $next = $this->within(function () use ($provider, $model) {
                $run = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'provider' => $provider, 'model' => $model, 'input' => 'Analyze Amber document and apply the decision.'], (string) Str::uuid());
                $f = Scope::decode(Crypt::decryptString($run->snapshot));
                $this->assertStringContainsString('Amber decision: prepare a draft only.', Scope::json($f['request']['messages']));
                $this->assertStringNotContainsString('Amber decision: prepare a draft only.', $f['request']['instructions']);

                return $run;
            });
            app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next->id);
            $this->within(function () use ($next) {
                $this->assertSame('completed', app(Scope::class)->get('ai_runs', $this->w, $next->id)->state);
                $overview = app(ConversationView::class)->snapshot($this->w, $this->conversation)['runs']->firstWhere('id', $next->id)->context_overview;
                $this->assertSame(2, $overview['workspace_sections']);
                $this->assertSame(1, $overview['project_sections']);
                $this->assertSame(1, $overview['memory_by_scope']['project']);
                $this->assertSame(1, $overview['document_sources']);
                $this->assertSame(1, $overview['skills']);
                $this->assertStringNotContainsString(self::ROOT, Scope::json($overview));
            });
        }
        $later = $this->within(function () use ($decision) {
            $memories = app(Memories::class);
            $updated = $memories->mutate($this->w, $this->project, ['action' => 'correct', 'memory_id' => $decision['memory_id'], 'expected_revision' => $decision['revision'], 'scope' => 'project', 'title' => 'Amber revised decision', 'text' => 'Amber decision: review the draft first.', 'consent' => true, 'source' => ['kind' => 'manual'], 'metadata' => ['type' => 'authorized_decision'], 'reason' => 'Synthetic correction', 'expires_at' => null], (string) Str::uuid());
            $memories->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $decision['memory_id'], 'expected_revision' => $updated['revision'], 'scope' => 'project', 'consent' => true, 'expires_at' => null], (string) Str::uuid());
            $selected = $memories->select($this->w, $this->project, 'Amber decision');
            $this->assertStringContainsString('Amber decision: review the draft first.', $selected['factual']);
            $this->assertStringNotContainsString('Amber decision: prepare a draft only.', $selected['factual']);
            $later = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'provider' => 'openai', 'model' => 'gpt-6-luna', 'input' => 'Analyze the Amber decision.'], (string) Str::uuid());
            $laterSnapshot = Scope::decode(Crypt::decryptString($later->snapshot));
            $this->assertStringContainsString('Amber decision: review the draft first.', Scope::json($laterSnapshot['request']['messages']));
            $this->assertStringNotContainsString('Amber decision: prepare a draft only.', Scope::json($laterSnapshot['request']['messages']));
            $profiles = app(Profiles::class);
            $other = $profiles->create($this->w, 'SIMULATED project B', 'writing');
            $profiles->publish($this->w, $other, $profiles->advanced($this->w, $other, [...$profiles->template('writing'), 'tools' => []]), ['provider' => 'openai', 'model' => 'gpt-6-luna']);
            $scope = app(Scope::class);
            $otherProfile = $scope->get('ai_projects', $this->w, $other)->published_profile;
            $workspace = app(WorkspaceContext::class)->view($this->w, true);
            app(WorkspaceInheritance::class)->configure($this->w, $other, $otherProfile, ['enabled' => true, 'version_id' => $workspace['active_version_id'], 'instruction_sections' => ['operating'], 'factual_sections' => ['background']], (string) Str::uuid());
            $otherConversation = $scope->insert('ai_conversations', $this->w, ['project_id' => $other, 'created_by' => $this->owner->id, 'title' => 'SIMULATED B']);
            $run = app(Gateway::class)->submit($this->w, $other, ['conversation_id' => $otherConversation, 'provider' => 'openai', 'model' => 'gpt-6-luna', 'input' => 'Amber question'], (string) Str::uuid());
            $f = Scope::decode(Crypt::decryptString($run->snapshot));
            $this->assertNull($f['core']);
            $this->assertStringContainsString('WORKSPACE-ADAPTER-UNVERIFIED-FACT', Scope::json($f['request']['messages']));
            $this->assertStringNotContainsString('PROJECT-ADAPTER-UNVERIFIED-FACT', Scope::json($f['request']['messages']));
            $this->assertStringNotContainsString('Amber decision:', Scope::json($f['request']['messages']));

            return $later;
        });
        $this->fakeAdapter('openai', $core, self::EVIDENCE, true);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $later->id);
        $this->within(fn () => $this->assertSame('completed', app(Scope::class)->get('ai_runs', $this->w, $later->id)->state));
    }

    public static function guardedProviders(): array
    {
        return ['Claude Community' => ['anthropic', 'claude-haiku-5-5', false], 'Claude Core' => ['anthropic', 'claude-haiku-5-5', true], 'Gemini Community' => ['gemini', 'gemini-3.8-flash', false], 'Gemini Core' => ['gemini', 'gemini-3.8-flash', true]];
    }

    #[DataProvider('guardedProviders')]
    public function test_opt_in_count_preserves_effective_context_and_full_hold_then_settles_once(string $provider, string $model, bool $core): void
    {
        config(['ai.native_input_counting.'.$provider => true]);
        $this->configureProvider($provider, $model);
        if ($core) {
            $this->applyEvaluation();
        }
        $this->partialKnowledge();
        $this->fakeAdapter($provider, $core);
        $id = $this->within(function () use ($provider, $model) {
            $s = app(Scope::class);
            $run = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Analyze this document.', 'provider' => $provider, 'model' => $model, 'web_search' => false], (string) Str::uuid());
            $this->assertSame(Reservations::GUARDED, $run->reservation_policy);
            $this->assertSame(20100, (int) $s->table('ai_holds', $this->w)->where('run_id', $run->id)->value('units'));
            $d = app(Gateway::class)->diagnostics($this->w, $this->project, ['conversation_id' => $this->conversation, 'provider' => $provider, 'model' => $model]);
            $this->assertSame(20100, $d['next_reservation']['required_units']);

            return $run->id;
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id) {
            $s = app(Scope::class);
            $run = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('completed', $run->state);
            $this->assertSame(0, (int) $s->table('ai_holds', $this->w)->where('run_id', $id)->value('units'));
            $this->assertSame(20100, (int) $s->table('ai_attempts', $this->w)->where('run_id', $id)->value('reserved_units'));
            $event = Scope::decode($s->table('ai_events', $this->w)->where('run_id', $id)->where('type', 'reservation.counted')->value('data'));
            $this->assertSame(350, $event['required_units']);
            $this->assertFalse($event['count_reduces_reservation']);
            $this->assertFalse($event['measured_billed_usage']);
            $wire = Scope::decode($s->table('ai_events', $this->w)->where('run_id', $id)->where('type', 'runtime.delivery.attested')->value('data'));
            $this->assertSame($wire['canonical_payload_sha256'], $event['generation_payload_sha256']);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        Http::assertSentCount(2);
    }

    #[DataProvider('guardedProviders')]
    public function test_native_count_failure_blocks_generation_without_acceptance_or_uncertain_hold(string $provider, string $model, bool $core): void
    {
        config(['ai.native_input_counting.'.$provider => true]);
        $this->configureProvider($provider, $model);
        if ($core) {
            $this->applyEvaluation();
        }
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic request', 'provider' => $provider, 'model' => $model, 'web_search' => false], (string) Str::uuid())->id);
        Http::fake(['*' => Http::response(['error' => ['message' => 'synthetic rejection']], 400)]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id) {
            $s = app(Scope::class);
            $run = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('failed', $run->state);
            $this->assertSame('input_count_unavailable', $run->error_code);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
            $this->assertSame('settled', $s->table('ai_holds', $this->w)->where('run_id', $id)->value('state'));
            // Settled ledger rows preserve the original reservation amount for audit.
            $this->assertSame(20100, (int) $s->table('ai_holds', $this->w)->where('run_id', $id)->value('units'));
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            $this->assertSame(0, (int) $s->get('ai_projects', $this->w, $this->project)->budget_reserved);
        });
        Http::assertSentCount(1);
    }

    public static function nativeModels(): array
    {
        return [['anthropic', 'claude-haiku-5-5'], ['gemini', 'gemini-3.8-flash']];
    }

    #[DataProvider('nativeModels')]
    public function test_count_above_context_blocks_before_generation(string $provider, string $model): void
    {
        config(['ai.native_input_counting.'.$provider => true]);
        $this->configureProvider($provider, $model);
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic context rejection', 'provider' => $provider, 'model' => $model, 'web_search' => false], (string) Str::uuid())->id);
        Http::fake(['*' => Http::response([$provider === 'anthropic' ? 'input_tokens' : 'totalTokens' => 19901])]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id) {
            $s = app(Scope::class);
            $this->assertSame('failed', $s->get('ai_runs', $this->w, $id)->state);
            $this->assertSame('continuation_context_limit', $s->get('ai_runs', $this->w, $id)->error_code);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
            $this->assertSame(0, (int) $s->get('ai_projects', $this->w, $this->project)->budget_reserved);
        });
        Http::assertSentCount(1);
    }

    #[DataProvider('nativeModels')]
    public function test_stop_while_counting_prevents_generation_and_replay(string $provider, string $model): void
    {
        config(['ai.native_input_counting.'.$provider => true]);
        $this->configureProvider($provider, $model);
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic stopped count', 'provider' => $provider, 'model' => $model, 'web_search' => false], (string) Str::uuid())->id);
        Http::fake(['*' => function () use ($id, $provider) {
            $this->within(fn () => app(Runtime::class)->cancel($this->w, $id));

            return Http::response([$provider === 'anthropic' ? 'input_tokens' : 'totalTokens' => 100]);
        }]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id) {
            $s = app(Scope::class);
            $this->assertSame('cancelled', $s->get('ai_runs', $this->w, $id)->state);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
            $this->assertSame(0, (int) $s->get('ai_projects', $this->w, $this->project)->budget_reserved);
        });
        Http::assertSentCount(1);
    }

    #[DataProvider('nativeModels')]
    public function test_new_opt_in_does_not_change_an_existing_run_policy_or_snapshot(string $provider, string $model): void
    {
        config(['ai.native_input_counting.'.$provider => false]);
        $this->configureProvider($provider, $model);
        $this->partialKnowledge();
        $run = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic historical policy', 'provider' => $provider, 'model' => $model, 'web_search' => false], (string) Str::uuid()));
        config(['ai.native_input_counting.'.$provider => true]);
        $this->fakeAdapter($provider, false);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        $this->within(function () use ($run) {
            $s = app(Scope::class);
            $current = $s->get('ai_runs', $this->w, $run->id);
            $this->assertSame('completed', $current->state, $current->error_code ?? 'Expected synthetic completion');
            $this->assertSame($run->snapshot_digest, $current->snapshot_digest);
            $this->assertSame(Reservations::POLICY, $current->reservation_policy);
            $this->assertSame(0, $s->table('ai_events', $this->w)->where('run_id', $run->id)->where('type', 'reservation.counted')->count());
        });
        Http::assertSentCount(1);
    }

    public function test_grok_reasoning_estimate_is_frozen_reserved_and_never_sent_as_a_provider_limit(): void
    {
        config(['ai.xai_reasoning_reserve_tokens' => 8192]);
        $this->configureProvider('xai', 'grok-4.7');
        $this->partialKnowledge();
        $this->fakeAdapter('xai', false);
        $run = $this->within(function () {
            $s = app(Scope::class);
            $r = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic bounded question', 'provider' => 'xai', 'model' => 'grok-4.7', 'reasoning' => 'low', 'web_search' => false], (string) Str::uuid());
            $this->assertSame(Reservations::REASONING_ESTIMATE, $r->reservation_policy);
            $this->assertSame(28292, (int) $s->table('ai_holds', $this->w)->where('run_id', $r->id)->value('units'));
            $f = Scope::decode(Crypt::decryptString($r->snapshot));
            $this->assertSame(8192, $f['limits']['reservation_plan']['internal_reasoning_reserve_per_native_turn']);
            $this->assertFalse($f['limits']['reservation_plan']['provider_enforced_reasoning_cap']);

            return $r;
        });
        config(['ai.xai_reasoning_reserve_tokens' => 32768]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        $this->within(function () use ($run) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $run->id);
            $this->assertSame('completed', $r->state);
            $this->assertSame($run->snapshot_digest, $r->snapshot_digest);
            $this->assertSame(28292, (int) $s->table('ai_attempts', $this->w)->where('run_id', $run->id)->value('reserved_units'));
            $this->assertSame(0, (int) $s->get('ai_projects', $this->w, $this->project)->budget_reserved);
            $this->assertSame(1, $s->table('ai_usage', $this->w)->where('run_id', $run->id)->count());
        });
        Http::assertSent(fn ($r) => $r['max_output_tokens'] === 100 && $r['reasoning']['effort'] === 'low' && ! array_key_exists('reasoning_reserve_tokens', $r->data()) && ! array_key_exists('max_reasoning_tokens', $r->data()));
        Http::assertSentCount(1);
    }

    public function test_isolated_long_grok_run_keeps_lease_partial_stop_hold_and_terminal_replay(): void
    {
        config(['ai.installation_id' => 'aiblue-core-evaluation-synthetic', 'ai.xai_evaluation_transport_seconds' => 900, 'ai.xai_reasoning_reserve_tokens' => 8192]);
        putenv('AIBLUE_ISOLATED_GROK_WINDOW=prepared-no-automatic-retry');
        $this->configureProvider('xai', 'grok-4.7');
        $this->partialKnowledge();
        $run = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic long transport', 'provider' => 'xai', 'model' => 'grok-4.7', 'reasoning' => 'low', 'web_search' => false], (string) Str::uuid()));
        (new ExecuteAIRun($this->owner->id, $this->tenant, $this->w, $run->id))->handle(app(Runtime::class));
        $this->within(function () use ($run) {
            $this->assertSame('queued', app(Scope::class)->get('ai_runs', $this->w, $run->id)->state);
            $this->assertSame(0, app(Scope::class)->table('ai_attempts', $this->w)->where('run_id', $run->id)->count());
        });
        Http::assertNothingSent();
        $reads = 0;
        $partial = str_repeat('Synthetic partial retained. ', 20);
        $stream = FnStream::decorate(Utils::streamFor(''), ['eof' => fn () => false, 'read' => function ($length) use (&$reads, $run, $partial) {
            if (++$reads === 1) {
                // Simulates wall time beyond the old lease without waiting or calling a provider.
                CarbonImmutable::setTestNow(now()->addSeconds(400));

                return 'data: '.Scope::json(['type' => 'response.created', 'response' => ['id' => 'synthetic-long']])."\n\n".'data: '.Scope::json(['type' => 'response.output_text.delta', 'delta' => $partial])."\n\n";
            }
            $this->within(fn () => app(Cancellation::class)->active($this->w, $this->project, $run->id));

            return ": synthetic heartbeat\n\n";
        }]);
        Http::fake(['api.x.ai/*' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
        config(['ai.xai_evaluation_transport_seconds' => 180]);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $run->id);
        $this->within(function () use ($run, $partial) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $run->id);
            $this->assertSame('reconciling', $r->state);
            $this->assertTrue((bool) $r->cancel_requested);
            $this->assertSame('stopped', app(Cancellation::class)->result($this->w, $run->id)['display_state']);
            $this->assertSame($partial, $r->output);
            $this->assertSame($run->snapshot_digest, $r->snapshot_digest);
            $this->assertSame('uncertain', $s->table('ai_attempts', $this->w)->where('run_id', $run->id)->value('state'));
            $this->assertSame(28292, (int) $s->table('ai_holds', $this->w)->where('run_id', $run->id)->value('units'));
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $run->id)->count());
        });
        Http::assertSentCount(1);
    }

    public function test_grok_internal_estimate_cannot_bypass_project_allowance_or_create_a_partial_hold(): void
    {
        config(['ai.xai_reasoning_reserve_tokens' => 8192]);
        $this->configureProvider('xai', 'grok-4.7');
        $this->within(fn () => app(Scope::class)->table('ai_projects', $this->w)->where('id', $this->project)->update(['budget_limit' => 20100]));
        try {
            $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic blocked question', 'provider' => 'xai', 'model' => 'grok-4.7', 'reasoning' => 'low', 'web_search' => false], (string) Str::uuid()));
            $this->fail('Expected budget refusal');
        } catch (HttpException $e) {
            $this->assertSame('project_request_exceeds_allowance', $e->getMessage());
        }
        $this->within(function () {
            $s = app(Scope::class);
            $this->assertSame(0, $s->table('ai_runs', $this->w)->where('project_id', $this->project)->count());
            $this->assertSame(0, (int) $s->get('ai_projects', $this->w, $this->project)->budget_reserved);
        });
        Http::assertNothingSent();
    }

    /** @param array<string,mixed> $data */
    private function recordEvidence(string $name, array $data): void
    {
        $dir = getenv('AIBLUE_TEST_CORE_EVIDENCE_DIR');
        if (! is_string($dir) || $dir === '') {
            return;
        }
        $this->assertTrue(str_starts_with($dir, sys_get_temp_dir().'/'));
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($dir.'/'.$name.'.json', Scope::json(['synthetic_only' => true, 'live_api_performed' => false, 'production_rights_created' => false, ...$data]));
    }

    private function submit(string $provider, string $model): string
    {
        return $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Analyze the amber document.', 'provider' => $provider, 'model' => $model, 'web_search' => false], (string) Str::uuid())->id);
    }

    private function largePdf(int $pages, bool $dense): string
    {
        // Original synthetic fixture; neither the owner's book nor a provider response.
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
        $kids = [];
        for ($p = 1; $p <= $pages; $p++) {
            $id = count($objects) + 1;
            $font = 3 + $pages * 2;
            $kids[] = "$id 0 R";
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 '.$font.' 0 R >> >> /Contents '.($id + 1).' 0 R >>';
            $text = "SIMULATED PAGE $p FACT ".($p * 17).($p === 2 ? ' '.self::EVIDENCE : '');
            $stream = "BT /F1 9 Tf 40 740 Td 12 TL ($text) Tj";
            if ($dense) {
                for ($line = 0; $line < 12; $line++) {
                    $stream .= ' T* ('.str_repeat('Synthetic line data ', 4).') Tj';
                }
            }
            $stream .= ' ET';
            $objects[] = '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream";
        }
        $objects[1] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pages.' >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    }

    private function prepareLargePdf(int $pages, bool $dense): string
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->createWithContent('SIMULATED-large.pdf', $this->largePdf($pages, $dense));
        $source = $this->postJson('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project.'/conversations/'.$this->conversation.'/attachments', ['file' => $file])->assertAccepted()->json('id');
        (new ParseAISource($this->owner->id, $this->tenant, $this->w, $source))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($source, $pages) {
            $s = app(Scope::class)->get('ai_sources', $this->w, $source);
            $this->assertSame('ready', $s->status);
            $this->assertSame($pages, Scope::decode($s->coverage)['pages']);
        });

        return $source;
    }

    public static function largeDocuments(): array
    {
        return [['openai', 'gpt-6.1-sol', 337, false, true], ['openai', 'gpt-6.1-sol', 389, false, true], ['openai', 'gpt-6.1-sol', 500, true, true], ['anthropic', 'claude-haiku-5-5', 389, false, false], ['gemini', 'gemini-3.8-flash', 389, true, false], ['xai', 'grok-4.7', 500, true, false]];
    }

    #[DataProvider('largeDocuments')]
    public function test_large_pdf_actual_upload_parser_snapshot_adapter_and_replay_are_bounded(string $provider, string $model, int $pages, bool $core, bool $dense): void
    {
        $this->configureProvider($provider, $model);
        $this->within(function () use ($provider, $model) {
            app(Credentials::class)->write($this->w, 'synthetic-large-document-key', [['id' => $model, 'context_tokens' => 200000, 'max_output_tokens' => 100, 'tools' => false, 'web_search' => false]], true, $model, $provider);
            app(Scope::class)->table('ai_credentials', $this->w)->where('provider', $provider)->update(['verified_at' => now()]);
        });
        if ($core) {
            $this->applyEvaluation();
        }
        $source = $this->prepareLargePdf($pages, $dense);
        $this->fakeAdapter($provider, $core);
        $key = (string) Str::uuid();
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $payload = ['conversation_id' => $this->conversation, 'input' => 'Analyze the complete synthetic document.', 'provider' => $provider, 'model' => $model, 'web_search' => false];
        $id = $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->json('id');
        $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->assertJsonPath('id', $id);
        $this->getJson($url.'/runs/recover?key='.$key)->assertOk()->assertJsonPath('request_status', 'accepted')->assertJsonPath('run.id', $id);
        $this->within(function () use ($id, $pages, $source) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $json = Crypt::decryptString($r->snapshot);
            $f = Scope::decode($json);
            $this->assertLessThan(3000000, strlen($json), 'Parser metadata must not multiply by chunks');
            $this->assertCount($pages, $f['document_analysis'][0]['extraction']['page_results']);
            $this->assertCount($pages, $f['document_analysis'][0]['supplied_pages']);
            $this->assertSame(0, $f['evidence_integrity']['governing_instruction_pages_processed']);
            foreach ($f['evidence'] as $e) {
                $this->assertArrayNotHasKey('page_results', $e['coverage']);
                $this->assertSame(hash('sha256', $s->get('ai_sources', $this->w, $source)->coverage), $e['coverage']['extraction_manifest_sha256']);
            }
            $context = Scope::json($f['request']['messages']);
            foreach ([1, (int) ceil($pages / 2), $pages] as $page) {
                $this->assertStringContainsString("SIMULATED PAGE $page FACT ".($page * 17), $context);
            }
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->getJson($url.'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('runs.0.state', 'completed')->assertJsonPath('runs.0.output', self::ANSWER);
        $this->get($url.'/runs/'.$id.'/events')->assertOk();
        Http::assertSentCount($provider === 'openai' ? 2 : 1);
    }

    public static function wordDocuments(): array
    {
        $cases = [];
        foreach (self::adapters() as $label => [$provider, $model]) {
            foreach (['doc', 'docx'] as $extension) {
                foreach ([false, true] as $core) {
                    $cases[$label.' / '.$extension.' / '.($core ? 'Core' : 'Community')] = [$provider, $model, $extension, $core];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('wordDocuments')]
    public function test_word_actual_upload_parser_gateway_guard_and_each_adapter(string $provider, string $model, string $extension, bool $core): void
    {
        $this->configureProvider($provider, $model);
        if ($core) {
            $this->applyEvaluation();
        }
        Storage::fake('local');
        $bytes = file_get_contents(base_path('tests/Fixtures/word/synthetic-word.'.$extension));
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $source = $this->postJson($url.'/projects/'.$this->project.'/conversations/'.$this->conversation.'/attachments', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-word.'.$extension, $bytes)])->assertAccepted()->json('id');
        (new ParseAISource($this->owner->id, $this->tenant, $this->w, $source))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($source, $bytes, $extension) {
            $s = app(Scope::class);
            $r = $s->get('ai_sources', $this->w, $source);
            $c = Scope::decode($r->coverage);
            $this->assertSame('ready', $r->status, $r->coverage);
            $this->assertSame(hash('sha256', $bytes), $r->checksum);
            $this->assertSame('word_text_segment', $c['page_unit']);
            $this->assertFalse($c['verified_page_mapping']);
            if ($extension === 'doc') {
                $this->assertSame($r->checksum, $c['conversion']['source_sha256']);
            }
            $this->assertSame($bytes, app(Knowledge::class)->download($this->w, $this->project, $source, $this->conversation)['bytes']);
            $this->assertSame(0, $s->table('ai_memories', $this->w)->count());
        });
        $this->fakeAdapter($provider, $core, 'END731');
        $key = (string) Str::uuid();
        $payload = ['conversation_id' => $this->conversation, 'input' => 'Analyze BEGIN127, Middle239 and END731 from this synthetic Word document. Distinguish extraction and inference.', 'provider' => $provider, 'model' => $model, 'web_search' => false];
        $id = $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->json('id');
        $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->assertJsonPath('id', $id);
        $this->within(function () use ($id) {
            $f = Scope::decode(Crypt::decryptString(app(Scope::class)->get('ai_runs', $this->w, $id)->snapshot));
            $this->assertSame('word_text_segment', $f['document_analysis'][0]['extraction']['page_unit']);
            $text = Scope::json($f['request']['messages']);
            foreach (['BEGIN127', 'Middle239', 'END731'] as $fact) {
                $this->assertStringContainsString($fact, $text);
            }
            $this->assertStringContainsString('[text segment ', $text);
            foreach ($f['evidence'] as $e) {
                $this->assertArrayNotHasKey('word_structure', $e['coverage']);
                $this->assertArrayNotHasKey('conversion', $e['coverage']);
            }
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->getJson($url.'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('runs.0.state', 'completed');
        Http::assertSentCount($provider === 'openai' ? 2 : 1);
    }

    public function test_word_complete_large_input_is_prepared_then_rejected_without_truncation_or_dispatch(): void
    {
        $this->configureProvider('anthropic', 'claude-haiku-5-5');
        Storage::fake('local');
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $source = $this->postJson($url.'/projects/'.$this->project.'/conversations/'.$this->conversation.'/attachments', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-large.docx', file_get_contents(base_path('tests/Fixtures/word/synthetic-large.docx')))])->assertAccepted()->json('id');
        (new ParseAISource($this->owner->id, $this->tenant, $this->w, $source))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($source) {
            $s = app(Scope::class);
            $r = $s->get('ai_sources', $this->w, $source);
            $this->assertSame('ready', $r->status, $r->coverage);
            $a = app(Knowledge::class)->analysis($this->w, $this->project, $this->conversation);
            $text = implode('', array_column($a['evidence'], 'text'));
            $this->assertGreaterThan(70000, mb_strlen($text));
            foreach (['BEGIN127', 'Middle239', 'END731'] as $fact) {
                $this->assertStringContainsString($fact, $text);
            }
        });
        $key = (string) Str::uuid();
        $this->postJson($url.'/projects/'.$this->project.'/runs', ['conversation_id' => $this->conversation, 'input' => 'Analyze this whole synthetic Word document.', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'web_search' => false], ['Idempotency-Key' => $key])->assertUnprocessable()->assertJsonPath('message', 'document_exceeds_model_limit_split_or_increase_admin_limit');
        $this->getJson($url.'/runs/recover?key='.$key)->assertOk()->assertJsonPath('request_status', 'rejected_before_generation');
        $this->within(function () {
            foreach (['ai_runs', 'ai_attempts', 'ai_holds', 'ai_dispatch_claims'] as $table) {
                $this->assertSame(0, app(Scope::class)->table($table, $this->w)->count());
            }
        });
        Http::assertNothingSent();
    }

    public function test_large_document_resource_rejection_and_request_recovery_never_dispatch(): void
    {
        $this->configureProvider('openai', 'gpt-6.1-sol');
        $this->partialKnowledge();
        $this->within(function () {
            $s = app(Scope::class);
            $source = $s->table('ai_sources', $this->w)->first();
            $s->table('ai_sources', $this->w)->where('id', $source->id)->update(['kind' => 'attachment', 'conversation_id' => $this->conversation, 'status' => 'ready']);
        });
        config(['source_capacity.analysis_text_bytes' => 10]);
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $key = (string) Str::uuid();
        $this->postJson($url.'/projects/'.$this->project.'/runs', ['conversation_id' => $this->conversation, 'input' => 'Analyze.', 'provider' => 'openai', 'model' => 'gpt-6.1-sol', 'web_search' => false], ['Idempotency-Key' => $key])->assertUnprocessable()->assertJsonPath('message', 'document_assembly_limit_split_or_use_retrieval');
        $this->getJson($url.'/runs/recover?key='.$key)->assertOk()->assertJsonPath('request_status', 'rejected_before_generation')->assertJsonPath('rejection.generation_started', false)->assertJsonPath('run', null);
        $this->getJson($url.'/runs/recover?key='.(string) Str::uuid())->assertOk()->assertJsonPath('request_status', 'not_found');
        $this->within(function () {
            $s = app(Scope::class);
            foreach (['ai_runs', 'ai_attempts', 'ai_holds', 'ai_dispatch_claims'] as $table) {
                $this->assertSame(0, $s->table($table, $this->w)->count());
            }
        });
        $this->actingAs(User::factory()->create());
        $this->getJson($url.'/runs/recover?key='.$key)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_large_document_native_count_rejects_context_without_generation_or_unknown_usage(): void
    {
        $this->configureProvider('openai', 'gpt-6.1-sol');
        $this->prepareLargePdf(389, false);
        Http::fake(['*' => function ($r) {
            $this->assertStringEndsWith('/responses/input_tokens', $r->url());

            return Http::response(['object' => 'response.input_tokens', 'input_tokens' => 30000]);
        }]);
        $id = $this->submit('openai', 'gpt-6.1-sol');
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('failed', $r->state);
            $this->assertSame('document_input_count_exceeds_model_context', $r->error_code);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            $this->assertSame(0, $s->table('ai_holds', $this->w)->where('run_id', $id)->where('state', 'held')->count());
            $this->assertSame(1, $s->table('ai_events', $this->w)->where('run_id', $id)->where('type', 'context.rejected')->count());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        Http::assertSentCount(1);
    }

    public function test_large_document_queued_stop_and_refresh_preserve_attachment_without_provider_calls(): void
    {
        $this->configureProvider('openai', 'gpt-6.1-sol');
        $source = $this->prepareLargePdf(389, false);
        $id = $this->submit('openai', 'gpt-6.1-sol');
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $this->postJson($url.'/runs/'.$id.'/cancel', [])->assertOk();
        $this->postJson($url.'/runs/'.$id.'/cancel', [])->assertOk();
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->getJson($url.'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('attachments.0.id', $source)->assertJsonPath('attachments.0.status', 'ready')->assertJsonPath('runs.0.state', 'cancelled');
        $this->get($url.'/runs/'.$id.'/events')->assertOk();
        Http::assertNothingSent();
    }

    #[DataProvider('adapters')]
    public function test_full_evaluation_chain_and_individual_checks_reach_each_real_adapter(string $provider, string $model): void
    {
        $this->configureProvider($provider, $model);
        $this->inheritWorkspaceContext();
        $this->applyEvaluation();
        $this->partialKnowledge();
        $this->fakeAdapter($provider, true);
        $id = $this->submit($provider, $model);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id, $provider, $model) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('completed', $r->state, 'Expected a synthetic terminal receipt');
            $f = Scope::decode(Crypt::decryptString($r->snapshot));
            $this->assertSame(1, $f['workspace_context']['schema_version']);
            $this->assertSame(3, $f['runtime_manifest']['version']);
            $this->assertSame('evaluation', $f['entitlement_chain']['kind']);
            $this->assertSame('evaluation_test_only', $f['entitlement_chain']['status_at_admission']);
            $binding = app(CoreRuntime::class)->metadata($this->w, $this->project);
            $this->assertSame($binding['entitlement_id'], $f['entitlement_chain']['entitlement_id']);
            $this->assertSame($binding['workspace_policy_id'], $f['entitlement_chain']['workspace_policy_id']);
            $this->assertSame($binding['binding_id'], $f['core']['binding_id']);
            $this->assertSame('synthetic-adapter-installation', $f['entitlement_chain']['installation_id']);
            $this->assertSame($this->project, $r->project_id);
            $this->assertFalse($f['evidence_integrity']['governing_instructions_are_document_evidence']);
            $this->assertSame(0, $f['evidence_integrity']['governing_instruction_pages_processed']);
            $this->assertSame($provider, $f['provider']);
            $this->assertSame($model, $f['model']['id']);
            $this->assertSame(hash('sha256', self::ROOT), $f['core']['sha256']);
            $this->assertTrue($f['runtime_manifest']['core_included']);
            $this->assertSame([2], $f['evidence_integrity']['sources'][0]['supplied_pages']);
            $this->assertFalse($f['governance_contract']['complete_extracted_text_supplied']);
            $diagnostic = app(CoreExecutionDiagnostic::class)->show($this->w, $id);
            $this->assertSame($f['effective_instruction_sha256'], $diagnostic['wire_attestations'][0]['effective_sha256']);
            $this->assertTrue($diagnostic['wire_attestations'][0]['core_included']);
            $this->assertSame('warned', $diagnostic['delivery']);
            foreach (['unsupported_full_document_review_claim', 'evidence_inference_separation_not_explicit', 'decision_eligibility_not_established'] as $code) {
                $this->assertContains($code, $diagnostic['governance']['codes']);
            }
            $this->assertSame('not_executed', $diagnostic['governance']['checks']['critical_contradictions']);
            $this->assertFalse($diagnostic['governance']['comprehension_verified']);
            $this->assertFalse($diagnostic['enforcement']['core_governed_global_label_eligible']);
            $this->assertFalse(str_contains(Scope::json($diagnostic), self::ROOT));
            $this->assertFalse(str_contains(Scope::json($diagnostic), self::EVIDENCE));
            $this->assertSame(0, DB::table('ai_core_entitlements')->where('kind', 'licensed')->count());
            $this->recordEvidence($provider.'-evaluation', ['provider' => $provider, 'model' => $model, 'entitlement_status' => $f['entitlement_chain']['status_at_admission'], 'evaluation_chain' => $f['entitlement_chain'], 'project_application_id' => $f['core']['binding_id'], 'governing_instructions_are_document_evidence' => false, 'package' => array_intersect_key($f['core'], array_flip(['package_id', 'version', 'sha256', 'bytes'])), 'snapshot_sha256' => $r->snapshot_digest, 'context' => $diagnostic['compilation'], 'adapter' => $diagnostic['wire_attestations'][0], 'coverage' => $diagnostic['retrieval_coverage'], 'checks' => $diagnostic['governance']['checks'], 'warning_codes' => $diagnostic['governance']['codes'], 'delivery' => $diagnostic['delivery'], 'global_governance_verified' => false, 'permitted_label' => 'evaluation Core-assembled with limited deterministic checks']);
            $before = $r->snapshot_digest;
            app(Profiles::class)->publish($this->w, $this->project, app(Profiles::class)->guided($this->w, $this->project, ['goal' => 'Subsequent synthetic instructions', 'tone' => 'clear', 'language' => 'user', 'knowledge' => true, 'web_search' => false]), ['provider' => $provider, 'model' => $model]);
            $this->assertSame($before, $s->get('ai_runs', $this->w, $id)->snapshot_digest);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        Http::assertSentCount($provider === 'openai' ? 2 : 1);
    }

    #[DataProvider('adapters')]
    public function test_community_uses_each_real_adapter_without_core_or_rights(string $provider, string $model): void
    {
        $this->configureProvider($provider, $model);
        $this->inheritWorkspaceContext();
        $this->partialKnowledge();
        $this->fakeAdapter($provider, false);
        $id = $this->submit($provider, $model);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id, $provider, $model) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('completed', $r->state);
            $f = Scope::decode(Crypt::decryptString($r->snapshot));
            $this->assertSame(1, $f['workspace_context']['schema_version']);
            $this->assertSame(3, $f['runtime_manifest']['version']);
            $this->assertNull($f['core']);
            $this->assertNull($f['entitlement_chain']);
            $this->assertFalse($f['runtime_manifest']['core_included']);
            $d = app(CoreExecutionDiagnostic::class)->show($this->w, $id);
            $this->assertSame('community', $d['mode']);
            $this->assertFalse($d['wire_attestations'][0]['core_included']);
            $this->assertSame('warned', $d['delivery']);
            $this->assertSame(0, DB::table('ai_core_entitlements')->count());
            $this->recordEvidence($provider.'-community', ['provider' => $provider, 'model' => $model, 'entitlement_status' => 'not_required', 'core_included' => false, 'adapter' => $d['wire_attestations'][0], 'checks' => $d['governance']['checks'], 'delivery' => $d['delivery'], 'global_governance_verified' => false, 'permitted_label' => 'Community']);
        });
        Http::assertSentCount($provider === 'openai' ? 2 : 1);
    }

    #[DataProvider('blockedAdapters')]
    public function test_invalid_evaluation_rights_block_before_any_adapter_or_counting_dispatch(string $provider, string $model, string $condition): void
    {
        $this->configureProvider($provider, $model);
        if ($condition === 'missing') {
            $this->within(function () {
                $s = app(Scope::class);
                $b = $s->insert('ai_core_bindings', $this->w, ['project_id' => $this->project, 'package_id' => 'adapter-root', 'version' => 'synthetic-1', 'digest' => hash('sha256', self::ROOT), 'bytes' => strlen(self::ROOT), 'activation' => 'evaluation', 'expires_at' => now()->addDays(30), 'activated_by' => $this->owner->id]);
                $s->table('ai_projects', $this->w)->where('id', $this->project)->update(['core_binding_id' => $b]);
            });
        } else {
            $right = $this->applyEvaluation();
            match ($condition) {
                'expired' => CarbonImmutable::setTestNow(now()->addDays(31)),
                'revoked' => $this->within(fn () => app(CoreEntitlements::class)->revoke($this->w, $right)),
                'installation_scope' => config(['ai.installation_id' => 'another-synthetic-installation']),
                default => $this->within(fn () => app(CoreEntitlements::class)->configureWorkspace($this->w, $right, false)),
            };
        }
        $expected = match ($condition) {
            'missing' => 'legacy_core_binding_pending_license', 'workspace_disabled' => 'core_workspace_not_enabled', default => 'core_license_expired_or_revoked'
        };
        try {
            $this->submit($provider, $model);
            $this->fail('Invalid Core rights must not dispatch or downgrade');
        } catch (HttpException $e) {
            $this->assertSame($expected, $e->getMessage());
        }
        $this->within(function () {
            $s = app(Scope::class);
            $this->assertNotNull($s->get('ai_projects', $this->w, $this->project)->core_binding_id);
            $this->assertTrue(app(CoreRuntime::class)->applicationStatus($this->w, $this->project)['new_core_executions_blocked']);
            $this->assertSame(0, $s->table('ai_runs', $this->w)->count());
            $this->assertSame(0, $s->table('ai_holds', $this->w)->count());
            $this->assertSame(0, DB::table('ai_core_entitlements')->where('kind', 'licensed')->count());
        });
        Http::assertNothingSent();
        $this->recordEvidence($provider.'-denied-'.$condition, ['provider' => $provider, 'model' => $model, 'condition' => $condition, 'error_code' => $expected, 'denied_before_http' => true, 'new_holds' => 0, 'binding_retained' => true, 'permitted_label' => 'Core unavailable']);
    }

    #[DataProvider('adapters')]
    public function test_guarded_gateway_records_separate_atomic_count_and_generation_claims(string $provider, string $model): void
    {
        config(['ai.serialized_request_guard' => true, 'ai.native_input_counting.'.$provider => true]);
        $this->configureProvider($provider, $model);
        $this->inheritWorkspaceContext();
        $this->applyEvaluation();
        $calls = 0;
        $terminal = function ($http, $options) use (&$calls, $provider) {
            $calls++;
            $body = json_decode((string) $http->getBody(), true, 64, JSON_THROW_ON_ERROR);
            $body = $body['generateContentRequest'] ?? $body;
            $system = match ($provider) {
                'anthropic' => $body['system'], 'gemini' => $body['systemInstruction']['parts'][0]['text'], 'xai' => $body['input'][0]['content'], default => $body['instructions']
            };
            $this->assertSame(1, substr_count($system, 'WORKSPACE-ADAPTER-INSTRUCTION'));
            $this->assertStringNotContainsString('WORKSPACE-ADAPTER-UNVERIFIED-FACT', $system);
            $this->assertSame(1, substr_count(Scope::json($body), 'WORKSPACE-ADAPTER-UNVERIFIED-FACT'));
            $count = str_contains((string) $http->getUri(), 'input_tokens') || str_contains((string) $http->getUri(), 'count_tokens') || str_contains((string) $http->getUri(), 'countTokens');
            if ($count) {
                $data = $provider === 'gemini' ? ['totalTokens' => 250] : ['input_tokens' => 250, 'object' => 'response.input_tokens'];

                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], Scope::json($data)));
            }
            $events = match ($provider) {
                'anthropic' => [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']],
                'gemini' => [['responseId' => 'synthetic', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Synthetic answer']]]]], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]],
                default => [['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]],
            };

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(fn ($e) => 'data: '.Scope::json($e)."\n\n", $events))));
        };
        $this->installTerminal($terminal);
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic bounded check.', 'provider' => $provider, 'model' => $model], (string) Str::uuid())->id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $expected = $provider === 'xai' ? 1 : 2;
        $this->assertSame($expected, $calls);
        $this->within(function () use ($id, $expected) {
            $s = app(Scope::class);
            $this->assertSame('completed', $s->get('ai_runs', $this->w, $id)->state);
            $rows = $s->table('ai_dispatch_claims', $this->w)->where('run_id', $id)->get();
            $this->assertCount($expected, $rows);
            $projection = app(CoreExecutionDiagnostic::class)->show($this->w, $id);
            $this->assertCount($expected, $projection['http_boundary_attestations']);
            $this->assertCount($expected - 1, $projection['input_count_receipts']);
            $this->assertStringNotContainsString(self::ROOT, Scope::json($projection));
            try {
                DB::transaction(fn () => $s->table('ai_dispatch_claims', $this->w)->where('id', $rows[0]->id)->update(['state' => 'prepared', 'evidence' => null]));
                $this->fail('A claimed dispatch cannot be reset');
            } catch (QueryException) {
            }
            $this->assertSame('claimed', $s->get('ai_dispatch_claims', $this->w, $rows[0]->id)->state);
            $this->assertSame(1, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            foreach ($rows as $row) {
                $this->assertSame('claimed', $row->state);
                $meta = Scope::decode($row->evidence);
                $this->assertSame($id, $meta['run_id']);
                $this->assertSame(1, $meta['core_occurrences']);
                $this->assertStringNotContainsString(self::ROOT, $row->evidence);
                $this->assertStringNotContainsString('synthetic-no-provider-credential', $row->evidence);
            }
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame($expected, $calls, 'Refresh/replay must not issue HTTP');
        $this->get('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/runs/'.$id.'/events')->assertOk()->assertDontSee('runtime.http.attested')->assertDontSee('runtime.count.receipt')->assertDontSee('serialized_body_sha256');
    }

    #[DataProvider('adapters')]
    public function test_explicit_version_transition_preserves_history_and_new_adapter_inclusion(string $provider, string $model): void
    {
        config(['ai.serialized_request_guard' => true]);
        $this->configureProvider($provider, $model);
        $this->applyEvaluation();
        $this->partialKnowledge();
        $calls = 0;
        $this->installTerminal(function ($http) use ($provider, &$calls) {
            $calls++;
            $count = str_contains((string) $http->getUri(), 'input_tokens') || str_contains((string) $http->getUri(), 'count_tokens') || str_contains((string) $http->getUri(), 'countTokens');
            if ($count) {
                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], Scope::json($provider === 'gemini' ? ['totalTokens' => 250] : ['input_tokens' => 250, 'object' => 'response.input_tokens'])));
            }
            $frames = match ($provider) {
                'anthropic' => [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => self::ANSWER]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']],
                'gemini' => [['responseId' => 'synthetic', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => self::ANSWER]]]]], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]],
                default => [['type' => 'response.output_text.delta', 'delta' => self::ANSWER], ['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]],
            };

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(fn ($f) => 'data: '.Scope::json($f)."\n\n", $frames))));
        });
        $old = $this->submit($provider, $model);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $old);
        $before = $this->within(fn () => (array) app(Scope::class)->get('ai_runs', $this->w, $old));
        $text = self::ROOT."\nSYNTHETIC-NEW-VERSION-ONLY";
        mkdir($this->root.'/adapter-root-next', 0700);
        file_put_contents($this->root.'/adapter-root-next/runtime-candidate.md', $text);
        file_put_contents($this->root.'/adapter-root-next/manifest.json', Scope::json(['schema_version' => 1, 'id' => 'adapter-root-next', 'version' => 'synthetic-2', 'sha256' => hash('sha256', $text), 'bytes' => strlen($text), 'activation' => 'evaluation', 'release_status' => 'evaluation_candidate']));
        $this->within(function () {
            app(CoreRuntime::class)->activateEvaluation($this->w, $this->project, 'adapter-root-next', true);
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Explicit new-version conversation']);
        });
        $next = $this->submit($provider, $model);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next);
        $this->within(function () use ($old, $before, $next, $text) {
            $s = app(Scope::class);
            $this->assertSame($before, (array) $s->get('ai_runs', $this->w, $old));
            $current = $s->get('ai_runs', $this->w, $next);
            $this->assertSame('completed', $current->state, $current->error_code ?? 'Expected synthetic completion');
            $frozen = Scope::decode(Crypt::decryptString($current->snapshot));
            $this->assertSame('adapter-root-next', $frozen['core']['package_id']);
            $this->assertSame('synthetic-2', $frozen['core']['version']);
            $this->assertSame(hash('sha256', $text), $frozen['core']['sha256']);
            $this->assertSame(strlen($text), $frozen['core']['bytes']);
            $this->assertTrue($frozen['runtime_manifest']['core_included']);
            $this->assertSame(2, $s->table('ai_core_bindings', $this->w)->where('project_id', $this->project)->count());
            $diagnostic = app(CoreExecutionDiagnostic::class)->show($this->w, $next);
            $this->assertFalse($diagnostic['enforcement']['core_governed_global_label_eligible']);
            $this->assertStringNotContainsString($text, Scope::json($diagnostic));
            $this->assertFileExists($this->root.'/adapter-root/runtime-candidate.md');
        });
        $completedCalls = $calls;
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $old);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $next);
        $this->assertSame($completedCalls, $calls);
    }

    #[DataProvider('adapters')]
    public function test_queued_old_version_is_never_recompiled_or_dispatched_after_explicit_transition(string $provider, string $model): void
    {
        $this->configureProvider($provider, $model);
        $this->applyEvaluation();
        $id = $this->submit($provider, $model);
        $before = $this->within(fn () => app(Scope::class)->get('ai_runs', $this->w, $id)->snapshot_digest);
        $text = self::ROOT."\nSYNTHETIC QUEUED TRANSITION";
        mkdir($this->root.'/queued-next', 0700);
        file_put_contents($this->root.'/queued-next/runtime-candidate.md', $text);
        file_put_contents($this->root.'/queued-next/manifest.json', Scope::json(['schema_version' => 1, 'id' => 'queued-next', 'version' => 'synthetic-2', 'sha256' => hash('sha256', $text), 'bytes' => strlen($text), 'activation' => 'evaluation', 'release_status' => 'evaluation_candidate']));
        $this->within(fn () => app(CoreRuntime::class)->activateEvaluation($this->w, $this->project, 'queued-next', true));
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id, $before) {
            $s = app(Scope::class);
            $run = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('failed', $run->state);
            $this->assertSame('core_binding_changed', $run->error_code);
            $this->assertSame($before, $run->snapshot_digest);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        Http::assertNothingSent();
    }

    private function installTerminal(Closure $terminal, ?Closure $before = null): void
    {
        Http::swap(new Factory);
        app()->instance(GuardedRequest::class, new class($terminal, $before) extends GuardedRequest
        {
            public function __construct(private Closure $handler, private ?Closure $before) {}

            public function terminal(): callable
            {
                ($this->before)?->__invoke();

                return $this->handler;
            }
        });
    }

    public static function refusalScenarios(): array
    {
        return [['tamper'], ['stop'], ['lease'], ['uncertain'], ['workspace_deactivated']];
    }

    #[DataProvider('refusalScenarios')]
    public function test_guard_boundary_refusal_stop_lease_and_uncertain_accounting(string $scenario): void
    {
        config(['ai.serialized_request_guard' => true]);
        $this->configureProvider('xai', 'grok-4.7');
        $this->applyEvaluation();
        if ($scenario === 'workspace_deactivated') {
            $this->inheritWorkspaceContext();
        }
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic check.', 'provider' => 'xai', 'model' => 'grok-4.7'], (string) Str::uuid())->id);
        $calls = 0;
        $this->installTerminal(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('synthetic outcome unknown');
        }, function () use ($scenario, $id) {
            if ($scenario === 'stop') {
                $this->within(fn () => app(Cancellation::class)->active($this->w, $this->project, $id));
            }
            if ($scenario === 'workspace_deactivated') {
                $this->within(function () {
                    $c = app(WorkspaceContext::class);
                    $v = $c->view($this->w, true);
                    $c->mutate($this->w, 'deactivate', ['expected_revision' => $v['revision'], 'expected_draft' => $v['draft']['lock_version']], (string) Str::uuid());
                });
            }
            if ($scenario === 'lease') {
                $this->within(fn () => app(Scope::class)->table('ai_runs', $this->w)->where('id', $id)->update(['lease_until' => now()->subSecond()]));
            }
        });
        if ($scenario === 'tamper') {
            Http::globalRequestMiddleware(fn ($http) => $http->withBody(Utils::streamFor('{}')));
        }
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame($scenario === 'uncertain' ? 1 : 0, $calls);
        $this->within(function () use ($scenario, $id) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertSame($scenario === 'uncertain' ? 'reconciling' : ($scenario === 'stop' ? 'cancelled' : 'failed'), $r->state);
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            $held = (int) $s->table('ai_holds', $this->w)->where('run_id', $id)->where('state', 'held')->value('units');
            $this->assertSame($scenario === 'uncertain', $held > 0);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame($scenario === 'uncertain' ? 1 : 0, $calls);
    }

    public function test_native_benchmark_ceiling_blocks_generation_after_one_count(): void
    {
        config(['ai.isolated_benchmark_input_ceiling' => 80000]);
        $this->configureProvider('openai', 'gpt-6-luna');
        Http::fake(['*' => Http::response(['object' => 'response.input_tokens', 'input_tokens' => 80001])]);
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic ceiling.', 'provider' => 'openai', 'model' => 'gpt-6-luna'], (string) Str::uuid())->id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id) {
            $s = app(Scope::class);
            $this->assertSame('failed', $s->get('ai_runs', $this->w, $id)->state);
            $this->assertSame(0, $s->table('ai_attempts', $this->w)->where('run_id', $id)->count());
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
        });
        Http::assertSentCount(1);
    }

    public static function terminalStopPhases(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('terminalStopPhases')]
    public function test_guarded_stop_stream_and_completion_race_preserve_partial_output(bool $terminalReceipt): void
    {
        config(['ai.serialized_request_guard' => true]);
        $this->configureProvider('xai', 'grok-4.7');
        $this->applyEvaluation();
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic stop.', 'provider' => 'xai', 'model' => 'grok-4.7'], (string) Str::uuid())->id);
        $calls = 0;
        $read = 0;
        $text = str_repeat('part ', 60);
        $frame = fn ($e) => 'data: '.Scope::json($e)."\n\n";
        $initial = $frame(['type' => 'response.created', 'response' => ['id' => 'synthetic']]).$frame(['type' => 'response.output_text.delta', 'delta' => $text]);
        $terminal = $frame(['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 80]]]);
        $body = FnStream::decorate(Utils::streamFor(''), ['eof' => function () use (&$read) {
            return $read >= 2;
        }, 'read' => function () use (&$read, $id, $initial, $terminalReceipt, $terminal) {
            $read++;
            if ($read === 1) {
                return $initial;
            }
            $this->within(fn () => app(Cancellation::class)->active($this->w, $this->project, $id));

            return $terminalReceipt ? $terminal : '';
        }]);
        $this->installTerminal(function () use (&$calls, $body) {
            $calls++;

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], $body));
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id, $terminalReceipt, $text) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertTrue($r->cancel_requested);
            $this->assertSame($text, $r->output);
            $this->assertSame($terminalReceipt ? 'cancelled' : 'reconciling', $r->state);
            $this->assertSame($terminalReceipt ? 1 : 0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            $this->assertSame(! $terminalReceipt, $s->table('ai_holds', $this->w)->where('run_id', $id)->where('state', 'held')->exists());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame(1, $calls);
    }

    public function test_long_guarded_response_survives_the_old_storage_cutoff_and_replay(): void
    {
        config(['ai.serialized_request_guard' => true]);
        $this->configureProvider('openai', 'gpt-6-luna');
        $this->within(function () {
            app(Credentials::class)->write($this->w, 'synthetic-no-provider-credential', [['id' => 'gpt-6-luna', 'context_tokens' => 200000, 'max_output_tokens' => 50000, 'tools' => false, 'web_search' => false]], true, 'gpt-6-luna', 'openai');
            app(Scope::class)->table('ai_credentials', $this->w)->where('provider', 'openai')->update(['verified_at' => now()]);
        });
        $calls = 0;
        $text = str_repeat('synthetic ', 15000);
        $this->installTerminal(function ($http) use (&$calls, $text) {
            $calls++;
            if (str_ends_with((string) $http->getUri(), '/input_tokens')) {
                return Create::promiseFor(new Response(200, [], Scope::json(['object' => 'response.input_tokens', 'input_tokens' => 250])));
            }
            $events = [['type' => 'response.output_text.delta', 'delta' => $text], ['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 37500]]]];

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(fn ($e) => 'data: '.Scope::json($e)."\n\n", $events))));
        });
        $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic long output.', 'provider' => 'openai', 'model' => 'gpt-6-luna'], (string) Str::uuid())->id);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($id, $text) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('completed', $r->state);
            $this->assertSame($text, $r->output);
            $this->assertSame(1, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame(2, $calls);
    }

    public static function framedAdapters(): array
    {
        $cases = [];
        foreach (self::adapters() as $label => [$provider, $model]) {
            foreach ([false, true] as $core) {
                $cases[$label.($core ? ' Core' : ' Community')] = [$provider, $model, $core];
            }
        }

        return $cases;
    }

    public static function missingResponsesReceipts(): array
    {
        return [
            'Community confirmed text before clean EOF' => [false, 'text'],
            'Core confirmed assistant item before broken framing' => [true, 'item'],
            'Community verified text with no usage in completed frame' => [false, 'terminal_without_usage'],
            'Core verified text with no usage in completed frame' => [true, 'terminal_without_usage'],
            'Community with native web search and broken HTTP framing' => [false, 'web_item'],
            'Core with native web search and broken HTTP framing' => [true, 'web_item'],
            'Native web search lacking completion stays visibly interrupted' => [false, 'web_unfinished'],
            'Luna partial text may continue in the same Community conversation' => [false, null],
            'Luna partial text may continue in the same Core conversation' => [true, null],
        ];
    }

    #[DataProvider('missingResponsesReceipts')]
    public function test_missing_responses_receipt_never_blocks_the_next_message(bool $core, ?string $confirmation): void
    {
        config(['ai.serialized_request_guard' => true]);
        $model = 'gpt-6-luna';
        $webSearch = in_array($confirmation, ['web_item', 'web_unfinished'], true);
        $complete = $confirmation !== null && $confirmation !== 'web_unfinished';
        $this->configureProvider('openai', $model, 200000, $webSearch);
        if ($core) {
            $this->applyEvaluation();
        }
        $text = str_repeat('Synthetic output line for long-stream qualification. ', 310).' Synthetic last paragraph.';
        $fields = ['item_id' => 'msg-test', 'output_index' => 2, 'content_index' => 0];
        $item = ['id' => 'msg-test', 'type' => 'message', 'role' => 'assistant'];
        $frames = [
            ['type' => 'response.created', 'response' => ['id' => 'resp-test']],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['id' => 'rs-test', 'type' => 'reasoning']],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => ['id' => 'rs-test', 'type' => 'reasoning']],
            ...($webSearch ? [
                ['type' => 'response.output_item.added', 'output_index' => 1, 'item' => ['id' => 'ws-test', 'type' => 'web_search_call', 'status' => 'in_progress']],
                ['type' => 'response.web_search_call.searching', 'output_index' => 1, 'item_id' => 'ws-test'],
                ...($complete ? [
                    ['type' => 'response.web_search_call.completed', 'output_index' => 1, 'item_id' => 'ws-test'],
                    ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => ['id' => 'ws-test', 'type' => 'web_search_call', 'status' => 'completed']],
                ] : []),
            ] : []),
            ['type' => 'response.output_item.added', 'output_index' => 2, 'item' => $item],
            ['type' => 'response.output_text.delta', ...$fields, 'delta' => $text],
        ];
        if ($confirmation !== null) {
            $frames[] = ['type' => 'response.output_text.done', ...$fields, 'text' => $text];
        }
        if (in_array($confirmation, ['item', 'terminal_without_usage', 'web_item', 'web_unfinished'], true)) {
            $frames[] = ['type' => 'response.output_item.done', 'output_index' => 2, 'item' => [...$item, 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text]]]];
        }
        if (in_array($confirmation, ['item', 'web_item'], true)) {
            $frames[] = ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => ['id' => 'rs-test', 'type' => 'reasoning']];
        } elseif ($confirmation === 'terminal_without_usage') {
            $frames[] = ['type' => 'response.completed', 'response' => ['id' => 'resp-test', 'output' => [], 'usage' => null]];
        }
        $calls = [];
        $this->installTerminal(function ($http) use ($frames, $confirmation, &$calls) {
            if (str_ends_with($http->getUri()->getPath(), '/input_tokens')) {
                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], Scope::json(['object' => 'response.input_tokens', 'input_tokens' => 250])));
            }
            $calls[] = json_decode((string) $http->getBody(), true, 64, JSON_THROW_ON_ERROR);
            if (count($calls) === 2) {
                $frames = [
                    ['type' => 'response.created', 'response' => ['id' => 'resp-follow-up']],
                    ['type' => 'response.output_text.delta', 'delta' => 'Synthetic follow-up.'],
                    ['type' => 'response.completed', 'response' => ['id' => 'resp-follow-up', 'output' => [], 'usage' => ['input_tokens' => 12, 'output_tokens' => 5]]],
                ];
            }
            $sse = implode('', array_map(fn ($frame) => 'data: '.Scope::json($frame)."\n\n", $frames));
            $body = in_array($confirmation, ['item', 'web_item'], true) && count($calls) === 1
                ? new ChunkedBodyStream(Utils::streamFor(dechex(strlen($sse))."\r\n".$sse."\r\n"))
                : $sse;

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], $body));
        });
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w;
        $payload = ['conversation_id' => $this->conversation, 'input' => 'First synthetic question.', 'provider' => 'openai', 'model' => $model, 'web_search' => $webSearch];
        $key = (string) Str::uuid();
        $id = $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])->assertAccepted()->json('id');
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $publicState = ! $complete ? 'reconciling' : 'completed';
        $this->getJson($url.'/conversations/'.$this->conversation)->assertOk()
            ->assertJsonPath('runs.0.state', $publicState)->assertJsonPath('runs.0.output', $text)
            ->assertJsonPath('runs.0.error_code', ! $complete ? 'provider_stream_interrupted' : null);
        $this->getJson($url.'/runs/recover?key='.$key)->assertOk()->assertJsonPath('run.state', $publicState);
        $this->get($url.'/runs/'.$id.'/events')->assertOk()->assertSee("event: run.{$publicState}\n", false)->assertDontSee(RunDelivery::RECEIPT_PENDING);
        $attempt = $this->within(function () use ($id, $complete) {
            $s = app(Scope::class);
            $r = $s->get('ai_runs', $this->w, $id);
            $this->assertSame('reconciling', $r->state);
            $this->assertNull($r->lease_until);
            $this->assertSame(! $complete ? 'provider_stream_interrupted' : RunDelivery::RECEIPT_PENDING, $r->error_code);
            $this->assertSame(0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
            $this->assertGreaterThan(0, (int) $s->table('ai_holds', $this->w)->where('run_id', $id)->where('state', 'held')->sum('units'));

            return $s->table('ai_attempts', $this->w)->where('run_id', $id)->where('state', 'uncertain')->sole()->id;
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertCount(1, $calls);
        $this->assertSame($webSearch, array_any($calls[0]['tools'] ?? [], fn ($tool) => str_starts_with($tool['type'], 'web_search')));
        $next = $this->postJson($url.'/projects/'.$this->project.'/runs', [...$payload, 'input' => 'Follow up in this conversation.'], ['Idempotency-Key' => (string) Str::uuid()]);
        $nextId = $next->assertAccepted()->json('id');
        $this->assertNotSame($id, $nextId);
        $this->within(function () use ($id, $text, $complete) {
            $saved = app(Scope::class)->table('ai_messages', $this->w)->where('run_id', $id)->where('role', 'assistant');
            if (! $complete) {
                $this->assertFalse($saved->exists());

                return;
            }
            $message = $saved->sole();
            $this->assertSame($text, app(DocumentBridge::class)->completedResponse($this->w, $this->project, $this->conversation, $message->id)['content']);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $nextId);
        $this->assertCount(2, $calls);
        $wire = json_encode($calls[1]['input'], JSON_THROW_ON_ERROR);
        if (! $complete) {
            $this->assertStringNotContainsString($text, $wire);
        } else {
            $this->assertStringContainsString($text, $wire);
        }
        $this->postJson($url.'/projects/'.$this->project.'/runs', $payload, ['Idempotency-Key' => $key])
            ->assertAccepted()->assertJsonPath('id', $id);
        $this->assertCount(2, $calls);
        $this->getJson($url.'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('runs.0.output', $text)->assertJsonPath('runs.1.state', 'completed')
            ->assertJsonPath('runs.1.output', 'Synthetic follow-up.');
        $this->within(function () use ($id, $attempt, $complete) {
            app(Runtime::class)->reconcile($this->w, $id, $attempt, ['input_tokens' => 16, 'output_tokens' => 8], 'Synthetic operator receipt');
            $s = app(Scope::class);
            $this->assertSame(! $complete ? 'failed' : 'completed', $s->get('ai_runs', $this->w, $id)->state);
            $this->assertSame($complete ? 1 : 0, $s->table('ai_messages', $this->w)->where('run_id', $id)->where('role', 'assistant')->count());
            $this->assertSame(1, $s->table('ai_usage', $this->w)->where('run_id', $id)->where('basis', 'operator_reviewed')->count());
            $this->assertSame('settled', $s->table('ai_holds', $this->w)->where('run_id', $id)->value('state'));
        });
        $this->getJson($url.'/conversations/'.$this->conversation)->assertOk()
            ->assertJsonPath('runs.0.error_code', $complete ? null : RunDelivery::UNKNOWN_OUTCOME_RESOLVED)
            ->assertJsonPath('runs.0.output', $text);
    }

    #[DataProvider('framedAdapters')]
    public function test_actual_http_decoder_eof_preserves_document_partial_and_known_receipts_without_retry(string $provider, string $model, bool $core): void
    {
        config(['ai.serialized_request_guard' => true, 'ai.native_input_counting.'.$provider => true]);
        $this->configureProvider($provider, $model);
        if ($core) {
            $this->applyEvaluation();
        }
        $this->partialKnowledge();
        foreach ([false, true] as $terminal) {
            $this->conversation = $this->within(fn () => app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Synthetic EOF branch']));
            $calls = 0;
            $this->installTerminal(function ($http) use ($provider, $terminal, &$calls) {
                $calls++;
                if (str_contains((string) $http->getUri(), 'input_tokens') || str_contains((string) $http->getUri(), 'count_tokens') || str_contains((string) $http->getUri(), 'countTokens')) {
                    return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], Scope::json($provider === 'gemini' ? ['totalTokens' => 250] : ['object' => 'response.input_tokens', 'input_tokens' => 250])));
                }
                $text = 'Short synthetic document answer.';
                $events = match ($provider) {
                    'anthropic' => [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]], ...($terminal ? [['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']] : [])],
                    'gemini' => [['responseId' => 'synthetic', 'candidates' => [['content' => ['parts' => [['text' => $text]]]]]], ...($terminal ? [['candidates' => [['finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]] : [])],
                    default => [['type' => 'response.created', 'response' => ['id' => 'synthetic']], ['type' => 'response.output_text.delta', 'delta' => $text], ...($terminal ? [['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]] : [])],
                };
                $sse = implode('', array_map(fn ($e) => 'data: '.Scope::json($e)."\n\n", $events));
                // Real locked Guzzle decoder. Deliberately close before the HTTP zero chunk;
                // a complete provider terminal receipt, if supplied, is still valid evidence.
                $encoded = dechex(strlen($sse))."\r\n".$sse."\r\n";
                $body = new ChunkedBodyStream(Utils::streamFor($encoded));

                return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], $body));
            });
            $id = $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic EOF document check '.($terminal ? 'terminal' : 'partial'), 'provider' => $provider, 'model' => $model], (string) Str::uuid())->id);
            app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
            $expected = $provider === 'xai' ? 1 : 2;
            $this->assertSame($expected, $calls);
            $this->within(function () use ($id, $terminal, $core) {
                $s = app(Scope::class);
                $r = $s->get('ai_runs', $this->w, $id);
                $this->assertSame($terminal ? 'completed' : 'reconciling', $r->state);
                $this->assertSame('Short synthetic document answer.', $r->output);
                $this->assertSame($terminal ? 1 : 0, $s->table('ai_usage', $this->w)->where('run_id', $id)->count());
                $held = (int) $s->table('ai_holds', $this->w)->where('run_id', $id)->where('state', 'held')->sum('units');
                $this->assertSame(! $terminal, $held > 0);
                $f = Scope::decode(Crypt::decryptString($r->snapshot));
                $this->assertSame($core, isset($f['core']));
                $this->assertNotEmpty($f['evidence']);
                if (! $terminal) {
                    $this->assertSame('provider_connection_closed_before_receipt', $r->error_code);
                    $d = Scope::decode($s->table('ai_events', $this->w)->where('run_id', $id)->where('type', 'provider.diagnostic')->orderByDesc('sequence')->value('data'));
                    $this->assertSame('incomplete_chunked_body', $d['http_framing_failure']);
                    $projection = app(CoreExecutionDiagnostic::class)->show($this->w, $id);
                    $this->assertNotEmpty($projection['transport_diagnostics']);
                    $this->assertStringNotContainsString(self::ROOT, Scope::json($projection));
                    $this->assertStringNotContainsString('Short synthetic', Scope::json($d));
                }
            });
            app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
            $this->assertSame($expected, $calls, 'Replay never reopens transport after either outcome');
        }
    }
}
