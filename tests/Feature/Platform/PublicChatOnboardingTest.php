<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Provider;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Identity\RegistrationPolicy;
use App\Platform\Identity\UserDirectory;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Local synthetic principals and metering fixtures; never provider, payment or commercial evidence. */
class PublicChatOnboardingTest extends TestCase
{
    use DatabaseMigrations;

    private User $operator;

    private string $tenant;

    private string $workspace;

    private string $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'two_factor_secret' => Crypt::encryptString('SYNTHETIC operator MFA')]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Private operator tenant']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Private operator workspace']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->operator->id]);
        DB::setDefaultConnection('pgsql');
        $this->asOperator();
        app(RegistrationPolicy::class)->configure('verified', 1);
        $this->project = app(TenantContext::class)->run($this->operator->id, $this->tenant, function () {
            $project = app(Profiles::class)->create($this->workspace, 'Private starter project name', 'writing');
            app(Credentials::class)->write($this->workspace, 'SYNTHETIC-no-provider-credential', [
                ['id' => 'SYNTHETIC-metered-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200],
            ], true);
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);

            return $project;
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function asOperator(): void
    {
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function user(bool $mfa = true): User
    {
        return User::factory()->create(['public_chat_eligible' => true, 'two_factor_confirmed_at' => $mfa ? now() : null,
            'two_factor_secret' => $mfa ? Crypt::encryptString('SYNTHETIC new-user MFA') : null]);
    }

    private function meter(): void
    {
        $this->asOperator();
        $settings = app(CreditSettings::class);
        $dates = ['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String()];
        $settings->publishRate([...$dates, 'provider' => 'openai', 'api' => UsageNormalizer::api('openai'), 'model' => 'SYNTHETIC-metered-model',
            'currency' => 'USD', 'input_ceiling' => 16000, 'service_tier' => 'standard', 'synthetic' => true,
            'source_reference' => 'Deterministic fixture only', 'prices' => ['input' => '1', 'cached_input' => '0.5', 'output' => '2']]);
        $policy = $settings->publishPolicy([...$dates, 'name' => 'Synthetic bounded public offer', 'kind' => 'byok', 'debit_enabled' => true,
            'authorized' => true, 'currency' => 'USD', 'rounding' => 'ceil', 'credit_value' => '0.01', 'max_credits_per_attempt' => 250,
            'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => []]);
        app(TenantContext::class)->run($this->operator->id, $this->tenant, fn () => $settings->bind($this->workspace, $policy, 0));
    }

    private function configure(): void
    {
        $this->meter();
        app(PublicChatOnboarding::class)->configure($this->operator, 2, $this->tenant.'/'.$this->workspace.'/'.$this->project, 250);
    }

    private function destination(): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->project;
    }

    public function test_verified_account_without_offer_has_typed_setup_state_and_registration_is_not_blocked(): void
    {
        auth()->logout();
        $this->post('/register', ['name' => 'Synthetic free registrant', 'email' => 'onboarding@example.test', 'password' => 'long-synthetic-password', 'password_confirmation' => 'long-synthetic-password', 'language' => 'pt_BR'])->assertRedirect('/email/verify');
        $user = User::where('email', 'onboarding@example.test')->firstOrFail();
        $this->assertTrue($user->public_chat_eligible);
        $user->forceFill(['email_verified_at' => now()])->save();
        $status = app(PublicChatOnboarding::class)->status($user);
        $this->assertSame('setup_required', $status['state']);
        $this->assertSame('starter_not_configured', $status['reason']);
        $this->assertFalse($status['can_enroll']);
        $this->assertNull($status['next_url']);
        $this->assertSame(['state' => 'not_configured', 'authentication' => ['email' => true, 'mfa' => true]], app(PublicChatOnboarding::class)->publicOffer());
        $this->assertDatabaseCount('plan_accounts', 0);
        $this->assertDatabaseCount('credit_entries', 0);
        Http::assertNothingSent();
    }

    public function test_readiness_checks_precede_mfa_and_public_projection_never_discloses_private_setup(): void
    {
        $this->configure();
        $user = $this->user(false);
        $this->actingAs($user);
        $onboarding = app(PublicChatOnboarding::class);
        $status = $onboarding->status($user);
        $this->assertSame('mfa_required', $status['state']);
        $this->assertFalse($status['can_enroll']);
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_secret' => Crypt::encryptString('SYNTHETIC ready MFA')])->save();
        $status = $onboarding->status($user);
        $this->assertSame('ready', $status['state']);
        $this->assertTrue($status['can_enroll']);
        $this->assertSame('Free', $status['plan']['name']);
        $this->assertSame(250, $status['credits']);
        $this->assertSame([['provider' => 'openai', 'id' => 'SYNTHETIC-metered-model']], $status['models']);
        foreach ([$this->tenant, $this->workspace, $this->project, 'Private starter project name', 'SYNTHETIC-no-provider-credential'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($status));
        }
        $this->assertSame(['state' => 'ready', 'authentication' => ['email' => true, 'mfa' => true]], $onboarding->publicOffer());
        $this->assertDatabaseCount('plan_accounts', 0);
        $this->assertDatabaseCount('credit_entries', 0);
        Http::assertNothingSent();
    }

    public function test_operator_wizard_reuses_model_and_rate_readiness_and_protected_free_default_without_grants(): void
    {
        $onboarding = app(PublicChatOnboarding::class);
        $options = $onboarding->operatorOptions(app(UserDirectory::class));
        $this->assertSame('Free', $options['default_plan']['name']);
        $this->assertSame('not_configured', $options['readiness']['state']);
        $this->assertSame('metering_required', $options['projects'][0]['readiness']['reason']);
        $this->assertTrue($options['projects'][0]['readiness']['checks']['provider']);
        $this->assertFalse($options['projects'][0]['readiness']['checks']['metering']);
        $this->assertSame('public_plan_checkout_not_configured', $options['paid_offer']['reason']);
        $this->configure();
        $options = $onboarding->operatorOptions(app(UserDirectory::class));
        $this->assertSame('ready', $options['readiness']['state']);
        $this->assertSame(array_fill_keys(['operator', 'project', 'provider', 'metering', 'funding'], true), $options['readiness']['checks']);
        $this->assertSame($this->destination(), $options['readiness']['landing']);
        $this->assertSame('ready', $options['projects'][0]['readiness']['state']);
        $this->assertDatabaseCount('credit_entries', 0);
        $this->assertDatabaseCount('plan_accounts', 0);
        Http::assertNothingSent();
    }

    public function test_live_operator_project_provider_and_rate_changes_fail_closed_without_new_mfa_or_grants(): void
    {
        $this->configure();
        $user = $this->user();
        $this->actingAs($user);
        $onboarding = app(PublicChatOnboarding::class);
        $cases = [
            ['users', ['id' => $this->operator->id], ['account_status' => 'suspended']],
            ['users', ['id' => $this->operator->id], ['email_verified_at' => null]],
            ['users', ['id' => $this->operator->id], ['two_factor_secret' => null]],
            ['ai_projects', ['id' => $this->project], ['archived_at' => now()]],
            ['ai_projects', ['id' => $this->project], ['published_profile' => null]],
            ['ai_credentials', ['workspace_id' => $this->workspace], ['verified_at' => null]],
            ['ai_credentials', ['workspace_id' => $this->workspace], ['spending_enabled' => false]],
            ['ai_credentials', ['workspace_id' => $this->workspace], ['budget_used' => 1000000]],
            ['credit_policy_bindings', ['workspace_id' => $this->workspace], ['policy_id' => null]],
        ];
        foreach ($cases as [$table, $where, $change]) {
            $query = DB::connection('migrator')->table($table)->where($where);
            $original = (array) $query->first();
            $query->update($change);
            $status = $onboarding->status($user);
            $this->assertSame('service_unavailable', $status['state'], $table.':'.array_key_first($change));
            $this->assertSame('starter_unavailable', $status['reason']);
            $this->assertFalse($status['can_enroll']);
            $this->assertSame([], $status['models']);
            $this->assertSame('unavailable', $onboarding->publicOffer()['state']);
            try {
                $onboarding->enroll($user);
                $this->fail('Unavailable offer must not grant membership');
            } catch (ValidationException) {
                $this->assertNull($user->fresh()->public_chat_workspace_id);
            }
            $query->update(array_intersect_key($original, $change));
        }
        // Published rates are immutable; expiration is tested with the supported clock fixture.
        $this->travel(2)->days();
        $this->assertSame('service_unavailable', $onboarding->status($user)['state']);
        $this->assertSame('unavailable', $onboarding->publicOffer()['state']);
        $this->travelBack();
        $this->assertDatabaseMissing('tenant_memberships', ['user_id' => $user->id]);
        $this->assertDatabaseCount('credit_entries', 0);
        $this->assertDatabaseCount('plan_accounts', 0);
        Http::assertNothingSent();
    }

    public function test_reentry_uses_original_live_grant_after_offer_changes_and_never_allocates_again(): void
    {
        $this->configure();
        $user = $this->user();
        $this->actingAs($user);
        $onboarding = app(PublicChatOnboarding::class);
        $this->assertSame($this->destination(), $onboarding->enroll($user));
        $user->refresh();
        $diagnostic = app(TenantContext::class)->run($user->id, $this->tenant, function () use ($user) {
            return ['event' => DB::table('management_events')->where('type', 'public_chat.enrolled')->where('subject_user_id', $user->id)->count(),
                'role' => app(Participation::class)->role($this->workspace, $this->project),
                'project' => app(Scope::class)->table('ai_projects', $this->workspace)->where('id', $this->project)->count()];
        });
        $this->assertSame(['event' => 1, 'role' => 'member', 'project' => 1], $diagnostic);
        $this->assertSame($this->destination(), $onboarding->enroll($user));
        $this->asOperator();
        app(RegistrationPolicy::class)->configure('invitation', 3);
        $this->actingAs($user);
        $status = $onboarding->status($user);
        $this->assertSame('enrolled', $status['state']);
        $this->assertSame($this->destination(), $status['next_url']);
        $this->assertSame($this->destination(), $onboarding->enroll($user));
        app(TenantContext::class)->run($user->id, $this->tenant, function () use ($user) {
            $this->assertDatabaseCount('credit_entries', 1);
            $this->assertDatabaseCount('plan_accounts', 1);
            $this->assertDatabaseHas('plan_accounts', ['user_id' => $user->id, 'credit_balance' => 250]);
        });
        DB::connection('migrator')->table('project_participants')->where('user_id', $user->id)->update(['revoked_at' => now()]);
        $status = $onboarding->status($user);
        $this->assertSame('access_required', $status['state']);
        $this->assertSame('enrolled_access_revoked', $status['reason']);
        $this->assertNull($status['next_url']);
        try {
            $onboarding->enroll($user);
            $this->fail('Revoked enrollment must never be regranted by reentry');
        } catch (ValidationException) {
            app(TenantContext::class)->run($user->id, $this->tenant, fn () => $this->assertDatabaseCount('credit_entries', 1));
        }
        Http::assertNothingSent();
    }

    public function test_direct_configuration_requires_bounded_credits_and_the_authenticated_operator(): void
    {
        $this->meter();
        foreach ([null, 0, -1, 1000000001] as $credits) {
            try {
                app(PublicChatOnboarding::class)->configure($this->operator, 2, $this->tenant.'/'.$this->workspace.'/'.$this->project, $credits);
                $this->fail('Unbounded credit configuration accepted');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('starter_credits', $exception->errors());
            }
        }
        $other = $this->user();
        try {
            app(PublicChatOnboarding::class)->configure($other, 2, $this->tenant.'/'.$this->workspace.'/'.$this->project, 250);
            $this->fail('Caller must not configure an unrelated operator identity');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseHas('user_management_settings', ['id' => 1, 'version' => 2, 'public_chat_starter' => null]);
        $this->assertDatabaseCount('credit_entries', 0);
    }

    public function test_existing_plan_restriction_is_not_replaced_by_free_enrollment(): void
    {
        $this->configure();
        $user = $this->user();
        $plans = app(PlanFoundation::class);
        $restricted = $plans->savePlan(['name' => 'Explicit restricted manual plan', 'manual_paid' => true,
            'capabilities' => [...array_fill_keys(PlanFoundation::CAPABILITIES, true), 'chat' => false]]);
        $plans->assign($user->id, $restricted, 'installation', null, 'SYNTHETIC-explicit-plan');
        $this->actingAs($user);
        $status = app(PublicChatOnboarding::class)->status($user);
        $this->assertSame('access_required', $status['state']);
        $this->assertSame('plan_feature_unavailable', $status['reason']);
        try {
            app(PublicChatOnboarding::class)->enroll($user);
            $this->fail('An existing plan restriction must remain authoritative');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('tenant_memberships', ['user_id' => $user->id]);
            $this->assertDatabaseCount('credit_entries', 0);
            $this->assertDatabaseHas('plan_accounts', ['user_id' => $user->id, 'plan_id' => $restricted]);
        }
        Http::assertNothingSent();
    }

    public function test_generic_multimodel_enrollment_selects_second_model_and_settles_once_without_replay_funding(): void
    {
        Queue::fake();
        $this->configure();
        $second = 'SYNTHETIC-second-model';
        $settings = app(CreditSettings::class);
        $settings->publishRate(['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String(),
            'provider' => 'openai', 'api' => UsageNormalizer::api('openai'), 'model' => $second,
            'currency' => 'USD', 'input_ceiling' => 16000, 'service_tier' => 'standard', 'synthetic' => true,
            'source_reference' => 'Deterministic second-model fixture only', 'prices' => ['input' => '1', 'cached_input' => '0.5', 'output' => '2']]);
        app(TenantContext::class)->run($this->operator->id, $this->tenant, function () use ($second) {
            $models = array_map(fn ($id) => ['id' => $id, 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200], ['SYNTHETIC-metered-model', $second]);
            app(Credentials::class)->write($this->workspace, 'SYNTHETIC-no-provider-credential', $models, true, 'SYNTHETIC-metered-model');
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
            $profiles = app(Profiles::class);
            $project = app(Scope::class)->get('ai_projects', $this->workspace, $this->project);
            $configuration = $profiles->configuration(app(Scope::class)->get('ai_profiles', $this->workspace, $project->published_profile));
            $profile = $profiles->advanced($this->workspace, $this->project, [...$configuration,
                'models' => ['openai:SYNTHETIC-metered-model', 'openai:'.$second]]);
            $profiles->publish($this->workspace, $this->project, $profile);
        });
        $user = $this->user();
        $this->actingAs($user);
        $onboarding = app(PublicChatOnboarding::class);
        $status = $onboarding->status($user);
        $this->assertSame('ready', $status['state']);
        $this->assertSame([['provider' => 'openai', 'id' => 'SYNTHETIC-metered-model'], ['provider' => 'openai', 'id' => $second]], $status['models']);
        $this->assertSame($this->destination(), $onboarding->enroll($user));
        $user->refresh();
        $this->actingAs($user);
        $this->get($this->destination())->assertOk()->assertInertia(fn (Assert $page) => $page->component('ai/project')->has('models', 2));
        $provider = new class implements Provider
        {
            public int $calls = 0;

            /** @var list<string> */
            public array $models = [];

            public function execute(string $key, array $request, \Closure $emit, \Closure $cancelled): array
            {
                $this->calls++;
                $this->models[] = $request['model'];
                $emit('provider.accepted', ['response_id' => 'SYNTHETIC-second-model-response']);
                $emit('message.delta', ['text' => 'Synthetic first response from the selected second model.']);

                return ['outcome' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120,
                    'input_tokens_details' => ['cached_tokens' => 20], 'output_tokens_details' => ['reasoning_tokens' => 5]],
                    'calls' => [], 'continuation' => 'W10=', 'web_calls' => 0];
            }
        };
        $this->app->instance(Provider::class, $provider);
        $key = (string) Str::uuid();
        [$run, $conversation, $request] = app(TenantContext::class)->run($user->id, $this->tenant, function () use ($second, $key) {
            $conversation = app(Projects::class)->conversation($this->workspace, $this->project, 'Synthetic multimodel first conversation');
            $request = ['conversation_id' => $conversation, 'input' => 'Synthetic first message choosing the second configured model.',
                'model' => $second, 'provider' => 'openai', 'web_search' => false];
            $run = app(Gateway::class)->submit($this->workspace, $this->project, $request, $key)->id;
            $this->assertSame($run, app(Gateway::class)->submit($this->workspace, $this->project, $request, $key)->id);

            return [$run, $conversation, $request];
        });
        app(Runtime::class)->execute($user->id, $this->tenant, $this->workspace, $run);
        app(Runtime::class)->execute($user->id, $this->tenant, $this->workspace, $run);
        $this->assertSame(1, $provider->calls);
        $this->assertSame([$second], $provider->models);
        $this->assertSame($this->destination(), $onboarding->enroll($user));
        app(TenantContext::class)->run($user->id, $this->tenant, function () use ($user, $run, $conversation, $request, $key, $second) {
            $this->assertSame($run, app(Gateway::class)->submit($this->workspace, $this->project, $request, $key)->id);
            $record = app(Scope::class)->get('ai_runs', $this->workspace, $run);
            $this->assertSame('completed', $record->state, (string) $record->error_code);
            $this->assertSame('Synthetic first response from the selected second model.', $record->output);
            $snapshot = Scope::decode(Crypt::decryptString($record->snapshot));
            $this->assertSame($second, $snapshot['request']['model']);
            $this->assertDatabaseCount('ai_runs', 1);
            $this->assertSame(1, app(Scope::class)->table('ai_messages', $this->workspace)->where('conversation_id', $conversation)->where('role', 'assistant')->count());
            $this->assertDatabaseCount('credit_settlements', 1);
            $this->assertDatabaseCount('plan_accounts', 1);
            $this->assertDatabaseCount('credit_entries', 2);
            $this->assertSame(1, DB::table('credit_entries')->where('idempotency_key', 'public-chat:'.$user->id)->count());
            $this->assertSame(1, DB::table('credit_entries')->where('kind', 'provider_usage')->count());
            $this->assertDatabaseHas('plan_accounts', ['user_id' => $user->id, 'credit_balance' => 249, 'credit_reserved' => 0]);
        });
        Http::assertNothingSent();
    }

    public function test_registration_offer_props_are_sanitized_and_enrolled_get_redirects_to_original_landing(): void
    {
        $this->configure();
        auth()->logout();
        $this->get('/register')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/register')
            ->where('publicChatOffer', ['state' => 'ready', 'authentication' => ['email' => true, 'mfa' => true]])
            ->missing('publicChatOffer.tenant')->missing('publicChatOffer.workspace')->missing('publicChatOffer.project')
            ->missing('publicChatOffer.operator')->missing('publicChatOffer.models')->missing('publicChatOffer.credits'))
            ->assertDontSee('Private starter project name')->assertDontSee($this->tenant)->assertDontSee($this->workspace)->assertDontSee($this->project);
        $this->assertGuest();
        $user = $this->user();
        $this->actingAs($user);
        $this->post('/chat/onboarding')->assertRedirect($this->destination());
        $this->actingAs($user->fresh());
        $this->get('/chat/onboarding')->assertRedirect($this->destination());
        app(TenantContext::class)->run($user->id, $this->tenant, function () {
            $this->assertDatabaseCount('credit_entries', 1);
            $this->assertDatabaseCount('plan_accounts', 1);
        });
        Http::assertNothingSent();
    }
}
