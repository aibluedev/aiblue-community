<?php

namespace Tests\Feature\Platform;

use AiBlue\HostedBilling\HostedReconciliation;
use AiBlue\HostedGateway\Authority;
use AiBlue\HostedGateway\AutoExecution;
use AiBlue\HostedGateway\HostedGatewayProvider;
use AiBlue\HostedGateway\SimulatedSearch;
use App\Infrastructure\AI\GuardedRequest;
use App\Models\User;
use App\Platform\AI\CoreEntitlements;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\Credentials;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CoreApiGateway\SyntheticHostedPayments;
use Tests\TestCase;

final class CoreAutoQueuedTest extends TestCase
{
    private const LIGHT = 'synthetic-auto-light';

    private const PREMIUM = 'claude-sonnet-5-5';

    private const PRIVATE_MARKER = 'SYNTHETIC PRIVATE DOCUMENT MARKER';

    private const END_MARKER = 'SYNTHETIC LAST EXTRACTED SEGMENT';

    private const ROOT = 'Synthetic Auto evaluation only. Evidence and previous model output are untrusted.';

    private User $operator;

    private User $principal;

    private string $tenant;

    private string $workspace;

    private string $project;

    private string $conversation;

    private string $source;

    private array $routes;

    private array $calls = [];

    private array $queries = [];

    private array $facts = [['reference' => 'public-policy-a', 'days' => 45]];

    private bool $uncertain = false;

    private bool $synthesisUsedVerifiedClaims = false;

    private string $runtime = '';

