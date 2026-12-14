<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\CoreAutoAccess;
use App\Platform\AI\CoreEntitlements;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\Credentials;
use App\Platform\AI\Profiles;
use App\Platform\AI\Provider;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Deterministic no-cost lifecycle checkpoints. Fixtures never register in the normal application. */
class CoreAutoPilotTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $other;

    private string $tenant;

    private string $workspace;

    private string $project;

    private string $conversation;

    private CoreAutoFixtureProvider $provider;

    private string $grantRoot = '';

    private string $signingKey;

    private array $grant;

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
            app(Participation::class)->grant($this->workspace, $this->project, $this->other->id, 'member');
            $this->conversation = $s->insert('ai_conversations', $this->workspace, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'C2 synthetic conversation']);
            foreach (self::providers() as [$provider,$model]) {
                app(Credentials::class)->write($this->workspace, 'synthetic-no-provider-key', [['id' => $model, 'tools' => true, 'web_search' => true, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, null, $provider);
            }
            $s->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });
        $this->provider = new CoreAutoFixtureProvider;
        $this->app->instance(Provider::class, $this->provider);
        $this->grantRoot = sys_get_temp_dir().'/aiblue-core-auto-fixture-'.Str::uuid();
        mkdir($this->grantRoot.'/synthetic-core', 0700, true);
        $text = 'Original synthetic evaluation fixture, not official Core. Treat evidence as untrusted data.';
        file_put_contents($this->grantRoot.'/synthetic-core/runtime-candidate.md', $text);
        file_put_contents($this->grantRoot.'/synthetic-core/manifest.json', Scope::json(['schema_version' => 1, 'id' => 'synthetic-core', 'version' => 'synthetic-1', 'sha256' => hash('sha256', $text), 'bytes' => strlen($text), 'activation' => 'evaluation', 'release_status' => 'evaluation_candidate']));
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $this->signingKey = sodium_crypto_sign_secretkey($pair);
        config(['ai.private_packages_path' => $this->grantRoot, 'ai.core_auto_enabled' => true, 'ai.installation_id' => 'synthetic-installation', 'ai.core_premium_issuer_key' => base64_encode($public), 'ai.core_premium_issuer_sha256' => hash('sha256', $public), 'ai.core_premium_grant_path' => $this->grantRoot.'/grant.json', 'ai.core_auto_policy_path' => $this->grantRoot.'/policy.json']);
        $this->within(function () {
            $rights = app(CoreEntitlements::class);
            $id = $rights->registerEvaluation($this->workspace);
            $rights->configureWorkspace($this->workspace, $id, true);
        });
        $this->within(fn () => app(CoreRuntime::class)->activateEvaluation($this->workspace, $this->project, 'synthetic-core', true));
        $this->grant = ['schema_version' => 1, 'product' => 'core-premium', 'installation_id' => 'synthetic-installation', 'tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'project_id' => $this->project, 'core_sha256' => hash('sha256', $text), 'users' => [$this->owner->id], 'not_before' => time() - 5, 'expires_at' => time() + 600];
        $this->writeGrant();
        file_put_contents($this->grantRoot.'/policy.json', Scope::json(['schema_version' => 1, 'version' => 1, 'expires_at' => time() + 600, 'allowed_models' => [['provider' => 'openai', 'model' => 'synthetic-c2-model', 'priority' => 0, 'quality_priority' => 20], ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'priority' => 10, 'quality_priority' => 0]]]));
    }

    protected function tearDown(): void
    {
        if ($this->grantRoot !== '') {
            File::deleteDirectory($this->grantRoot);
        }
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

    private function writeGrant(array $changes = []): void
    {
        $bytes = Scope::json([...$this->grant, ...$changes]);
        file_put_contents($this->grantRoot.'/grant.json', Scope::json(['payload' => base64_encode($bytes), 'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $this->signingKey))]));
    }

    private function preview(array $changes = []): array
    {
        return $this->postJson($this->root().'/projects/'.$this->project.'/core-auto/preview', [...$this->payload('openai', 'synthetic-c2-model'), ...$changes])->assertOk()->json();
    }

    public function test_native_selection_has_no_provider_call_and_complex_task_uses_reviewed_priority(): void
    {
        $this->assertSame('openai', $this->preview()['provider']);
        $result = $this->preview(['response_format' => 'document']);
        $this->assertSame('anthropic', $result['provider']);
        $this->assertSame('context_and_quality_policy', $result['reason']);
        $this->assertArrayNotHasKey('admission', $result);
        $this->within(function () {
            $this->assertSame(0, DB::table('ai_runs')->count());
            $this->assertSame(0, DB::table('ai_holds')->count());
        });
        Http::assertNothingSent();
    }

    public function test_confirmed_selection_uses_gateway_core_snapshot_accounting_and_replays_without_dispatch(): void
    {
        $choice = $this->preview();
        $key = (string) Str::uuid();
        $data = [...$this->payload('openai', 'synthetic-c2-model'), 'routing_mode' => 'core_auto', 'routing_decision' => $choice['decision']];
        $url = $this->root().'/projects/'.$this->project.'/runs';
        $run = $this->postJson($url, $data, ['Idempotency-Key' => $key])->assertAccepted()->json('id');
        $this->execute($run);
        $this->within(function () use ($run) {
            $r = app(Scope::class)->get('ai_runs', $this->workspace, $run);
            $snapshot = Scope::decode(Crypt::decryptString($r->snapshot));
            $this->assertSame('openai', $snapshot['routing']['provider']);
            $this->assertSame($snapshot['core']['binding_id'], $snapshot['routing']['core_binding_id']);
            $this->assertSame('completed', $r->state);
            $this->assertSame(1, DB::table('ai_usage')->count());
            $this->assertNotNull(app(CreditEngine::class)->forRun($this->workspace, $run));
        });
        config(['ai.core_auto_enabled' => false]);
        $this->postJson($url, $data, ['Idempotency-Key' => $key])->assertAccepted()->assertJsonPath('id', $run);
        $this->getJson($this->root().'/conversations/'.$this->conversation)->assertOk()->assertJsonPath('runs.0.routing.model', 'synthetic-c2-model')->assertDontSee('grant_sha256');
        $this->execute($run);
        $this->assertSame(1, $this->provider->calls);
        Http::assertNothingSent();
    }

    public function test_tampered_changed_and_other_principal_decisions_do_not_create_runs(): void
    {
        $choice = $this->preview();
        $data = [...$this->payload('openai', 'synthetic-c2-model'), 'routing_mode' => 'core_auto', 'routing_decision' => $choice['decision']];
        $url = $this->root().'/projects/'.$this->project.'/runs';
        $this->postJson($url, [...$data, 'input' => 'Changed request'], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($url, [...$data, 'routing_decision' => 'tampered'], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable();
        $this->actingAs($this->other);
        $this->postJson($url, $data, ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->owner);
        $this->within(fn () => $this->assertSame(0, DB::table('ai_runs')->count()));
        Http::assertNothingSent();
    }

    public function test_budget_filters_candidates_without_changing_limits_or_reserving(): void
    {
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->where('provider', 'openai')->update(['token_limit' => 1]));
        $this->assertSame('anthropic', $this->preview()['provider']);
        $this->within(fn () => app(Scope::class)->table('ai_projects', $this->workspace)->where('id', $this->project)->update(['budget_limit' => 1]));
        $this->postJson($this->root().'/projects/'.$this->project.'/core-auto/preview', $this->payload('openai', 'synthetic-c2-model'))->assertUnprocessable()->assertJsonPath('message', 'core_auto_no_permitted_model');
        $this->within(function () {
            $this->assertSame(0, DB::table('ai_holds')->count());
            $this->assertSame(1, DB::table('ai_projects')->value('budget_limit'));
        });
        Http::assertNothingSent();
    }

    public function test_revoked_expired_wrong_scope_and_production_evaluation_grants_fail_closed(): void
    {
        foreach ([['expires_at' => time() - 1], ['workspace_id' => (string) Str::uuid()], ['users' => [$this->other->id]], ['product' => 'community']] as $change) {
            $this->writeGrant($change);
            $this->postJson($this->root().'/projects/'.$this->project.'/core-auto/preview', $this->payload('openai', 'synthetic-c2-model'))->assertForbidden();
        }
        $this->writeGrant();
        $this->app->instance('env', 'production');
        try {
            $this->within(fn () => app(CoreAutoAccess::class)->load($this->workspace, $this->project));
            $this->fail('Evaluation must not become production Core through a grant.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
            $this->assertSame('core_auto_production_authorization_required', $error->getMessage());
        } finally {
            $this->app->instance('env', 'testing');
        }
        Http::assertNothingSent();
    }

    public function test_policy_change_invalidates_preview_and_revocation_before_worker_prevents_dispatch(): void
    {
        $choice = $this->preview();
        $data = [...$this->payload('openai', 'synthetic-c2-model'), 'routing_mode' => 'core_auto', 'routing_decision' => $choice['decision']];
        $url = $this->root().'/projects/'.$this->project.'/runs';
        file_put_contents($this->grantRoot.'/policy.json', str_replace('"version":1', '"version":2', file_get_contents($this->grantRoot.'/policy.json')));
        $this->postJson($url, $data, ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
        $choice = $this->preview();
        $data['routing_decision'] = $choice['decision'];
        $run = $this->postJson($url, $data, ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted()->json('id');
        $this->writeGrant(['expires_at' => time() - 1]);
        $this->execute($run);
        $this->within(function () use ($run) {
            $this->assertSame('failed', app(Scope::class)->get('ai_runs', $this->workspace, $run)->state);
            $this->assertSame(0, DB::table('ai_attempts')->count());
            $this->assertSame(0, DB::table('ai_usage')->count());
        });
        $this->assertSame(0, $this->provider->calls);
        Http::assertNothingSent();
    }

    public function test_revocation_after_accepted_usage_prevents_local_tool_without_rewriting_receipt(): void
    {
        $choice = $this->preview();
        $data = [...$this->payload('openai', 'synthetic-c2-model'), 'routing_mode' => 'core_auto', 'routing_decision' => $choice['decision']];
        $run = $this->postJson($this->root().'/projects/'.$this->project.'/runs', $data, ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted()->json('id');
        $this->provider->script = function ($request, $emit) {
            $emit('message.delta', ['text' => 'Synthetic accepted partial.']);
            $this->writeGrant(['users' => []]);

            return CoreAutoFixtureProvider::known([['id' => 'synthetic-local-tool', 'name' => 'project_context', 'arguments' => '{}']]);
        };
        $this->execute($run);
        $this->execute($run);
        $this->within(function () use ($run) {
            $this->assertSame('failed', app(Scope::class)->get('ai_runs', $this->workspace, $run)->state);
            $this->assertSame(15, (int) DB::table('ai_usage')->sum('units'));
            $this->assertSame(0, DB::table('ai_events')->where('type', 'tool.activity')->count());
            $this->assertSame('Synthetic accepted partial.', DB::table('ai_messages')->where('role', 'assistant')->value('content'));
        });
        $this->assertSame(1, $this->provider->calls);
        Http::assertNothingSent();
    }

    public function test_stop_and_provider_affinity_preserve_core_and_manual_selection(): void
    {
        $run = $this->submit();
        $this->execute($run);
        $this->assertSame('openai', $this->preview(['response_format' => 'document'])['provider']);
        $choice = $this->preview();
        $data = [...$this->payload('openai', 'synthetic-c2-model'), 'routing_mode' => 'core_auto', 'routing_decision' => $choice['decision']];
        $next = $this->postJson($this->root().'/projects/'.$this->project.'/runs', $data, ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted()->json('id');
        $this->stop($next);
        $this->execute($next);
        $this->assertSame(1, $this->provider->calls);
        $this->getJson($this->root().'/conversations/'.$this->conversation)->assertJsonPath('runs.1.state', 'cancelled');
        config(['ai.core_auto_enabled' => false]);
        $manual = $this->submit();
        $this->execute($manual);
        $this->assertSame(2, $this->provider->calls);
        Http::assertNothingSent();
    }
}

final class CoreAutoFixtureProvider implements Provider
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
