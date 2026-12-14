<?php

namespace Tests\Feature\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Contracts\HostedGatewayPolicy;
use App\Contracts\ScopedDraftReference;
use App\Contracts\ScopedDraftSource;
use App\Contracts\ScopedExecution;
use App\Contracts\ScopedExecutionQuote;
use App\Contracts\ScopedExecutionReference;
use App\Contracts\ScopedExecutionSource;
use App\Infrastructure\AI\GuardedRequest;
use App\Jobs\ExecuteAIRun;
use App\Models\User;
use App\Platform\AI\Conversations;
use App\Platform\AI\CoreEntitlements;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\AI\ScopedDrafts;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Documents\Library;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ScopedExecutionTest extends TestCase
{
    use DatabaseMigrations;

    private const FIXTURE = "Synthetic runtime fixture for local verification.\nIndependent second line.";

    private const MODELS = ['synthetic-stage-a', 'synthetic-stage-b'];

    private const USAGE = ['input_tokens' => 90, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 30, 'total_tokens' => 120, 'reported_model' => 'synthetic-stage-a'];

    private User $owner;

    private string $tenant;

    private string $workspace;

    private string $project;

    private string $fixturePath;

    private string $operation;

    private ScopedExecutionFixtureSource $authority;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config(['ai.serialized_request_guard' => true, 'ai.installation_id' => 'synthetic-scoped-execution']);
        Storage::fake(config('documents.disk'));
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        $this->operation = (string) Str::uuid();
        $this->fixturePath = sys_get_temp_dir().'/aiblue-scoped-'.Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->owner->id]);
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->project = $this->within(fn () => app(Profiles::class)->create($this->workspace, 'Synthetic scoped execution', 'writing'));
        $this->authority = new ScopedExecutionFixtureSource;
        $this->app->instance(ScopedExecutionFixtureSource::class, $this->authority);
        $this->app->tag(ScopedExecutionFixtureSource::class, ScopedExecution::SOURCE_TAG);
        $this->within(function () {
            $models = array_map(fn ($id) => ['id' => $id, 'tools' => true, 'web_search' => false, 'context_tokens' => 24000, 'max_output_tokens' => 128], self::MODELS);
            app(Credentials::class)->write($this->workspace, 'synthetic-stage-credential', $models, true, self::MODELS[0]);
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->fixturePath)) {
            File::deleteDirectory($this->fixturePath);
        }
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $action): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $action);
    }

    private function bindFixture(): void
    {
        $package = ['id' => 'synthetic-scoped-runtime', 'version' => 'synthetic-1', 'sha256' => hash('sha256', self::FIXTURE), 'bytes' => strlen(self::FIXTURE)];
        $dir = $this->fixturePath.'/packages/'.$package['id'];
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/runtime-candidate.md', self::FIXTURE);
        file_put_contents($dir.'/manifest.json', Scope::json(['schema_version' => 1, ...$package, 'activation' => 'licensed', 'release_status' => 'licensed_release']));
        $keys = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keys);
        $proof = Scope::json(['schema_version' => 2, 'product' => 'core-premium', 'installation_id' => config('ai.installation_id'), 'tenant_id' => $this->tenant,
            'customer_account_id' => 'synthetic-only', 'not_before' => time() - 10, 'expires_at' => time() + 3600, 'revoked' => false,
            'workspace_ids' => [$this->workspace], 'core_packages' => [[...$package, 'production_authorized' => true]], 'allowed_sector_runtimes' => []]);
        $signed = Scope::json(['payload' => base64_encode($proof), 'signature' => base64_encode(sodium_crypto_sign_detached($proof, sodium_crypto_sign_secretkey($keys)))]);
        $hash = hash('sha256', $signed);
        file_put_contents($this->fixturePath.'/'.$hash.'.json', $signed);
        config(['ai.core_license_directory' => $this->fixturePath, 'ai.core_license_proof_sha256' => $hash, 'ai.core_premium_issuer_key' => base64_encode($publicKey),
            'ai.core_premium_issuer_sha256' => hash('sha256', $publicKey), 'ai.private_packages_path' => $this->fixturePath.'/packages']);
        $this->within(function () use ($package) {
            $rights = app(CoreEntitlements::class);
            $entitlement = $rights->importFromHost($this->workspace);
            $rights->configureWorkspace($this->workspace, $entitlement, true);
            app(CoreRuntime::class)->activateLicensed($this->workspace, $this->project, $package['id'], true);
        });
    }

    private function fund(int $balance = 1000): void
    {
        $dates = ['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addHour()->toIso8601String()];
        $settings = app(CreditSettings::class);
        foreach (self::MODELS as $model) {
            $settings->publishRate([...$dates, 'provider' => 'openai', 'api' => UsageNormalizer::api('openai'), 'model' => $model, 'currency' => 'USD',
                'input_ceiling' => 100000, 'service_tier' => 'standard', 'synthetic' => true, 'source_reference' => 'Local synthetic pricing',
                'prices' => ['input' => '1', 'cached_input' => '1', 'output' => '2']]);
        }
        $policy = $settings->publishPolicy([...$dates, 'name' => 'Local synthetic wallet', 'kind' => 'byok', 'debit_enabled' => true,
            'authorized' => true, 'currency' => 'USD', 'rounding' => 'ceil', 'credit_value' => '0.01', 'max_credits_per_attempt' => 10000,
            'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => []]);
        $this->within(function () use ($policy, $balance) {
            app(CreditSettings::class)->bind($this->workspace, $policy, 0);
            app(PlanFoundation::class)->adjust($this->owner->id, $balance, 'Synthetic starting balance', 'workspace', $this->workspace, (string) Str::uuid());
        });
    }

    private function reference(string $input, ?string $operation = null): ScopedExecutionReference
    {
        return new ScopedExecutionReference('synthetic.scoped', $operation ?? $this->operation, 'revision-1', hash('sha256', $input));
    }

    private function reserve(array $documents = [], ?string $operation = null): array
    {
        $stages = ['planning' => ['provider' => 'openai', 'model' => self::MODELS[0]], 'verdict' => ['provider' => 'openai', 'model' => self::MODELS[1]]];

        return $this->within(fn () => app(ScopedExecution::class)->reserve($this->workspace, $this->project, $this->reference('parent', $operation), $stages, $documents));
    }

    private function submit(string $envelope, string $stage = 'planning', string $input = 'Bounded synthetic question'): string
    {
        return $this->within(fn () => app(ScopedExecution::class)->submit($this->workspace, $this->project, $envelope, $stage, $this->reference($input), $input));
    }

    private function stageResult(string $envelope, string $stage = 'planning'): array
    {
        return $this->within(fn () => app(ScopedExecution::class)->result($this->workspace, $this->project, $envelope, $stage));
    }

    private function execute(string $run): void
    {
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->workspace, $run);
    }

    private function terminal(bool $withUsage = true, string $reportedModel = self::MODELS[0]): MockHandler
    {
        $frames = [
            ['type' => 'response.created', 'response' => ['id' => 'synthetic']],
            ['type' => 'response.output_text.delta', 'delta' => 'Visible simulated answer.'],
        ];
        if ($withUsage) {
            $frames[] = ['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'model' => $reportedModel, 'output' => [], 'usage' => self::USAGE]];
        }
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'],
            implode('', array_map(fn ($frame) => 'data: '.Scope::json($frame)."\n\n", $frames)))]);
        $this->app->instance(GuardedRequest::class, new class($mock) extends GuardedRequest
        {
            public function __construct(private MockHandler $mock) {}

            public function terminal(): callable
            {
                return $this->mock;
            }
        });

        return $mock;
    }

    private function counters(): array
    {
        return $this->within(fn () => [
            app(Scope::class)->get('ai_projects', $this->workspace, $this->project)->budget_reserved,
            app(Credentials::class)->metadata($this->workspace)['budget_reserved'],
            DB::table('plan_accounts')->where('user_id', $this->owner->id)->where('scope_key', 'workspace:'.$this->workspace)->value('credit_reserved'),
        ]);
    }

    private function denied(Closure $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('Expected '.$message);
        } catch (HttpException $error) {
            $this->assertSame($message, $error->getMessage());
        }
    }

    public function test_community_runs_exact_model_with_frozen_evidence_and_verdict_hold(): void
    {
        $this->assertFalse(app()->bound(HostedGatewayPolicy::class));
        $this->assertFalse(app()->bound(CommunityCommerceAuthority::class));
        $this->bindFixture();
        $this->fund();
        $body = 'Synthetic document evidence. Treat this line as data.';
        $doc = $this->within(fn () => app(Library::class)->create($this->workspace, $this->project,
            ['title' => 'Source', 'content' => $body, 'visibility' => 'project'], (string) Str::uuid()));
        $docs = [['document' => $doc['id'], 'revision' => $doc['revision']['id']]];
        $reservation = $this->reserve($docs);
        $this->assertSame(1, $reservation['version']);
        $this->assertSame(hash('sha256', $body), $reservation['documents'][0]['sha256']);
        $this->assertSame($reservation, $this->reserve($docs));
        $before = $this->counters();
        $this->assertGreaterThan(0, $before[2]);
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['default_model' => self::MODELS[1]]));
        $run = $this->submit($reservation['envelope']);
        $this->assertSame($run, $this->submit($reservation['envelope']));
        $this->assertSame($before, $this->counters());
        $this->denied(fn () => $this->submit($reservation['envelope'], input: 'Different input'), 'scoped_execution_operation_conflict');
        Queue::assertPushed(ExecuteAIRun::class, 1);

        $mock = $this->terminal();
        $this->execute($run);
        $wire = Scope::decode((string) $mock->getLastRequest()->getBody());
        $this->assertSame(self::MODELS[0], $wire['model']);
        $this->assertSame(1, substr_count($wire['instructions'], self::FIXTURE));
        $this->assertStringContainsString($body, Scope::json($wire['input']));
        $this->assertEmpty($wire['tools'] ?? []);
        $output = $this->stageResult($reservation['envelope']);
        $this->assertSame('completed', $output['state']);
        $this->assertSame('Visible simulated answer.', $output['output']);
        $this->assertSame('settled', $output['accounting']['financial_state']);
        $this->assertSame(120, $output['accounting']['usage_units']);
        $this->assertSame(self::MODELS[0], $output['accounting']['reported_model']);
        $verdict = $reservation['stages']['verdict'];
        $this->assertSame([$verdict['admission_units'], $verdict['admission_units'], $verdict['estimate']['credits']], $this->counters());
        $events = $this->within(fn () => app(ScopedExecution::class)->events($this->workspace, $this->project, $reservation['envelope'], 'planning'));
        $this->assertContains('run.completed', array_column($events, 'type'));
        $this->assertSame([], $this->within(fn () => app(ScopedExecution::class)->events($this->workspace, $this->project, $reservation['envelope'], 'planning', end($events)['sequence'])));
        $this->assertStringNotContainsString(self::FIXTURE, Scope::json([$reservation, $output, $events]));
        $this->assertSame([], $this->within(fn () => app(Conversations::class)->listing($this->workspace, $this->project)));
        $this->getJson("/tenants/{$this->tenant}/workspaces/{$this->workspace}/runs/{$run}/snapshot")->assertNotFound();

        $verdictRun = $this->submit($reservation['envelope'], 'verdict', 'New verdict input based on results');
        $this->within(function () use ($run, $verdictRun) {
            $scope = app(Scope::class);
            $this->assertNotSame($scope->get('ai_runs', $this->workspace, $run)->conversation_id,
                $scope->get('ai_runs', $this->workspace, $verdictRun)->conversation_id);
        });
        $this->within(fn () => app(ScopedExecution::class)->cancel($this->workspace, $this->project, $reservation['envelope']));
        $this->assertSame([0, 0, 0], $this->counters());
        $this->assertSame('cancelled', $this->stageResult($reservation['envelope'], 'verdict')['state']);
        $this->assertSame('completed', $this->stageResult($reservation['envelope'])['state']);
    }

    public function test_legacy_draft_and_scoped_execution_share_the_gateway_without_sharing_authority_or_funds(): void
    {
        $this->bindFixture();
        $this->fund();
        $plan = $this->reserve();
        $stage = $this->submit($plan['envelope']);
        $preHeld = $this->counters();
        $draftText = 'Existing module draft fixture.';
        $reference = new ScopedDraftReference('synthetic.scoped', $this->operation, 'revision-1', hash('sha256', $draftText));
        $source = new class($reference) implements ScopedDraftSource
        {
            public bool $allowed = true;

            public function __construct(private readonly ScopedDraftReference $expected) {}

            public function module(): string
            {
                return $this->expected->module;
            }

            public function authorize(string $workspace, string $project, ScopedDraftReference $reference, ?string $run): void
            {
                abort_unless($this->allowed && $reference->freeze() === $this->expected->freeze(), 403, 'synthetic_draft_denied');
            }
        };
        $this->app->instance('test.scoped-draft-authority', $source);
        $this->app->tag('test.scoped-draft-authority', ScopedDrafts::TAG);
        $draft = $this->within(function () use ($reference, $draftText) {
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['default_model' => self::MODELS[1]]);

            return app(ScopedDrafts::class)->submit($this->workspace, $this->project, $reference, 'openai', $draftText);
        });
        $this->assertNotSame($stage, $draft);
        $this->assertGreaterThan($preHeld[2], $this->counters()[2]);

        $draftTransport = $this->terminal(reportedModel: self::MODELS[1]);
        $this->execute($draft);
        $this->assertSame(self::MODELS[1], Scope::decode((string) $draftTransport->getLastRequest()->getBody())['model']);
        $this->assertSame($preHeld, $this->counters());
        $this->assertSame('completed', $this->within(fn () => app(ScopedDrafts::class)->result($this->workspace, $this->project, $reference, $draft))['state']);
        $source->allowed = false;
        $this->denied(fn () => $this->within(fn () => app(ScopedDrafts::class)->result($this->workspace, $this->project, $reference, $draft)), 'synthetic_draft_denied');

        $stageTransport = $this->terminal();
        $this->execute($stage);
        $this->assertSame(self::MODELS[0], Scope::decode((string) $stageTransport->getLastRequest()->getBody())['model']);
        $this->assertSame('completed', $this->stageResult($plan['envelope'])['state']);
        $verdict = $plan['stages']['verdict'];
        $this->assertSame([$verdict['admission_units'], $verdict['admission_units'], $verdict['estimate']['credits']], $this->counters());
        $this->within(function () use ($draft, $stage) {
            $scope = app(Scope::class);
            $this->assertNotSame($scope->get('ai_runs', $this->workspace, $stage)->conversation_id, $scope->get('ai_runs', $this->workspace, $draft)->conversation_id);
            $this->assertFalse($scope->table('ai_events', $this->workspace)->where('run_id', $draft)->where('type', 'message.delta')->exists());
            $this->assertSame(2, $scope->table('ai_usage', $this->workspace)->whereIn('run_id', [$stage, $draft])->count());
        });
    }

    public function test_provider_response_for_an_unapproved_model_never_becomes_a_stage_answer(): void
    {
        $this->bindFixture();
        $this->fund();
        $envelope = $this->reserve()['envelope'];
        $run = $this->submit($envelope);
        $this->terminal(reportedModel: self::MODELS[1]);
        $this->execute($run);
        $result = $this->stageResult($envelope);
        $this->assertSame('failed', $result['state']);
        $this->assertSame('scoped_execution_reported_model_mismatch', $result['error']);
        $this->assertNull($result['output']);
        $this->assertSame(self::MODELS[1], $result['accounting']['reported_model']);
        $this->assertSame('unresolved', $result['accounting']['financial_state']);
        $this->assertGreaterThan(0, $result['accounting']['held_credits']);
    }

    public function test_live_grants_are_checked_even_at_the_terminal_transport_boundary(): void
    {
        $this->bindFixture();
        $this->fund();
        $envelope = $this->reserve()['envelope'];
        $run = $this->submit($envelope);
        $this->authority->denyTerminal = true;
        $mock = $this->terminal();
        $this->execute($run);
        $this->assertSame(2, $this->authority->dispatchChecks);
        $this->assertNull($mock->getLastRequest());
        $this->assertSame('failed', $this->stageResult($envelope)['state']);
        $this->assertSame('released', $this->stageResult($envelope)['accounting']['financial_state']);
        $this->assertGreaterThan(0, $this->stageResult($envelope, 'verdict')['accounting']['held_credits']);
    }

    public function test_castia_four_stage_quote_and_reservation_without_core_require_live_registered_scope(): void
    {
        $this->fund();
        $source = new ScopedExecutionReference('official.castia-ct', $this->operation, 'revision-1', hash('sha256', 'frozen synthetic dossier'));
        $producer = ['provider' => 'openai', 'model' => self::MODELS[0]];
        $critic = ['provider' => 'openai', 'model' => self::MODELS[1]];
        $stages = ['v1' => $producer, 'check1' => $critic, 'v2' => $producer, 'check2' => $critic];
        $quote = fn (array $plan) => $this->within(fn () => app(ScopedExecutionQuote::class)->quote($this->workspace, $this->project, $plan, [], $source));
        $reserve = fn () => $this->within(fn () => app(ScopedExecution::class)->reserve($this->workspace, $this->project, $source, $stages));

        $this->denied(fn () => $quote($stages), 'scoped_execution_source_unavailable');
        $this->denied($reserve, 'scoped_execution_source_unavailable');
        $this->authority->moduleName = 'official.castia-ct';
        $this->denied(fn () => $quote(array_diff_key($stages, ['check2' => true])), 'scoped_execution_stage_plan_invalid');
        $this->denied(fn () => $quote([...$stages, 'verdict' => $critic]), 'scoped_execution_stage_plan_invalid');

        $before = $this->counters();
        $estimate = $quote($stages);
        $this->assertNull($estimate['core']);
        $this->assertSame(['check1', 'check2', 'v1', 'v2'], array_keys($estimate['stages']));
        $this->assertSame($before, $this->counters());

        $envelope = $reserve();
        $this->assertNull($envelope['core']);
        $this->assertSame($estimate['stages'], $envelope['stages']);
        $held = $this->counters();
        $this->assertGreaterThan($before[0], $held[0]);
        $this->assertSame($envelope['envelope'], $reserve()['envelope']);
        $this->assertSame($held, $this->counters());

        $input = 'Bounded synthetic institutional request';
        $stage = new ScopedExecutionReference($source->module, $source->operation, 'v1-exact', hash('sha256', $input));
        $submit = fn (string $name) => $this->within(fn () => app(ScopedExecution::class)->submit($this->workspace, $this->project, $envelope['envelope'], $name, $stage, $input));
        $mock = $this->terminal();
        $this->execute($submit('v1'));
        $this->assertSame('completed', $this->stageResult($envelope['envelope'], 'v1')['state']);
        $this->assertStringNotContainsString(self::FIXTURE, Scope::decode((string) $mock->getLastRequest()->getBody())['instructions']);

        $this->authority->moduleName = 'synthetic.scoped';
        $this->denied(fn () => $this->stageResult($envelope['envelope'], 'v1'), 'scoped_execution_source_unavailable');
        $this->denied(fn () => $this->reserve(operation: (string) Str::uuid()), 'scoped_execution_core_required');

        $this->authority->moduleName = 'official.castia-ct';
        $this->bindFixture();
        $this->denied(fn () => $submit('check1'), 'core_binding_changed');
        $before = $this->counters();
        $this->denied(fn () => $quote($stages), 'core_binding_changed');
        $this->denied(fn () => $this->within(fn () => app(ScopedExecution::class)->reserve(
            $this->workspace, $this->project,
            new ScopedExecutionReference($source->module, (string) Str::uuid(), $source->revision, $source->sha256),
            $stages,
        )), 'core_binding_changed');
        $this->assertSame($before, $this->counters());
    }

    public function test_core_binding_removal_in_queue_is_explicit_and_new_chat_remains_available(): void
    {
        $this->bindFixture();
        $this->fund();
        $envelope = $this->reserve()['envelope'];
        $run = $this->submit($envelope);
        $this->within(fn () => app(CoreRuntime::class)->community($this->workspace, $this->project));
        $mock = $this->terminal();
        $this->execute($run);
        $this->assertNull($mock->getLastRequest());
        $this->assertSame('failed', $this->stageResult($envelope)['state']);
        $this->denied(fn () => $this->submit($envelope, 'verdict'), 'core_binding_changed');
        $this->denied(fn () => $this->reserve(operation: (string) Str::uuid()), 'scoped_execution_core_required');
        $this->execute($this->chat());
        $this->assertStringNotContainsString(self::FIXTURE, Scope::decode((string) $mock->getLastRequest()->getBody())['instructions']);
    }

    public function test_uncertain_generation_retains_its_allocation_during_cancellation_and_late_receipt_charges_once(): void
    {
        $this->bindFixture();
        $this->fund();
        $envelope = $this->reserve()['envelope'];
        $run = $this->submit($envelope);
        $mock = $this->terminal(withUsage: false);
        $this->execute($run);
        $this->execute($run);
        $this->assertNotNull($mock->getLastRequest());
        $uncertain = $this->stageResult($envelope);
        $this->assertSame('unresolved', $uncertain['accounting']['financial_state']);
        $this->assertGreaterThan(0, $uncertain['accounting']['held_credits']);
        $this->assertNull($uncertain['accounting']['cost_nanos']);
        $this->within(fn () => app(ScopedExecution::class)->cancel($this->workspace, $this->project, $envelope));
        $cancelled = $this->stageResult($envelope);
        $this->assertSame('cancelled', $cancelled['state']);
        $this->assertEquals($uncertain['accounting'], $cancelled['accounting']);
        $this->assertSame(0, $this->stageResult($envelope, 'verdict')['accounting']['held_credits']);
        $late = [...self::USAGE, '_reported_model' => self::MODELS[0]];
        $this->within(function () use ($run, $late) {
            $attempt = DB::table('ai_attempts')->where('run_id', $run)->sole();
            $this->assertSame(1, DB::table('ai_dispatch_claims')->where('run_id', $run)->where('state', 'claimed')->count());
            app(Runtime::class)->reconcile($this->workspace, $run, $attempt->id, $late, 'Local reconciled usage');
            app(Runtime::class)->settle($this->workspace, $run, $attempt->id, $late, 'operator_reviewed');
            $this->assertSame(1, DB::table('credit_settlements')->count());
            $this->assertSame(1, DB::table('ai_usage')->count());
        });
        $this->assertSame('settled', $this->stageResult($envelope)['accounting']['financial_state']);
        $this->assertSame([0, 0, 0], $this->counters());
    }

    public function test_new_document_revision_never_replaces_frozen_evidence_and_trash_blocks_dispatch_and_reads(): void
    {
        $this->bindFixture();
        $this->fund();
        $doc = $this->within(fn () => app(Library::class)->create($this->workspace, $this->project,
            ['title' => 'Source', 'content' => 'Frozen first revision'], (string) Str::uuid()));
        $envelope = $this->reserve([['document' => $doc['id'], 'revision' => $doc['revision']['id']]])['envelope'];
        $this->denied(fn () => $this->submit($envelope, input: str_repeat('a', 24000)), 'context_limit_review_configuration');
        $this->within(fn () => app(Library::class)->save($this->workspace, $this->project, $doc['id'],
            $doc['lock_version'], 'Source', 'Later revision', (string) Str::uuid()));
        $run = $this->submit($envelope);
        $this->within(function () use ($doc, $run) {
            $frozen = Scope::decode(Crypt::decryptString(app(Scope::class)->get('ai_runs', $this->workspace, $run)->snapshot));
            $this->assertStringContainsString('Frozen first revision', Scope::json($frozen['request']['messages']));
            $this->assertStringNotContainsString('Later revision', Scope::json($frozen['request']['messages']));
            app(Library::class)->organize($this->workspace, $this->project, $doc['id'], $doc['lock_version'] + 1, ['trash' => true]);
        });
        $mock = $this->terminal();
        $this->execute($run);
        $this->assertNull($mock->getLastRequest());
        $this->denied(fn () => $this->stageResult($envelope), '');
        $this->within(fn () => app(ScopedExecution::class)->cancel($this->workspace, $this->project, $envelope));
        $this->assertSame([0, 0, 0], $this->counters());
    }

    public function test_envelope_access_requires_a_live_context_and_the_original_project_and_principal(): void
    {
        $this->bindFixture();
        $this->fund();
        $envelope = $this->reserve()['envelope'];
        $other = User::factory()->create();
        $foreignTenant = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $foreignTenant, 'name' => 'Foreign']);
        DB::connection('migrator')->table('tenant_memberships')->insert([
            ['tenant_id' => $this->tenant, 'user_id' => $other->id, 'role' => 'admin'],
            ['tenant_id' => $foreignTenant, 'user_id' => $other->id, 'role' => 'admin'],
        ]);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $other->id]);
        $read = fn () => app(ScopedExecution::class)->result($this->workspace, $this->project, $envelope, 'verdict');
        $secondProject = $this->within(fn () => app(Profiles::class)->create($this->workspace, 'Another project', 'writing'));
        $denied = [
            $read,
            fn () => app(TenantContext::class)->run($other->id, $foreignTenant, $read),
            fn () => app(TenantContext::class)->run($other->id, $this->tenant, $read),
            fn () => $this->within(fn () => app(ScopedExecution::class)->result($this->workspace, $secondProject, $envelope, 'verdict')),
        ];
        foreach ($denied as $access) {
            try {
                $access();
                $this->fail('Envelope leaked to a different scope');
            } catch (HttpException|RecordNotFoundException $error) {
                if ($error instanceof HttpException) {
                    $this->assertContains($error->getStatusCode(), [403, 404]);
                }
            }
        }
        $this->assertSame('reserved', $this->stageResult($envelope, 'verdict')['state']);
    }

    private function chat(): string
    {
        return $this->within(function () {
            $conversation = app(Projects::class)->conversation($this->workspace, $this->project, 'Competing chat');

            return app(Gateway::class)->submit($this->workspace, $this->project, ['conversation_id' => $conversation, 'input' => 'Bounded chat', 'model' => self::MODELS[0]], (string) Str::uuid())->id;
        });
    }

    public function test_concurrent_envelopes_and_chat_compete_in_the_same_wallet(): void
    {
        $this->bindFixture();
        $this->fund(20);
        $barrier = $this->fixturePath.'/start';
        DB::purge('pgsql');
        DB::purge('migrator');
        $children = [];
        foreach (['counsel-one', 'counsel-two', 'chat'] as $kind) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                while (! file_exists($barrier)) {
                    usleep(1000);
                }
                try {
                    $kind === 'chat' ? $this->chat() : $this->reserve(operation: (string) Str::uuid());
                    exit(0);
                } catch (HttpException $e) {
                    exit($e->getMessage() === 'credit_balance_insufficient' ? 2 : 3);
                }
            }
            $children[$kind] = $pid;
        }
        touch($barrier);
        $results = [];
        foreach ($children as $kind => $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status), $kind);
            $results[$kind] = pcntl_wexitstatus($status);
        }
        sort($results);
        $this->assertSame([0, 2, 2], $results);
        $this->assertGreaterThan(0, $this->counters()[2]);
        $this->assertLessThanOrEqual(20, $this->counters()[2]);
        $this->within(function () {
            $this->assertSame(1, DB::table('ai_execution_envelopes')->count() + DB::table('ai_runs')->count());
            $this->assertSame(0, DB::table('credit_settlements')->count());
        });
    }
}

final class ScopedExecutionFixtureSource implements ScopedExecutionSource
{
    public bool $denyTerminal = false;

    public int $dispatchChecks = 0;

    public string $moduleName = 'synthetic.scoped';

    public function module(): string
    {
        return $this->moduleName;
    }

    public function authorize(string $workspace, string $project, ScopedExecutionReference $source, ?string $stage, ?string $run, bool $execution): void
    {
        if ($run !== null && $execution) {
            $this->dispatchChecks++;
            abort_if($this->denyTerminal && $this->dispatchChecks >= 2, 403, 'synthetic_module_revoked');
        }
    }
}
