<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Provider;
use App\Platform\AI\Reasoning;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Identity\RegistrationPolicy;
use App\Platform\Identity\UserDirectory;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Original synthetic metadata/rates/protocol fixtures. Never evidence of a real provider call. */
class ModelRegistryApprovalTest extends TestCase
{
    use DatabaseMigrations;

    private const MODEL = 'synthetic-new-text';

    private User $operator;

    private string $tenant;

    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'two_factor_secret' => Crypt::encryptString('SYNTHETIC MFA')]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic registry']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic registry']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->operator->id]);
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(fn () => app(Credentials::class)->write($this->workspace, 'SYNTHETIC-credential-never-returned', $this->models(), true, 'claude-sonnet-5-5', 'anthropic'));
        $this->discover();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(\Closure $action): mixed
    {
        return app(TenantContext::class)->run($this->operator->id, $this->tenant, $action);
    }

    private function models(bool $includeNew = false): array
    {
        return [['id' => 'claude-sonnet-5-5', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200],
            ...($includeNew ? [['id' => self::MODEL, 'tools' => false, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]] : [])];
    }

    private function discover(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [
            ['id' => 'claude-sonnet-5-5', 'max_input_tokens' => 32000, 'max_tokens' => 1000],
            ['id' => self::MODEL, 'max_input_tokens' => 32000, 'max_tokens' => 1000],
        ], 'has_more' => false])]);
        $this->within(fn () => app(Credentials::class)->inspect($this->workspace, 'anthropic'));
    }

    private function metadata(): array
    {
        return $this->within(fn () => app(Credentials::class)->metadata($this->workspace, 'anthropic'));
    }

    private function rate(array $override = []): string
    {
        return app(CreditSettings::class)->publishRate([...$this->rateData(), ...$override]);
    }

    private function rateData(): array
    {
        return ['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String(),
            'provider' => 'anthropic', 'api' => UsageNormalizer::api('anthropic'), 'model' => self::MODEL,
            'currency' => 'USD', 'input_ceiling' => 32000, 'service_tier' => 'standard', 'synthetic' => true,
            'source_reference' => 'Original synthetic rate fixture', 'prices' => ['input' => '1', 'cached_input' => '0.5', 'output' => '2']];
    }

    private function review(string $rate, array $override = []): array
    {
        return [...['model' => self::MODEL, 'protocol' => 'Messages/2026-10-21', 'context_limit' => 32000, 'output_limit' => 1000,
            'tools' => false, 'web_search' => false, 'source_reference' => 'https://platform.claude.com/docs/en/models/overview',
            'source_date' => now()->toDateString(), 'rate_id' => $rate, 'confirmed' => true], ...$override];
    }

    private function approve(string $rate, array $override = []): array
    {
        return $this->within(fn () => app(Credentials::class)->approveModel($this->workspace, 'anthropic', $this->review($rate, $override), $this->metadataInContext()['configuration_version']));
    }

    private function metadataInContext(): array
    {
        return app(Credentials::class)->metadata($this->workspace, 'anthropic');
    }

    private function path(string $action): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/credentials/anthropic/'.$action;
    }

    public function test_operator_review_is_local_scoped_versioned_and_does_not_enable_select_or_change_budgets(): void
    {
        $rate = $this->rate();
        $before = $this->metadata();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $options = $this->getJson($this->path('review').'?model='.self::MODEL)->assertOk()->assertJsonPath('model', self::MODEL)->assertJsonPath('rates.0.id', $rate)->json();
        $this->assertSame('per_million_tokens', $options['rates'][0]['units']);
        $this->assertSame('1.000000000', $options['rates'][0]['prices']['input']);
        $approved = $this->postJson($this->path('approve-model'), [...$this->review($rate), 'expected_configuration_version' => $before['configuration_version']])->assertOk()->json();
        foreach (['models', 'default_model', 'spending_enabled', 'token_limit', 'budget_used', 'budget_reserved', 'fingerprint', 'verified_at'] as $key) {
            $this->assertSame($before[$key], $approved[$key], $key);
        }
        $record = $approved['discovery']['approvals'][self::MODEL];
        $this->assertSame(1, $record['version']);
        $this->assertSame($this->workspace, $record['workspace']);
        $this->assertSame($rate, $record['pricing']['id']);
        $this->assertSame(1, $record['pricing']['version']);
        $this->assertSame('USD', $record['pricing']['currency']);
        $this->assertSame('disabled', collect($approved['discovery']['registry']['models'])->firstWhere('id', self::MODEL)['state']);
        $this->assertNotSame($before['configuration_version'], $approved['configuration_version']);
        $this->assertStringNotContainsString('SYNTHETIC-credential', json_encode($approved));
        $this->within(function () {
            $this->assertSame(1, DB::table('management_events')->where('type', 'model.approved')->count());
            try {
                app(Credentials::class)->model($this->workspace, self::MODEL, 'anthropic');
                $this->fail('Review alone must not enable the model');
            } catch (HttpException $exception) {
                $this->assertSame('model_not_permitted', $exception->getMessage());
            }
        });
        $this->postJson($this->path('models'), ['models' => $this->models(true), 'default_model' => 'claude-sonnet-5-5', 'spending_enabled' => true,
            'expected_configuration_version' => $before['configuration_version']])->assertStatus(409);
        $this->postJson($this->path('models'), ['models' => $this->models(true), 'default_model' => 'claude-sonnet-5-5', 'spending_enabled' => true,
            'expected_configuration_version' => $approved['configuration_version']])->assertOk();
        $this->discover();
        $enabled = $this->within(fn () => app(Credentials::class)->model($this->workspace, self::MODEL, 'anthropic'));
        $this->assertSame($record['revision'], $enabled['registry_approval']['revision']);
        $this->assertSame($rate, $enabled['registry_approval']['pricing']['id']);
        $this->assertSame(['default' => []], Reasoning::capability('anthropic', self::MODEL)['choices']);
        $this->assertSame('claude-sonnet-5-5', $this->metadata()['default_model']);
        Http::assertSentCount(1);
    }

    public function test_unknown_protocol_capability_source_limits_or_unpriced_components_fail_only_the_candidate(): void
    {
        $rate = $this->rate();
        foreach ([['protocol' => 'unknown/v99'], ['tools' => true], ['web_search' => true], ['source_reference' => 'https://untrusted.example.test/models'],
            ['source_date' => now()->addDay()->toDateString()], ['context_limit' => 64000], ['output_limit' => 2000], ['confirmed' => false], ['reasoning' => 'high']] as $override) {
            try {
                $this->approve($rate, $override);
                $this->fail('Unreviewed capability admitted');
            } catch (HttpException|ValidationException) {
                $this->assertSame($this->models(), $this->metadata()['models']);
            }
        }
        $this->within(fn () => $this->assertSame('claude-sonnet-5-5', app(Credentials::class)->model($this->workspace, 'claude-sonnet-5-5', 'anthropic')['id']));
        $this->within(fn () => $this->assertSame(0, DB::table('management_events')->where('type', 'model.approved')->count()));
        $next = $this->rate(['previous_id' => $rate, 'prices' => ['input' => '1', 'output' => '2']]);
        try {
            $this->approve($next);
            $this->fail('An unknown cached-input price must not mean free');
        } catch (HttpException $exception) {
            $this->assertSame('model_rate_components_missing', $exception->getMessage());
        }
        $this->assertArrayNotHasKey('approvals', $this->metadata()['discovery']);
    }

    public function test_discovery_failure_and_key_rotation_retain_review_but_never_inherit_old_account_availability(): void
    {
        $this->approve($this->rate());
        $before = $this->metadata();
        $record = $before['discovery']['approvals'][self::MODEL];
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response([], 503)]);
        $this->within(fn () => app(Credentials::class)->inspect($this->workspace, 'anthropic'));
        $stale = $this->metadata();
        $this->assertSame($record, $stale['discovery']['approvals'][self::MODEL]);
        $this->assertSame('stale', $stale['discovery']['registry']['status']);
        $this->assertNull($stale['verified_at']);
        $this->within(fn () => app(Credentials::class)->write($this->workspace, 'SYNTHETIC-replaced-key', $this->models(), true, 'claude-sonnet-5-5', 'anthropic'));
        $rotated = $this->metadata();
        $this->assertSame($record, $rotated['discovery']['approvals'][self::MODEL]);
        $this->assertArrayNotHasKey('available_models', $rotated['discovery']);
        $this->assertArrayNotHasKey('last_successful', $rotated['discovery']);
        $this->assertNull($rotated['verified_at']);
        $this->assertSame($before['models'], $rotated['models']);
        $this->assertSame($before['default_model'], $rotated['default_model']);
        $this->assertSame($before['token_limit'], $rotated['token_limit']);
        $this->discover();
        $this->assertSame('disabled', collect($this->metadata()['discovery']['registry']['models'])->firstWhere('id', self::MODEL)['state']);
    }

    public function test_frozen_execution_binds_review_and_price_revision_without_new_provider_protocol_or_credit_requirement(): void
    {
        $rate = $this->rate();
        $approved = $this->approve($rate);
        $credit = app(CreditSettings::class);
        $policy = $credit->publishPolicy(['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String(),
            'name' => 'Optional BYOK accounting fixture', 'kind' => 'byok', 'debit_enabled' => false, 'authorized' => true, 'currency' => 'USD',
            'rounding' => 'ceil', 'credit_value' => '0.01', 'max_credits_per_attempt' => 250, 'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => []]);
        $this->within(fn () => $credit->bind($this->workspace, $policy, 0));
        $this->within(fn () => app(Credentials::class)->configureModels($this->workspace, $this->models(true), true, 'claude-sonnet-5-5', 'anthropic', null, $approved['configuration_version']));
        $this->discover();
        $project = $this->within(function () {
            $profiles = app(Profiles::class);
            $project = $profiles->create($this->workspace, 'Synthetic reviewed model project', 'writing');
            $row = app(Scope::class)->get('ai_projects', $this->workspace, $project);
            $configuration = $profiles->configuration(app(Scope::class)->get('ai_profiles', $this->workspace, $row->published_profile));
            $draft = $profiles->advanced($this->workspace, $project, [...$configuration, 'tools' => [], 'models' => ['anthropic:'.self::MODEL]]);
            $profiles->publish($this->workspace, $project, $draft, ['provider' => 'anthropic', 'model' => self::MODEL]);

            return $project;
        });
        $provider = new class implements Provider
        {
            public int $calls = 0;

            public function execute(string $key, array $request, \Closure $emit, \Closure $cancelled): array
            {
                $this->calls++;
                $emit('provider.accepted', ['response_id' => 'synthetic-reviewed-text']);
                $emit('message.delta', ['text' => 'Synthetic approved-model response.']);

                return ['outcome' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20], 'calls' => [], 'continuation' => 'W10='];
            }
        };
        $this->app->instance(Provider::class, $provider);
        $run = $this->within(function () use ($project) {
            $conversation = app(Projects::class)->conversation($this->workspace, $project, 'Synthetic review acceptance');

            return app(Gateway::class)->submit($this->workspace, $project, ['conversation_id' => $conversation, 'input' => 'Synthetic request.', 'provider' => 'anthropic', 'model' => self::MODEL, 'web_search' => false], (string) Str::uuid())->id;
        });
        app(Runtime::class)->execute($this->operator->id, $this->tenant, $this->workspace, $run);
        app(Runtime::class)->execute($this->operator->id, $this->tenant, $this->workspace, $run);
        $frozen = $this->within(function () use ($run, $rate, $approved) {
            $row = app(Scope::class)->get('ai_runs', $this->workspace, $run);
            $this->assertSame('completed', $row->state, (string) $row->error_code);
            $snapshot = Scope::decode(Crypt::decryptString($row->snapshot));
            $this->assertSame($approved['discovery']['approvals'][self::MODEL]['revision'], $snapshot['model']['registry_approval']['revision']);
            $this->assertSame($rate, $snapshot['model']['registry_approval']['pricing']['id']);
            $this->assertSame($rate, $snapshot['credit_economics']['rate']['id']);
            $this->assertFalse($snapshot['credit_economics']['debit_enabled']);
            $this->assertSame('default', $snapshot['reasoning']['selection']);
            $this->assertSame([], $snapshot['reasoning']['parameters']);

            return $row->snapshot;
        });
        $this->assertSame(1, $provider->calls);
        $this->rate(['previous_id' => $rate, 'prices' => ['input' => '2', 'cached_input' => '1', 'output' => '4']]);
        $this->within(function () use ($run, $frozen) {
            $this->assertSame($frozen, app(Scope::class)->get('ai_runs', $this->workspace, $run)->snapshot);
            $this->assertSame('claude-sonnet-5-5', app(Credentials::class)->model($this->workspace, 'claude-sonnet-5-5', 'anthropic')['id']);
            try {
                app(Credentials::class)->model($this->workspace, self::MODEL, 'anthropic');
                $this->fail('A new price requires review for only this governed model');
            } catch (HttpException $exception) {
                $this->assertSame('model_rate_review_required', $exception->getMessage());
            }
        });
    }

    public function test_current_discovery_and_tenant_operator_boundaries_are_required_for_review(): void
    {
        $rate = $this->rate();
        $before = $this->metadata()['configuration_version'];
        $other = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $otherTenant = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $otherTenant, 'name' => 'Other']);
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $otherTenant, 'user_id' => $other->id, 'role' => 'admin']);
        $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson($this->path('approve-model'), [...$this->review($rate), 'expected_configuration_version' => $before])->assertForbidden();
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response([], 503)]);
        $this->within(fn () => app(Credentials::class)->inspect($this->workspace, 'anthropic'));
        try {
            $this->approve($rate);
            $this->fail('Stale provider availability must not qualify a candidate');
        } catch (HttpException $exception) {
            $this->assertSame('model_current_discovery_required', $exception->getMessage());
        }
        $this->assertArrayNotHasKey('approvals', $this->metadata()['discovery']);
    }

    public function test_gemini_model_ids_cannot_inject_a_url_action(): void
    {
        $this->within(fn () => app(Credentials::class)->write($this->workspace, 'SYNTHETIC-google-key', [], false, null, 'gemini'));
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [['name' => 'models/synthetic:action', 'supportedGenerationMethods' => ['generateContent'], 'inputTokenLimit' => 32000, 'outputTokenLimit' => 1000]]])]);
        $this->within(fn () => app(Credentials::class)->inspect($this->workspace, 'gemini'));
        try {
            $this->within(fn () => app(Credentials::class)->approveModel($this->workspace, 'gemini', $this->review((string) Str::uuid(),
                ['model' => 'synthetic:action', 'protocol' => 'GenerateContent/v1beta', 'source_reference' => 'https://ai.google.dev/gemini-api/docs/models']),
                app(Credentials::class)->metadata($this->workspace, 'gemini')['configuration_version']));
            $this->fail('URL action accepted as a model path');
        } catch (HttpException $exception) {
            $this->assertSame('model_id_not_safe_for_adapter', $exception->getMessage());
        }
    }

    public function test_public_offer_excludes_only_blocked_governed_models_and_reports_review_reason_to_operator(): void
    {
        $rate = $this->rate();
        $approved = $this->approve($rate);
        $credit = app(CreditSettings::class);
        $policy = $credit->publishPolicy(['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String(),
            'name' => 'Bounded public registry fixture', 'kind' => 'byok', 'debit_enabled' => true, 'authorized' => true, 'currency' => 'USD',
            'rounding' => 'ceil', 'credit_value' => '0.01', 'max_credits_per_attempt' => 250, 'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => []]);
        $this->within(fn () => $credit->bind($this->workspace, $policy, 0));
        $this->within(fn () => app(Credentials::class)->configureModels($this->workspace, $this->models(true), true, 'claude-sonnet-5-5', 'anthropic', null, $approved['configuration_version']));
        $this->discover();
        $project = $this->within(function () {
            $profiles = app(Profiles::class);
            $project = $profiles->create($this->workspace, 'Synthetic public registry project', 'writing');
            $row = app(Scope::class)->get('ai_projects', $this->workspace, $project);
            $config = $profiles->configuration(app(Scope::class)->get('ai_profiles', $this->workspace, $row->published_profile));
            $draft = $profiles->advanced($this->workspace, $project, [...$config, 'tools' => [], 'models' => ['anthropic:'.self::MODEL, 'anthropic:claude-sonnet-5-5']]);
            $profiles->publish($this->workspace, $project, $draft, ['provider' => 'anthropic', 'model' => self::MODEL]);

            return $project;
        });
        app(RegistrationPolicy::class)->configure('verified', 1);
        $onboarding = app(PublicChatOnboarding::class);
        $onboarding->configure($this->operator, 2, $this->tenant.'/'.$this->workspace.'/'.$project, 250);
        $ready = $onboarding->operatorOptions(app(UserDirectory::class))['readiness'];
        $this->assertSame('ready', $ready['state']);
        $this->assertSame([['provider' => 'anthropic', 'id' => self::MODEL]], $ready['models']);
        $this->assertSame([], $ready['blocked_models']);
        $this->rate(['previous_id' => $rate, 'prices' => ['input' => '2', 'cached_input' => '1', 'output' => '4']]);
        $blocked = $onboarding->operatorOptions(app(UserDirectory::class))['readiness'];
        $this->assertSame('unavailable', $blocked['state']);
        $this->assertSame([], $blocked['models']);
        $this->assertSame([['provider' => 'anthropic', 'id' => self::MODEL, 'reason' => 'model_rate_review_required']], $blocked['blocked_models']);
        $this->assertSame('unavailable', $onboarding->publicOffer()['state']);
        $this->rate(['model' => 'claude-sonnet-5-5']);
        $available = $onboarding->operatorOptions(app(UserDirectory::class))['readiness'];
        $this->assertSame('ready', $available['state']);
        $this->assertSame([['provider' => 'anthropic', 'id' => 'claude-sonnet-5-5']], $available['models']);
        $this->assertSame($blocked['blocked_models'], $available['blocked_models']);
        $this->assertSame('ready', $onboarding->publicOffer()['state']);
        $this->assertSame('claude-sonnet-5-5', $this->metadata()['default_model']);
        $this->within(fn () => $this->assertSame(0, DB::table('credit_entries')->count()));
    }

    public function test_discovery_cas_cannot_overwrite_a_real_review_and_active_metadata_requires_explicit_disabling(): void
    {
        $rate = $this->rate();
        $this->travelTo(now()->startOfSecond());
        $this->within(fn () => app(Scope::class)->table('ai_credentials', $this->workspace)->update(['updated_at' => now()]));
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => function () use ($rate) {
            // Exercise the actual review writer during the reader's HTTP window, not a copied JSON mutation.
            app(Credentials::class)->approveModel($this->workspace, 'anthropic', $this->review($rate), $this->metadataInContext()['configuration_version']);

            return Http::response(['data' => [['id' => 'claude-sonnet-5-5'], ['id' => self::MODEL]], 'has_more' => false]);
        }]);
        $this->within(function () {
            try {
                app(Credentials::class)->inspect($this->workspace, 'anthropic');
                $this->fail('The reader must not erase a newer approval');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertSame('provider_configuration_changed_reconnect', $exception->getMessage());
            }
        });
        $approved = $this->metadata();
        $this->assertSame(1, $approved['discovery']['approvals'][self::MODEL]['version']);
        $this->assertSame($this->models(), $approved['models']);
        $this->within(fn () => app(Credentials::class)->configureModels($this->workspace, $this->models(true), true, 'claude-sonnet-5-5', 'anthropic', null, $approved['configuration_version']));
        $this->discover();
        try {
            $this->approve($rate);
            $this->fail('An active governed model must be disabled before metadata changes');
        } catch (HttpException $exception) {
            $this->assertSame('model_disable_before_metadata_review', $exception->getMessage());
        }
        $enabled = $this->metadata();
        $this->within(fn () => app(Credentials::class)->configureModels($this->workspace, $this->models(true), false, 'claude-sonnet-5-5', 'anthropic', null, $enabled['configuration_version']));
        $revised = $this->approve($rate);
        $this->assertSame(2, $revised['discovery']['approvals'][self::MODEL]['version']);
        $this->assertFalse($revised['spending_enabled']);
        $this->assertSame($enabled['models'], $revised['models']);
        $this->assertSame($enabled['default_model'], $revised['default_model']);
        $this->within(fn () => $this->assertSame(2, DB::table('management_events')->where('type', 'model.approved')->count()));
        $this->travelBack();
    }

    public function test_credit_module_exposes_exact_bounded_read_only_model_rate_identities(): void
    {
        $rate = $this->rate();
        $this->rate(['model' => 'claude-sonnet-5-5']);
        $settings = app(CreditSettings::class);
        $api = UsageNormalizer::api('anthropic');
        $this->assertSame([$rate], $settings->currentModelRateIds('anthropic', $api, self::MODEL));
        $this->assertSame($rate, $settings->latestModelRateId('anthropic', $api, self::MODEL, 'USD'));
        $this->assertSame([], $settings->currentModelRateIds('anthropic', $api, 'synthetic-absent-model'));
        $this->assertNull($settings->latestModelRateId('anthropic', $api, self::MODEL, 'BRL'));
        $next = $this->rate(['previous_id' => $rate, 'prices' => ['input' => '2', 'cached_input' => '1', 'output' => '4']]);
        $this->assertSame($next, $settings->latestModelRateId('anthropic', $api, self::MODEL, 'USD'));
        $this->assertSame([$next, $rate], $settings->currentModelRateIds('anthropic', $api, self::MODEL));
        $this->assertDatabaseCount('plan_accounts', 0);
        $this->assertDatabaseCount('credit_entries', 0);
    }
}