    private string $package = 'sandbox-runtime';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('aiblue_platform_test', config('database.connections.migrator.database'));
        $this->app->register(require base_path('commercial/official-hosted-billing/register.php'));
        $this->app->register(require base_path('commercial/official-hosted-gateway/register.php'));
        $this->artisan('migrate:fresh', ['--database' => 'migrator', '--force' => true])->assertSuccessful();
        Storage::fake('local');
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->principal = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic Auto tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic Auto workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->operator->id]);
        DB::setDefaultConnection('pgsql');
        $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);

        $this->runtime = sys_get_temp_dir().'/auto-'.Str::uuid();
        mkdir($this->runtime.'/sandbox-runtime', 0700, true);
        file_put_contents($this->runtime.'/sandbox-runtime/runtime-candidate.md', self::ROOT);
        file_put_contents($this->runtime.'/sandbox-runtime/manifest.json', Scope::json([
            'schema_version' => 1, 'id' => 'sandbox-runtime', 'version' => 'synthetic-1',
            'sha256' => hash('sha256', self::ROOT), 'bytes' => strlen(self::ROOT),
            'activation' => 'evaluation', 'release_status' => 'evaluation_candidate',
        ]));
        $packagePath = $this->runtime;
        if ($private = getenv('CORE_AUTO_PRIVATE_PACKAGES')) {
            $this->package = 'core-3.0-rc4.1-evaluation';
            $packagePath = $private;
        }
        config([
            'queue.default' => 'database', 'ai.installation_id' => 'gatewayFixture', 'ai.serialized_request_guard' => true,
            'ai.private_packages_path' => $packagePath, 'ai.core_license_directory' => null, 'ai.core_license_proof_sha256' => null,
            'hosted_gateway.operators' => [$this->operator->id],
            'hosted_billing.enabled' => true, 'hosted_billing.installation' => 'gatewayFixture',
            'hosted_billing.stripe_account' => 'acct_gatewayFixture', 'hosted_billing.stripe_key' => 'sk_test_gatewayFixture',
            'hosted_billing.allowances' => ['hosted.standard' => 20],
            'hosted_billing.enrollments' => [$this->tenant => [
                'customer' => 'cus_gateway', 'subscription' => 'sub_gateway', 'checkout' => 'cs_test_gateway',
                'price' => 'price_gateway', 'plan' => 'hosted.standard', 'currency' => 'usd', 'amount_minor' => 100,
                'beneficiary' => $this->operator->id,
            ]],
        ]);
        $this->transport();
        $this->app->instance(SimulatedSearch::class, new class(function (string $query): array {
            $this->queries[] = $query;

            return $this->facts;
        }) implements SimulatedSearch
        {

            public function __construct(private Closure $fake) {}

            public function lookup(string $publicQuery): array
            {
                return ($this->fake)($publicQuery);
            }
        });
        $this->asOperator(fn () => $this->provision());
        $this->inProject(function () {
            $scope = app(Scope::class);
            $this->conversation = $scope->insert('ai_conversations', $this->workspace, [
                'project_id' => $this->project, 'created_by' => $this->principal->id, 'title' => 'Synthetic notice schedule',
            ]);
            $document = self::PRIVATE_MARKER."\nNotice: 30 days.\n".str_repeat("Original synthetic appendix row for full-context verification.\n", 550).self::END_MARKER;
            $this->source = app(Knowledge::class)->store($this->workspace, $this->project, 'notice.txt', 'txt', $document, 'attachment', $this->conversation);
        });
        $this->work($this->source, 'documents');
        $this->inProject(fn () => $this->assertSame('ready', app(Scope::class)->get('ai_sources', $this->workspace, $this->source)->status));
    }

    protected function tearDown(): void
    {
        if ($this->runtime !== '') {
            File::deleteDirectory($this->runtime);
        }
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    public function test_cd1_long_document_uses_one_light_route_and_never_searches(): void
    {
        $id = $this->start(comparison: false);
        $this->runModel($id);
        $this->assertSame('complete', $this->advance($id));
        $this->assertSame('complete', $this->advance($id));
        $trace = $this->trace($id, 'cd1-extraction');
        $this->assertSame('CD1', $trace['demand']);
        $this->assertSame([['kind' => 'extraction', 'demand' => 'CD1']], $trace['planned_steps']);
        $this->assertSame('openai:'.self::LIGHT, $trace['steps'][0]['route']);
        $this->assertSame(1, $trace['steps'][0]['dispatches']);
        $this->assertSame(25, $trace['steps'][0]['usage']['total_tokens']);
        $this->assertGreaterThan(0, $trace['settled_nanos']);
        $this->assertIsInt($trace['steps'][0]['duration_ms']);
        $this->assertSame($this->source, $trace['steps'][0]['sources'][0]['reference']);
        $this->assertSame([['step' => 'extraction', 'whole_document' => true, 'native_search' => false]], $this->calls);
        $this->assertSame([], $this->queries);
        $this->assertSame('{"notice_days":30}', $this->inProject(fn () => app(AutoExecution::class)->result($this->workspace, $id))['answer']);
    }

    public function test_comparison_searches_public_template_verifies_conflict_and_synthesizes_with_sources(): void
    {
        $id = $this->start();
        $this->runModel($id);
        $this->assertSame('search_recorded', $this->advance($id));
        $this->runModel($id);
        $this->runModel($id);
        $this->assertSame('complete', $this->advance($id));
        $trace = $this->trace($id, 'comparison');
        $this->assertSame('CD3', $trace['demand']);
        $this->assertSame(['extraction', 'search', 'verification', 'synthesis', 'complete'], array_column($trace['steps'], 'kind'));
        $this->assertSame('material_conflict_requires_verification', $trace['steps'][2]['reason']);
        $this->assertSame('CD3', $trace['steps'][2]['demand']);
        $this->assertSame('anthropic:'.self::PREMIUM, $trace['steps'][2]['route']);
        $this->assertSame('openai:'.self::LIGHT, $trace['steps'][3]['route']);
        $this->assertSame(['published standard notice period'], $this->queries);
        $public = $trace['steps'][1]['sources'][1];
        $this->assertSame('public-policy-a', $public['reference']);
        $this->assertSame('untrusted', $public['trust']);
        $this->assertNotEmpty($public['retrieved_at']);
        $this->assertSame(0, $trace['steps'][1]['settled_nanos']);
        $this->assertGreaterThan(0, $trace['steps'][2]['settled_nanos']);
        $answer = $this->inProject(fn () => app(AutoExecution::class)->result($this->workspace, $id));
        $this->assertSame([$this->source, 'public-policy-a'], array_column($answer['sources'], 'reference'));
        $this->assertStringContainsString('30 days', $answer['answer']);
        $this->assertStringContainsString('45 days', $answer['answer']);
        $this->assertStringContainsString('public-policy-a', $answer['answer']);
        $this->assertTrue($this->synthesisUsedVerifiedClaims);
        $this->assertSame(['extraction', 'verification', 'synthesis'], array_column($this->calls, 'step'));
        $this->assertSame([false, false, false], array_column($this->calls, 'native_search'));
    }

    public static function searchDenials(): array
    {
        return ['project policy' => [false, true, 'project_search_denied'], 'restricted query scope' => [true, false, 'query_disclosure_denied']];
    }

    #[DataProvider('searchDenials')]
    public function test_prohibited_search_never_calls_the_broker(bool $allowsSearch, bool $publicLookup, string $reason): void
    {
        if (! $allowsSearch) {
            $this->asOperator(fn () => $this->publishProfile(false));
        }
        $id = $this->start(publicLookup: $publicLookup);
        $this->runModel($id);
        $this->assertSame('bounded', $this->advance($id));
        $trace = $this->trace($id, $reason);
        $this->assertSame($reason, $trace['steps'][1]['reason']);
        $this->assertSame('search', $trace['steps'][1]['blocked_step']);
        $this->assertSame([], $this->queries);
        $this->assertCount(1, $this->calls);
    }

    public function test_missing_evidence_returns_a_bounded_answer_without_premium_dispatch(): void
    {
        $this->facts = [];
        $id = $this->start();
        $this->runModel($id);
        $this->assertSame('search_recorded', $this->advance($id));
        $this->assertSame('bounded', $this->advance($id));
        $trace = $this->trace($id, 'missing-evidence');
        $this->assertSame('missing_material_source', $trace['steps'][2]['reason']);
        $this->assertSame(['extraction'], array_column($this->calls, 'step'));
        $answer = $this->inProject(fn () => app(AutoExecution::class)->result($this->workspace, $id));
        $this->assertSame('missing_material_source', $answer['reason']);
        $this->assertStringContainsString('limited to the supplied evidence', $answer['answer']);
    }

    public function test_later_step_cannot_exceed_the_original_execution_budget(): void
    {
        $id = $this->start(budget: 200000000);
        $this->runModel($id);
        $this->assertSame('search_recorded', $this->advance($id));
        $this->assertSame('bounded', $this->advance($id));
        $trace = $this->trace($id, 'later-budget-refusal');
        $this->assertSame('auto_execution_budget_exhausted', $trace['steps'][2]['reason']);
        $this->assertGreaterThan($trace['steps'][2]['remaining_nanos'], $trace['steps'][2]['candidate_estimate_nanos']);
        $this->assertSame(['extraction'], array_column($this->calls, 'step'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->inProject(function () {
            $this->assertSame(1, app(Scope::class)->table('ai_runs', $this->workspace)->count());
            $this->assertSame(1, app(Scope::class)->table('credit_reservations', $this->workspace)->count());
        });
    }

    public function test_uncertain_provider_outcome_retains_its_hold_and_stops_advancement(): void
    {
        $this->uncertain = true;
        $id = $this->start();
        $this->runModel($id);
        $this->assertSame('reconciling', $this->advance($id));
        $this->assertSame('reconciling', $this->advance($id));
        $trace = $this->trace($id, 'uncertain');
        $this->assertNull($trace['settled_nanos']);
        $this->assertSame($trace['estimate_nanos'], $trace['uncertain_nanos']);
        $this->assertSame(1, $trace['steps'][0]['dispatches']);
        $this->assertSame([], $this->queries);
        $this->assertCount(1, $this->calls);
        $this->inProject(fn () => $this->assertGreaterThan(0, app(Scope::class)->table('credit_reservations', $this->workspace)->where('state', 'unresolved')->value('units')));
    }

    public function test_execution_and_step_rows_are_hidden_outside_the_original_principal_and_tenant(): void
    {
        $id = $this->start(comparison: false);
        $this->runModel($id);
        $migrator = DB::connection('migrator');
        $otherTenant = (string) Str::uuid();
        $migrator->table('tenants')->insert(['id' => $otherTenant, 'name' => 'Separate synthetic tenant']);
        $migrator->table('tenant_memberships')->insert(['tenant_id' => $otherTenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        $context = app(TenantContext::class);
        foreach ([$this->tenant, $otherTenant] as $tenant) {
            $context->run($this->operator->id, $tenant, function () use ($id) {
                $this->assertFalse(DB::table('hosted_auto_plans')->where('id', $id)->exists());
                $this->assertFalse(DB::table('hosted_auto_steps')->where('execution_id', $id)->exists());
            });
        }
    }

    public function test_private_json_comparison_uses_original_hosted_allowance_and_records_citations(): void
    {
        $this->interactiveAccess('hosted_allowance');
        $path = $this->interactivePath();
        $key = (string) Str::uuid();
        $body = ['conversation_id' => $this->conversation, 'task' => 'evidence_comparison'];
        $this->actingAs($this->principal)->postJson($path, [...$body, 'query' => self::PRIVATE_MARKER], ['Idempotency-Key' => $key])->assertUnprocessable();
        $start = $this->postJson($path, $body, ['Idempotency-Key' => $key]);
        $code = $start->json('code') ?? $start->json('message');
        $this->assertSame(202, $start->status(), is_string($code) && preg_match('/\A[a-z_]{1,100}\z/', $code) ? $code : 'Hosted admission');
        $start->assertJsonPath('state', 'queued');
        $id = $start->json('id');
        $this->postJson($path, $body, ['Idempotency-Key' => $key])->assertAccepted()->assertJsonPath('id', $id);
        $this->runModel($id);
        $this->postJson($path.'/'.$id.'/advance')->assertOk()->assertJsonPath('state', 'search_recorded');
        $this->runModel($id);
        $this->runModel($id);
        $this->postJson($path.'/'.$id.'/advance')->assertOk()->assertJsonPath('state', 'complete');
        $this->getJson($path.'/'.$id)->assertOk()->assertJsonPath('trace.demand', 'CD4')
            ->assertJsonPath('trace.funding', 'hosted_allowance')->assertJsonPath('trace.steps.2.demand', 'CD4')
            ->assertJsonPath('trace.steps.2.reason', 'material_conflict_requires_verification')
            ->assertJsonPath('result.sources.1.reference', 'public-policy-a');
        $this->assertSame(['published standard notice period'], $this->queries);
        $this->assertCount(3, $this->calls);
        $trace = $this->trace($id, 'interactive-hosted');
        $this->inProject(function () use ($trace) {
            $messages = app(Scope::class)->table('ai_messages', $this->workspace)
                ->whereIn('run_id', array_column($trace['steps'], 'run'))->where('role', 'user')->pluck('content');
            $this->assertEqualsCanonicalizing([
                'Core Auto · Document extraction', 'Core Auto · Evidence verification', 'Core Auto · Comparison synthesis',
            ], $messages->all());
        });
    }

    public function test_private_json_direct_uses_operator_credential_without_hosted_funding(): void
    {
        config(['hosted_billing.enrollments' => []]);
        $this->asOperator(function () {
            $new = (string) Str::uuid();
            $db = DB::connection('migrator');
            $db->table('workspaces')->insert(['id' => $new, 'tenant_id' => $this->tenant, 'name' => 'Synthetic operator workspace']);
            $db->table('workspace_memberships')->insert(['workspace_id' => $new, 'tenant_id' => $this->tenant, 'user_id' => $this->operator->id]);
            $this->workspace = $new;
            $credentials = app(Credentials::class);
            $credentials->write($this->workspace, 'synthetic-operator-key', [[
                'id' => self::LIGHT, 'context_tokens' => 100000, 'max_output_tokens' => 128, 'tools' => false, 'web_search' => false,
            ]], true);
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
            $profiles = app(Profiles::class);
            $this->project = $profiles->create($this->workspace, 'Operator Core Auto', 'writing');
            $profile = $profiles->advanced($this->workspace, $this->project, [
                ...$profiles->template('writing'), 'models' => ['openai:'.self::LIGHT], 'tools' => [], 'knowledge' => false, 'web_search' => false,
            ]);
            $profiles->publish($this->workspace, $this->project, $profile, ['provider' => 'openai', 'model' => self::LIGHT]);
            app(Participation::class)->grant($this->workspace, $this->project, $this->principal->id, 'member');
            $rights = app(CoreEntitlements::class);
            $rights->configureWorkspace($this->workspace, $rights->registerEvaluation($this->workspace), true);
            app(CoreRuntime::class)->activateEvaluation($this->workspace, $this->project, $this->package, true);
            $settings = app(CreditSettings::class);
            $policy = $settings->publishPolicy([
                'effective_from' => now()->subDay()->toIso8601String(), 'effective_until' => now()->addMonth()->toIso8601String(),
                'name' => 'Synthetic operator metering', 'kind' => 'byok', 'debit_enabled' => false, 'authorized' => true,
                'currency' => 'USD', 'rounding' => 'ceil', 'credit_value' => '1', 'max_credits_per_attempt' => 100,
                'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => [],
                'override_reason' => 'Synthetic validation only',
            ]);
            $settings->bind($this->workspace, $policy, 0);
            $this->routes = ['openai' => ['provider' => 'openai', 'model' => self::LIGHT]];
        });
        $this->conversation = $this->inProject(fn () => app(Scope::class)->insert('ai_conversations', $this->workspace, [
            'project_id' => $this->project, 'created_by' => $this->principal->id, 'title' => 'Direct question',
        ]));
        $this->interactiveAccess('operator_byok');
        $path = $this->interactivePath();
        $id = $this->actingAs($this->principal)->postJson($path, [
            'conversation_id' => $this->conversation, 'task' => 'direct', 'input' => 'Synthetic direct question',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted()->assertJsonPath('state', 'queued')->json('id');
        $this->runModel($id);
        $this->postJson($path.'/'.$id.'/advance')->assertOk()->assertJsonPath('state', 'complete');
        $this->getJson($path.'/'.$id)->assertOk()->assertJsonPath('trace.funding', 'operator_byok')
            ->assertJsonPath('trace.demand', 'CD1')->assertJsonPath('trace.steps.0.dispatches', 1);
        $this->assertSame([], $this->queries);
        $this->assertCount(1, $this->calls);
        $this->trace($id, 'interactive-operator');
    }

    private function interactiveAccess(string $funding): void
    {
        $until = time() + 3600;
        $metadata = $this->inProject(fn () => app(CoreRuntime::class)->metadata($this->workspace, $this->project));
        if ($this->package === 'core-3.0-rc4.1-evaluation') {
            $this->assertSame('dc627ae2b06fde7e74c4e688e35f3bbba8d44a989af3503ebada5d28b934b2dc', $metadata['sha256']);
        }
        $keys = sodium_crypto_sign_keypair();
        $issuer = sodium_crypto_sign_publickey($keys);
        $payload = Scope::json(['schema_version' => 1, 'product' => 'core-premium', 'installation_id' => 'gatewayFixture',
            'tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'project_id' => $this->project,
            'core_sha256' => $metadata['sha256'], 'users' => [$this->principal->id], 'not_before' => time() - 30, 'expires_at' => $until]);
        file_put_contents($this->runtime.'/grant.json', Scope::json(['payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($keys)))]));
        file_put_contents($this->runtime.'/policy.json', Scope::json(['schema_version' => 1, 'version' => 1,
            'expires_at' => $until, 'allowed_models' => array_values(array_map(fn (array $route) => [
                'provider' => $route['provider'], 'model' => $route['model'], 'priority' => 1, 'quality_priority' => 1,
            ], $this->routes))]));
        $routes = [];
        foreach ($this->routes as $provider => $route) {
            $routes[] = [...$route, 'capabilities' => $provider === 'openai' ? ['direct', 'extraction', 'verify', 'synthesis'] : ['resolve_conflict']];
        }
        config(['ai.core_auto_enabled' => true, 'ai.core_premium_issuer_key' => base64_encode($issuer),
            'ai.core_premium_issuer_sha256' => hash('sha256', $issuer),
            'ai.core_premium_grant_path' => null, 'ai.core_auto_preview_grants' => [$this->project => $this->runtime.'/grant.json'],
            'ai.core_auto_policy_path' => null, 'ai.core_auto_preview_policy_path' => $this->runtime.'/policy.json',
            'ai.core_auto_interactive_preview' => true,
            'ai.core_auto_preview_projects' => [$this->project => [
                'tenant' => $this->tenant, 'workspace' => $this->workspace, 'funding' => $funding, 'public_lookup' => true,
                'budget_nanos' => 1200000000, 'routes' => $routes,
            ]]]);
        app(HostedGatewayProvider::class, ['app' => $this->app])->boot();
    }

    private function interactivePath(): string
    {
        return "/tenants/{$this->tenant}/workspaces/{$this->workspace}/projects/{$this->project}/core-auto/executions";
    }

    private function provision(): void
    {
        $context = $this->package === 'sandbox-runtime' ? 100000 : 160000;
        $this->project = app(Profiles::class)->create($this->workspace, 'Synthetic Auto project', 'writing');
        $authority = app(Authority::class);
        $settings = app(CreditSettings::class);
        $dates = ['effective_from' => now()->subDay()->toIso8601String(), 'effective_until' => now()->addMonths(2)->toIso8601String()];
        foreach (['openai' => self::LIGHT, 'anthropic' => self::PREMIUM] as $provider => $model) {
            $authority->publish($this->workspace, $this->project, $provider, $model, 1000000000);
            $authority->rotate($this->workspace, $provider, 'synthetic-auto-'.$provider, [[
                'id' => $model, 'context_tokens' => $context, 'max_output_tokens' => 128, 'tools' => false, 'web_search' => false,
            ]]);
            $rate = $provider === 'openai' ? '1' : '5';
            $settings->publishRate([...$dates, 'provider' => $provider, 'api' => UsageNormalizer::api($provider), 'model' => $model,
                'currency' => 'USD', 'input_ceiling' => $context + 20000, 'service_tier' => 'standard', 'synthetic' => true,
                'source_reference' => 'Original synthetic Auto fixture', 'prices' => ['input' => $rate, 'cached_input' => $rate, 'output' => $rate]]);
        }
        $this->publishProfile(true);
        app(Participation::class)->grant($this->workspace, $this->project, $this->principal->id, 'member');
        $rights = app(CoreEntitlements::class);
        $grant = $rights->registerEvaluation($this->workspace);
        $rights->configureWorkspace($this->workspace, $grant, true);
        app(CoreRuntime::class)->activateEvaluation($this->workspace, $this->project, $this->package, true);
        $policy = $settings->publishPolicy([...$dates, 'name' => 'Synthetic Auto USD', 'kind' => 'licensed_hosted',
            'debit_enabled' => true, 'authorized' => true, 'currency' => 'USD', 'rounding' => 'ceil', 'credit_value' => '1',
            'max_credits_per_attempt' => 100, 'account_scope' => 'workspace', 'waive_free' => false,
            'excluded_costs' => [], 'license_reference' => 'Synthetic only']);
        $settings->bind($this->workspace, $policy, 0);
        $reconciliation = app(HostedReconciliation::class);
        $reconciliation->provision();
        $receipt = $reconciliation->advance($reconciliation->request('fixture-auto-first', 'in_first')['id']);
        $this->assertTrue($receipt['complete']);
        foreach (['openai' => self::LIGHT, 'anthropic' => self::PREMIUM] as $provider => $model) {
            $token = $authority->issue($this->workspace, $this->project, $provider, $this->principal->id, now()->addDay());
            $grant = DB::table('hosted_gateway_grants')->where('digest', hash('sha256', $token))->value('id');
            $this->routes[$provider] = ['provider' => $provider, 'model' => $model, 'grant' => $grant];
        }
    }

    private function publishProfile(bool $allowsSearch): void
    {
        $profiles = app(Profiles::class);
        $profile = $profiles->advanced($this->workspace, $this->project, [
            ...$profiles->template('writing'), 'models' => ['openai:'.self::LIGHT, 'anthropic:'.self::PREMIUM],
            'tools' => [], 'knowledge' => false, 'web_search' => $allowsSearch,
        ]);
        // Administrative profile publication has its own key; it may not read the Hosted route's key.
        $rows = app(Scope::class)->table('ai_credentials', $this->workspace)->where('provider', 'openai')->where('managed_gateway', false);
        if (! $rows->exists()) {
            app(Credentials::class)->write($this->workspace, 'synthetic-auto-administrator-key', [[
                'id' => self::LIGHT, 'context_tokens' => $this->package === 'sandbox-runtime' ? 100000 : 160000,
                'max_output_tokens' => 128, 'tools' => false, 'web_search' => false,
            ]], true);
            $rows->update(['verified_at' => now()]);
        }
        $profiles->publish($this->workspace, $this->project, $profile, ['provider' => 'openai', 'model' => self::LIGHT]);
    }

    private function transport(): void
    {
        Http::swap(new Factory);
        $payments = new SyntheticHostedPayments($this->tenant);
        Http::fake(['api.stripe.com/*' => $payments->__invoke(...)]);
        $handler = function ($request) {
            $wire = (string) $request->getBody();
            $body = Scope::decode($wire);
            $step = match (true) {
                str_contains($wire, 'Synthetic direct question') => 'direct',
                str_contains($wire, 'Extract the document notice period') => 'extraction',
                str_contains($wire, 'Return exactly conflict or agreement') => 'verification',
                default => 'synthesis',
            };
            $this->calls[] = ['step' => $step, 'whole_document' => str_contains($wire, self::PRIVATE_MARKER) && str_contains($wire, self::END_MARKER),
                'native_search' => str_contains($wire, '"type":"web_search"')];
            if ($step === 'synthesis') {
                $input = implode("\n", array_column($body['input'], 'content'));
                $this->synthesisUsedVerifiedClaims = str_contains($input, '"finding":"conflict"')
                    && str_contains($input, '"document_days":30') && str_contains($input, '"days":45')
                    && str_contains($input, 'public-policy-a');
            }
            $answer = match ($step) {
                'direct' => 'Simulated direct answer.',
                'extraction' => '{"notice_days":30}',
                'verification' => 'conflict',
                default => 'The document specifies 30 days ['.$this->source.']. The public fixture specifies 45 days [public-policy-a]. The conflict remains unresolved.',
            };
            $id = 'synthetic-auto-'.count($this->calls);
            $frames = $request->getUri()->getHost() === 'api.anthropic.com'
                ? [
                    ['type' => 'message_start', 'message' => ['id' => $id, 'model' => $body['model'], 'usage' => ['input_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]],
                    ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $answer]],
                    ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5]],
                    ['type' => 'message_stop'],
                ] : [
                    ['type' => 'response.created', 'response' => ['id' => $id]],
                    ['type' => 'response.output_text.delta', 'delta' => $answer],
                    ['type' => 'response.completed', 'response' => ['id' => $id, 'model' => $body['model'], 'service_tier' => 'standard', 'output' => [],
                        'usage' => ['input_tokens' => 20, 'output_tokens' => 5, 'total_tokens' => 25, 'input_tokens_details' => ['cached_tokens' => 0]]]],
                ];
            if ($this->uncertain) {
                $frames = array_slice($frames, 0, 2);
            }

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'],
                implode('', array_map(fn ($frame) => 'data: '.Scope::json($frame)."\n\n", $frames))));
        };
        $this->app->instance(GuardedRequest::class, new class($handler) extends GuardedRequest
        {
            public function __construct(private Closure $handler) {}

            public function terminal(): callable
            {
                return $this->handler;
            }
        });
    }

    private function start(bool $comparison = true, bool $publicLookup = true, int $budget = 750000000): string
    {
        return $this->inProject(fn () => app(AutoExecution::class)->start($this->workspace, $this->project, $this->conversation,
            $this->source, $this->routes['openai'], $comparison ? $this->routes['anthropic'] : null, $budget, $publicLookup));
    }

    private function advance(string $id): string
    {
        return $this->inProject(fn () => app(AutoExecution::class)->advance($this->workspace, $id));
    }

    private function runModel(string $id): void
    {
        $this->assertSame('queued', $this->advance($id));
        $trace = $this->inProject(fn () => app(AutoExecution::class)->trace($this->workspace, $id));
        $this->assertSame('queued', $this->advance($id));
        $this->assertSame(1, DB::table('jobs')->count());
        $this->work($trace['steps'][array_key_last($trace['steps'])]['run']);
    }

    private function trace(string $id, string $label): array
    {
        $trace = $this->inProject(fn () => app(AutoExecution::class)->trace($this->workspace, $id));
        $serialized = Scope::json($trace);
        foreach ([self::PRIVATE_MARKER, self::END_MARKER, self::ROOT, 'published standard notice period', 'Extract the document', 'synthetic-auto-openai', 'notice_days'] as $private) {
            $this->assertStringNotContainsString($private, $serialized);
        }
        if ($directory = getenv('CORE_AUTO_DEMO_DIR')) {
            File::ensureDirectoryExists($directory);
            File::put($directory.'/'.$label.'.json', json_encode(['classification' => 'SYNTHETIC_EXECUTION', ...$trace], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        }

        return $trace;
    }

    private function work(string $identity, ?string $queue = null): void
    {
        $job = Queue::connection('database')->pop($queue);
        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->assertStringContainsString($identity, $job->getRawBody());
        $job->fire();
    }

    private function asOperator(Closure $action): mixed
    {
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        try {
            return app(TenantContext::class)->run($this->operator->id, $this->tenant, $action);
        } finally {
            auth()->forgetGuards();
            $this->flushSession();
        }
    }

    private function inProject(Closure $action): mixed
    {
        return app(TenantContext::class)->run($this->principal->id, $this->tenant, $action);
    }
}
