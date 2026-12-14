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
use App\Platform\Credits\CreditEngine;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Identity\PaymentEvents;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Identity\ProfileFields;
use App\Platform\Identity\UserDirectory;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $member;

    private User $outsider;

    private string $tenant;

    private string $otherTenant;

    private string $workspace;

    private string $otherWorkspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        $this->admin = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->outsider = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->otherTenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        $this->otherWorkspace = (string) Str::uuid();
        foreach ([[$this->tenant, $this->workspace, $this->admin], [$this->otherTenant, $this->otherWorkspace, $this->outsider]] as [$t, $w, $u]) {
            DB::table('tenants')->insert(['id' => $t, 'name' => 'Synthetic tenant']);
            DB::table('tenant_memberships')->insert(['tenant_id' => $t, 'user_id' => $u->id, 'role' => 'admin']);
            DB::table('workspaces')->insert(['id' => $w, 'tenant_id' => $t, 'name' => 'Synthetic workspace']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $t, 'workspace_id' => $w, 'user_id' => $u->id]);
        }
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->member->id, 'role' => 'member']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->member->id, 'role' => 'admin']);
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function path(?string $w = null, ?string $t = null): string
    {
        return '/tenants/'.($t ?? $this->tenant).'/workspaces/'.($w ?? $this->workspace).'/administration/users';
    }

    private function within(callable $fn): mixed
    {
        return app(TenantContext::class)->run(auth()->id(), $this->tenant, $fn(...));
    }

    private function plan(array $change = []): string
    {
        return app(PlanFoundation::class)->savePlan(['name' => 'Synthetic plan', 'manual_paid' => true, 'capabilities' => [...array_fill_keys(PlanFoundation::CAPABILITIES, true), ...$change]]);
    }

    public function test_navigation_authority_does_not_grant_provider_access_to_delegated_admins(): void
    {
        $this->admin->forceFill(['two_factor_confirmed_at' => null])->save();
        $base = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
        $this->get($base)->assertOk()->assertInertia(fn (Assert $p) => $p->where('canAdminister', true));
        $this->get($base.'/integrations')->assertRedirect('/settings/security');
        $this->actingAs($this->member)->get($base)->assertOk()->assertInertia(fn (Assert $p) => $p->where('canAdminister', false)->where('canManageUsers', true));
        $this->getJson($base.'/integrations')->assertForbidden();
        $this->postJson($base.'/credentials/openai', ['key' => 'synthetic-not-a-real-provider-key', 'models' => [], 'spending_enabled' => false])->assertForbidden();
        $this->get('/operator')->assertForbidden();
        $this->assertDatabaseCount('ai_core_entitlements', 0);
        Http::assertNothingSent();
    }

    public function test_installation_directory_safe_fields_search_and_pagination(): void
    {
        $this->get('/operator/users?q='.urlencode($this->member->email))->assertOk()->assertInertia(fn (Assert $p) => $p->component('management/users')->where('directory.total', 1)->where('directory.items.0.id', $this->member->id)->missing('directory.items.0.password')->missing('directory.items.0.two_factor_secret'));
        $this->get('/operator/users/'.$this->member->id)->assertOk()->assertInertia(fn (Assert $p) => $p->where('detail.user.id', $this->member->id)->has('detail.memberships', 1)->missing('detail.user.password'));
        for ($i = 0; $i < 20; $i++) {
            User::factory()->create();
        }
        $this->get('/operator/users?page=2')->assertOk()->assertInertia(fn (Assert $p) => $p->where('directory.total', 23)->has('directory.items', 3));
    }

    public function test_workspace_admin_is_scoped_and_cannot_use_installation_routes(): void
    {
        $this->actingAs($this->member);
        $this->get($this->path())->assertOk()->assertInertia(fn (Assert $p) => $p->where('directory.total', 2)->missing('directory.items.0.password'));
        $this->getJson($this->path().'?role=installation_admin')->assertUnprocessable();
        $this->get($this->path().'/'.$this->outsider->id)->assertNotFound();
        $this->get($this->path($this->otherWorkspace, $this->otherTenant))->assertForbidden();
        $this->get($this->path($this->otherWorkspace))->assertNotFound();
        foreach (['/operator/users', '/operator/plans', '/operator/user-policy', '/operator/authentication'] as $path) {
            $this->get($path)->assertForbidden();
        }
        $this->putJson('/operator/users/'.$this->outsider->id.'/status', [])->assertForbidden();
        $this->postJson('/operator/users/'.$this->member->id.'/entitlement', [])->assertForbidden();
    }

    public function test_ordinary_members_cannot_manage_users_or_profile_fields(): void
    {
        $this->within(fn () => DB::table('workspace_memberships')->where('user_id', $this->member->id)->update(['role' => 'member']));
        $this->actingAs($this->member);
        $this->getJson($this->path())->assertForbidden();
        $this->putJson($this->path().'/'.$this->admin->id.'/access', ['role' => 'admin', 'access_status' => 'active'])->assertForbidden();
        $this->postJson('/operator/profile-fields', [])->assertForbidden();
    }

    public function test_mfa_and_recent_authentication_are_not_bypassed(): void
    {
        $this->admin->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->get('/operator/users')->assertRedirect('/settings/security');
        $this->admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->withSession(['auth.password_confirmed_at' => 0])->get('/operator/plans')->assertRedirect('/user/confirm-password');
    }

    public function test_scoped_role_and_suspension_changes_preserve_records(): void
    {
        $this->putJson($this->path().'/'.$this->member->id.'/access', ['role' => 'member', 'access_status' => 'suspended'])->assertRedirect();
        $this->actingAs($this->member)->getJson($this->path())->assertNotFound();
        $this->assertDatabaseHas('users', ['id' => $this->member->id, 'account_status' => 'active']);
        $this->actingAs($this->admin)->putJson($this->path().'/'.$this->member->id.'/access', ['role' => 'admin', 'access_status' => 'active'])->assertRedirect();
        $this->actingAs($this->member)->get($this->path())->assertOk();
    }

    public function test_account_suspension_invalidates_access_but_preserves_mfa_and_identity(): void
    {
        DB::table('connected_identities')->insert(['user_id' => $this->member->id, 'provider' => 'github', 'subject' => 'synthetic-stable-id', 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson('/operator/users/'.$this->member->id.'/status', ['account_status' => 'suspended', 'is_operator' => false, 'management_version' => 1, 'reason' => 'Synthetic suspension'])->assertRedirect();
        $this->actingAs($this->member->fresh())->getJson('/dashboard')->assertForbidden();
        $this->assertGuest();
        $this->assertDatabaseHas('connected_identities', ['user_id' => $this->member->id, 'subject' => 'synthetic-stable-id']);
        $this->post('/login', ['email' => $this->member->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])->putJson('/operator/users/'.$this->member->id.'/status', ['account_status' => 'active', 'is_operator' => false, 'management_version' => 2, 'reason' => 'Synthetic reactivation'])->assertRedirect();
        $this->actingAs($this->member->fresh())->get('/dashboard')->assertOk();
    }

    public function test_suspended_user_cannot_finish_pending_mfa_or_enter_a_tenant_job(): void
    {
        $this->member->forceFill(['account_status' => 'suspended'])->save();
        auth()->logout();
        $this->withSession(['login.id' => $this->member->id])->get('/two-factor-challenge')->assertRedirect('/login');
        $this->assertNull(session('login.id'));
        $this->expectException(HttpException::class);
        app(TenantContext::class)->run($this->member->id, $this->tenant, fn () => null);
    }

    public function test_last_confirmed_installation_admin_cannot_be_suspended_demoted_or_deleted(): void
    {
        $this->member->forceFill(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'email_verified_at' => null])->save();
        foreach ([['suspended', true], ['active', false]] as [$status, $role]) {
            $this->putJson('/operator/users/'.$this->admin->id.'/status', ['account_status' => $status, 'is_operator' => $role, 'management_version' => 1, 'reason' => 'Synthetic last admin check'])->assertUnprocessable()->assertJsonValidationErrors('account_status');
        }
        $this->deleteJson('/settings/profile', ['password' => 'password'])->assertUnprocessable();
        $this->assertAuthenticatedAs($this->admin);
        $this->assertDatabaseHas('users', ['id' => $this->admin->id, 'account_status' => 'active', 'is_operator' => true]);
    }

    public function test_second_confirmed_admin_allows_deliberate_demotion_and_stale_writes_fail(): void
    {
        $this->member->forceFill(['is_operator' => true, 'two_factor_confirmed_at' => now()])->save();
        $data = ['account_status' => 'active', 'is_operator' => false, 'management_version' => 1, 'reason' => 'Synthetic deliberate demotion'];
        $this->putJson('/operator/users/'.$this->member->id.'/status', $data)->assertRedirect();
        $this->putJson('/operator/users/'.$this->member->id.'/status', $data)->assertConflict();
        $this->assertDatabaseHas('management_events', ['subject_user_id' => $this->member->id, 'type' => 'account.status_changed']);
    }

    public function test_registration_defaults_to_invitation_and_cannot_self_assign_privileges(): void
    {
        auth()->logout();
        $this->get('/register')->assertNotFound();
        $this->postJson('/register', ['email' => 'blocked@example.test'])->assertNotFound();
        $this->assertSame(3, User::count());
    }

    public function test_approval_registration_stays_pending_without_membership_or_authenticated_session(): void
    {
        DB::table('user_management_settings')->where('id', 1)->update(['registration_policy' => 'approval']);
        auth()->logout();
        $this->get('/register')->assertOk();
        $this->post('/register', ['name' => 'Synthetic approval', 'email' => 'approval@example.test', 'password' => 'long-test-password', 'password_confirmation' => 'long-test-password', 'language' => 'en', 'is_operator' => true])->assertRedirect('/login');
        $this->assertGuest();
        $u = User::where('email', 'approval@example.test')->firstOrFail();
        $this->assertFalse($u->is_operator);
        $this->assertSame('pending', $u->account_status);
        $this->assertNull($u->email_verified_at);
        $this->assertSame(0, DB::table('tenant_memberships')->where('user_id', $u->id)->count());
    }

    public function test_verified_public_registration_requires_email_and_grants_no_workspace(): void
    {
        DB::table('user_management_settings')->where('id', 1)->update(['registration_policy' => 'verified']);
        auth()->logout();
        $this->post('/register', ['name' => 'Synthetic verified', 'email' => 'verified@example.test', 'password' => 'long-test-password', 'password_confirmation' => 'long-test-password', 'language' => 'pt_BR'])->assertRedirect('/email/verify');
        $this->get('/dashboard')->assertRedirect('/email/verify');
        $this->assertDatabaseHas('users', ['email' => 'verified@example.test', 'account_status' => 'active', 'email_verified_at' => null, 'is_operator' => false]);
    }

    public function test_verified_user_without_workspace_gets_a_chat_access_explanation(): void
    {
        $new = User::factory()->create();
        $this->actingAs($new)->get('/chat')->assertRedirect('/chat/onboarding');
        $this->get('/chat/onboarding')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/chat-onboarding')->where('state', 'access_required'));
        $this->postJson('/chat/onboarding')->assertUnprocessable();
        $this->assertDatabaseCount('credit_entries', 0);
    }

    public function test_public_chat_enrollment_requires_email_mfa_and_metering_and_grants_one_scoped_allowance(): void
    {
        Queue::fake();
        $this->admin->forceFill(['two_factor_secret' => Crypt::encryptString('synthetic-admin-secret')])->save();
        $this->putJson('/operator/user-policy', ['version' => 1, 'registration_policy' => 'verified'])->assertRedirect();
        [$project, $private] = $this->within(function () {
            $project = app(Profiles::class)->create($this->workspace, 'Fictional bSeller starter', 'writing');
            app(Credentials::class)->write($this->workspace, 'synthetic-key', [['id' => 'configured-credit-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, null, 'openai');
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);

            return [$project, app(Profiles::class)->create($this->workspace, 'Existing private project', 'writing')];
        });
        $setup = ['version' => 2, 'starter_project' => $this->tenant.'/'.$this->workspace.'/'.$project, 'starter_credits' => 250];
        $estimate = ['project' => $setup['starter_project'], 'credits' => 100, 'input_tokens' => 1000, 'output_tokens' => 150, 'cached_tokens' => 0,
            'web_calls' => 0, 'conversations' => 3, 'messages_per_conversation' => 6, 'monthly_signups' => 1000];
        $estimatePath = '/operator/credit-economics/free-estimate';
        $this->postJson($estimatePath, $estimate)->assertOk()->assertJsonPath('models.0.warning', 'credit_policy_not_bound')->assertJsonPath('exposure', null);
        $this->postJson($estimatePath, [...$estimate, 'cached_tokens' => 1001])->assertJsonValidationErrors('cached_tokens');
        $this->assertDatabaseCount('credit_entries', 0);
        $this->putJson('/operator/user-policy/public-chat', $setup)->assertUnprocessable()->assertJsonValidationErrors('starter_project');
        $dates = ['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String()];
        $credit = app(CreditSettings::class);
        $credit->publishRate([...$dates, 'provider' => 'openai', 'api' => UsageNormalizer::api('openai'), 'model' => 'configured-credit-model', 'currency' => 'USD', 'input_ceiling' => 16000, 'service_tier' => 'standard', 'synthetic' => true, 'source_reference' => 'Synthetic fixture only', 'prices' => ['input' => '1', 'cached_input' => '0.5', 'output' => '2']]);
        $policy = $credit->publishPolicy([...$dates, 'name' => 'Starter fixture', 'kind' => 'byok', 'debit_enabled' => true, 'authorized' => true, 'currency' => 'USD', 'rounding' => 'ceil', 'credit_value' => '0.01', 'max_credits_per_attempt' => 250, 'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => []]);
        $this->within(fn () => $credit->bind($this->workspace, $policy, 0));
        $this->postJson($estimatePath, $estimate)->assertOk()->assertJsonPath('models.0.credits_per_message', 1)
            ->assertJsonPath('models.0.credit_reference', '1.000000000')
            ->assertJsonPath('models.0.provider_per_message', '0.001300000')
            ->assertJsonPath('models.0.estimated_messages', 100)
            ->assertJsonPath('recommendation', 18)
            ->assertJsonPath('exposure.cohorts.0.provider_cost', '2.340000000')
            ->assertJsonPath('exposure.cohorts.1.provider_cost', '23.400000000')
            ->assertJsonPath('exposure.cohorts.2.provider_cost', '234.000000000');
        $this->postJson($estimatePath, [...$estimate, 'max_subsidy' => '0.01'])->assertOk()->assertJsonPath('recommendation', 7);
        $draft = [...$dates, 'provider' => 'openai', 'api' => UsageNormalizer::api('openai'), 'model' => 'configured-credit-model',
            'currency' => 'USD', 'input_ceiling' => 16000, 'service_tier' => 'standard', 'prices' => ['input' => '2', 'cached_input' => '1', 'output' => '4']];
        $this->postJson($estimatePath, [...$estimate, 'draft' => [...$draft, 'policy_id' => $policy]])->assertOk()
            ->assertJsonPath('models.0.draft', true)->assertJsonPath('models.0.provider_per_message', '0.002600000')
            ->assertJsonPath('models.0.rate_version', null);
        $guided = '/operator/credit-economics/guided-rate';
        $this->postJson($guided, [...$draft, 'project' => $estimate['project']])->assertJsonValidationErrors(['source_verified', 'confirm_publication']);
        $this->postJson($guided, [...$draft, 'project' => $estimate['project'], 'source_verified' => true, 'confirm_publication' => true,
            'prices' => ['input' => '1', 'output' => '2']])->assertJsonValidationErrors('prices.cached_input');
        $this->postJson($guided, [...$draft, 'project' => $estimate['project'], 'source_verified' => true, 'confirm_publication' => true,
            'model' => 'unauthorized-model'])->assertUnprocessable();
        $this->assertDatabaseCount('credit_entries', 0);
        $this->assertDatabaseCount('credit_executions', 0);
        $this->assertDatabaseCount('credit_rate_cards', 1);
        $this->assertDatabaseCount('credit_pricing_policies', 1);
        $this->postJson($guided, [...$draft, 'project' => $estimate['project'], 'source_verified' => true, 'confirm_publication' => true,
            'effective_from' => $dates['effective_until'], 'effective_until' => now()->addDays(2)->toIso8601String()])->assertRedirect('/operator/credit-economics');
        $this->assertDatabaseHas('credit_rate_cards', ['model' => 'configured-credit-model', 'synthetic' => false,
            'created_by' => $this->admin->id, 'source_reference' => 'https://developers.openai.com/api/docs/pricing']);
        $this->assertDatabaseCount('credit_rate_cards', 2);
        $this->assertDatabaseCount('credit_entries', 0);
        $this->putJson('/operator/user-policy/public-chat', $setup)->assertRedirect();

        $alreadyAffiliated = User::factory()->create(['public_chat_eligible' => true, 'two_factor_confirmed_at' => now(), 'two_factor_secret' => Crypt::encryptString('synthetic-existing-secret')]);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $alreadyAffiliated->id, 'role' => 'member']);
        $this->actingAs($alreadyAffiliated)->postJson('/chat/onboarding')->assertUnprocessable();
        $this->assertNull($alreadyAffiliated->fresh()->public_chat_workspace_id);
        $this->within(function () use ($alreadyAffiliated) {
            $this->assertDatabaseMissing('workspace_memberships', ['user_id' => $alreadyAffiliated->id]);
        });

        auth()->logout();
        $this->post('/register', ['name' => 'Synthetic free user', 'email' => 'free@example.test', 'password' => 'long-test-password', 'password_confirmation' => 'long-test-password', 'language' => 'pt_BR'])->assertRedirect('/email/verify');
        $this->post('/chat/onboarding')->assertRedirect('/email/verify');
        $new = User::where('email', 'free@example.test')->firstOrFail();
        $this->assertDatabaseMissing('workspace_memberships', ['user_id' => $new->id]);
        $verification = URL::temporarySignedRoute('verification.verify', now()->addMinute(), ['id' => $new->id, 'hash' => sha1($new->email)]);
        $this->get($verification)->assertRedirect();
        $new->refresh();
        $this->assertTrue($new->hasVerifiedEmail());
        $this->actingAs($new)->get('/chat')->assertRedirect('/chat/onboarding');
        $this->get('/dashboard')->assertRedirect('/chat/onboarding');
        $this->get('/chat/onboarding')->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'mfa_required'));
        $this->postJson('/chat/onboarding')->assertUnprocessable();
        $new->forceFill(['two_factor_secret' => Crypt::encryptString('synthetic-free-secret'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($new);
        $base = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
        $this->post('/chat/onboarding')->assertRedirect($base.'/projects/'.$project);
        $this->post('/chat/onboarding')->assertRedirect($base.'/projects/'.$project);
        $this->get($base.'/projects/'.$project)->assertOk()->assertInertia(fn (Assert $page) => $page->component('ai/project')->has('models', 1));
        $this->get($base.'/projects/'.$private)->assertNotFound();

        app(TenantContext::class)->run($new->id, $this->tenant, function () use ($new) {
            $this->assertDatabaseHas('workspace_memberships', ['workspace_id' => $this->workspace, 'user_id' => $new->id, 'role' => 'member', 'access_scope' => 'project']);
            $this->assertDatabaseHas('plan_accounts', ['workspace_id' => $this->workspace, 'user_id' => $new->id, 'credit_balance' => 250]);
            $this->assertDatabaseCount('credit_entries', 1);
            $this->assertDatabaseCount('ai_usage', 0);
        });
        $provider = new class implements Provider
        {
            public int $calls = 0;

            public function execute(string $key, array $request, \Closure $emit, \Closure $cancelled): array
            {
                $this->calls++;
                $emit('provider.accepted', ['response_id' => 'synthetic-first-chat']);
                $emit('message.delta', ['text' => 'Synthetic first answer.']);

                return ['outcome' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120, 'input_tokens_details' => ['cached_tokens' => 20], 'output_tokens_details' => ['reasoning_tokens' => 5]], 'calls' => [], 'continuation' => 'W10=', 'web_calls' => 0];
            }
        };
        $this->app->instance(Provider::class, $provider);
        $run = app(TenantContext::class)->run($new->id, $this->tenant, function () use ($project) {
            $conversation = app(Projects::class)->conversation($this->workspace, $project, 'Synthetic first chat');

            return app(Gateway::class)->submit($this->workspace, $project, ['conversation_id' => $conversation, 'input' => 'Synthetic first chat', 'model' => 'configured-credit-model', 'provider' => 'openai', 'web_search' => false], (string) Str::uuid())->id;
        });
        app(Runtime::class)->execute($new->id, $this->tenant, $this->workspace, $run);
        app(Runtime::class)->execute($new->id, $this->tenant, $this->workspace, $run);
        $this->assertSame(1, $provider->calls);
        app(TenantContext::class)->run($new->id, $this->tenant, function () use ($run) {
            $record = app(Scope::class)->get('ai_runs', $this->workspace, $run);
            $this->assertSame('completed', $record->state, (string) $record->error_code);
            $this->assertDatabaseCount('credit_settlements', 1);
            $this->assertDatabaseHas('credit_entries', ['kind' => 'provider_usage', 'balance_after' => 249]);
        });

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->within(fn () => $credit->bind($this->workspace, null, 1));
        $this->actingAs($new);
        try {
            app(TenantContext::class)->run($new->id, $this->tenant, fn () => app(CreditEngine::class)->freeze($this->workspace, 'openai', UsageNormalizer::api('openai'), 'configured-credit-model'));
            $this->fail('A Free starter must not bypass metered credits if the operator removes the policy.');
        } catch (HttpException $e) {
            $this->assertSame('public_chat_credit_policy_required', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_operator_plan_form_limits_scope_and_explains_missing_membership(): void
    {
        $new = User::factory()->create();
        $url = '/operator/users/'.$new->id;
        $plan = $this->plan();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('entitlementWorkspaces', 0));
        $scoped = ['action' => 'assign', 'scope' => 'workspace', 'tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'plan_id' => $plan, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($url.'/entitlement', $scoped)->assertUnprocessable()->assertJsonValidationErrors('workspace_id');
        $this->postJson($url.'/entitlement', [...$scoped, 'scope' => 'installation'])->assertRedirect();
        $this->assertDatabaseHas('plan_accounts', ['user_id' => $new->id, 'scope_key' => 'installation', 'plan_id' => $plan]);
        $this->assertDatabaseMissing('workspace_memberships', ['user_id' => $new->id]);
    }

    public function test_personal_profile_fields_validation_visibility_and_privilege_rejection(): void
    {
        $fields = app(ProfileFields::class);
        foreach ([['department', 'workspace'], ['private_note', 'admin'], ['nickname', 'self']] as [$key, $visibility]) {
            $fields->configure(['key' => $key, 'label' => $key, 'type' => 'text', 'required' => $key === 'department', 'visibility' => $visibility, 'active' => true]);
        }
        $this->actingAs($this->member);
        $this->patchJson('/settings/profile', ['name' => 'Changed', 'email' => $this->member->email, 'country' => 'BR', 'phone' => '+55 11 1234', 'language' => 'en', 'custom' => ['department' => 'Engineering', 'nickname' => 'Example'], 'is_operator' => true, 'account_status' => 'suspended'])->assertRedirect();
        $this->assertFalse($this->member->fresh()->is_operator);
        $this->assertSame('active', $this->member->fresh()->account_status);
        $this->assertDatabaseHas('users', ['id' => $this->member->id, 'country' => 'BR', 'language' => 'en']);
        $this->get('/settings/profile')->assertInertia(fn (Assert $p) => $p->has('custom.definitions', 2)->missing('auth.user.phone'));
        $this->patchJson('/settings/profile', ['name' => 'Bad', 'email' => $this->member->email, 'custom' => ['private_note' => 'forbidden']])->assertUnprocessable();
        $this->patchJson('/settings/profile', ['name' => 'Bad', 'email' => $this->member->email, 'custom' => []])->assertUnprocessable();
        $this->get($this->path().'/'.$this->member->id)->assertInertia(fn (Assert $p) => $p->has('detail.custom.definitions', 1)->missing('detail.user.phone'));
        $this->assertStringNotContainsString('Engineering', DB::table('management_events')->where('type', 'profile.updated')->value('data'));
    }

    public function test_profile_field_type_and_stale_definition_edits_are_rejected(): void
    {
        $d = ['key' => 'opt_in', 'label' => 'Opt in', 'type' => 'boolean', 'required' => false, 'visibility' => 'self', 'active' => true];
        $this->postJson('/operator/profile-fields', $d)->assertRedirect();
        $this->postJson('/operator/profile-fields', [...$d, 'version' => 1, 'type' => 'text'])->assertUnprocessable();
        $this->postJson('/operator/profile-fields', [...$d, 'version' => 9])->assertConflict();
        $this->actingAs($this->member)->patchJson('/settings/profile', ['name' => $this->member->name, 'email' => $this->member->email, 'custom' => ['opt_in' => '0']])->assertRedirect();
        $this->assertSame(false, json_decode(DB::table('user_profile_values')->where('user_id', $this->member->id)->value('value'), true));
    }

    public function test_manual_plan_assignment_is_frozen_scoped_and_not_a_payment(): void
    {
        $p = app(PlanFoundation::class);
        $id = $this->plan(['chat' => false]);
        $key = (string) Str::uuid();
        $this->within(function () use ($p, $id, $key) {
            $p->assign($this->member->id, $id, 'workspace', $this->workspace, $key);
            $p->assign($this->member->id, $id, 'workspace', $this->workspace, $key);
            $summary = $p->summary($this->member->id, $this->workspace);
            $this->assertFalse($summary['capabilities']['chat']);
            $this->assertFalse($summary['accounts'][0]['plan']['payment_received']);
            $this->assertSame(1, DB::table('plan_accounts')->count());
        });
        $p->savePlan(['id' => $id, 'version' => 1, 'name' => 'New catalog version', 'manual_paid' => true, 'capabilities' => array_fill_keys(PlanFoundation::CAPABILITIES, true)]);
        $this->within(fn () => $this->assertFalse($p->summary($this->member->id, $this->workspace)['capabilities']['chat']));
        $this->actingAs($this->member);
        $this->expectException(HttpException::class);
        $this->within(fn () => $p->assertAllowed($this->workspace, 'chat'));
    }

    public function test_manual_credits_are_idempotent_append_only_and_cannot_be_overspent(): void
    {
        $p = app(PlanFoundation::class);
        $key = (string) Str::uuid();
        $a = $p->adjust($this->member->id, 25, 'Synthetic allocation', 'installation', null, $key);
        $b = $p->adjust($this->member->id, 25, 'Synthetic allocation', 'installation', null, $key);
        $this->assertSame($a, $b);
        $p->adjust($this->member->id, -5, 'Synthetic adjustment', 'installation', null, (string) Str::uuid());
        $this->assertSame(20, (int) DB::table('plan_accounts')->where('user_id', $this->member->id)->value('credit_balance'));
        $this->assertSame(2, DB::table('credit_entries')->count());
        $this->assertSame(0, DB::table('ai_usage')->count());
        $this->assertSame(0, DB::table('ai_holds')->count());
        $this->expectException(QueryException::class);
        DB::table('credit_entries')->where('id', $a['id'])->update(['delta' => 999]);
    }

    public function test_credit_conflicts_negative_balances_and_foreign_scopes_are_rejected(): void
    {
        $payload = ['action' => 'credit', 'scope' => 'installation', 'delta' => 10, 'reason' => 'Synthetic allocation', 'idempotency_key' => (string) Str::uuid()];
        $url = '/operator/users/'.$this->member->id.'/entitlement';
        $this->postJson($url, $payload)->assertRedirect();
        $this->postJson($url, [...$payload, 'delta' => 11])->assertConflict();
        $this->postJson($url, [...$payload, 'delta' => -11, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'scope' => 'workspace', 'tenant_id' => $this->otherTenant, 'workspace_id' => $this->otherWorkspace, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->postJson($url, [...$payload, 'scope' => 'workspace', 'tenant_id' => $this->tenant, 'workspace_id' => $this->otherWorkspace, 'idempotency_key' => (string) Str::uuid()])->assertNotFound();
    }

    public function test_event_and_payment_contracts_deduplicate_without_financial_side_effects(): void
    {
        $id = ManagementEvents::record('profile.updated', $this->member->id, ['fields' => ['name']], key: 'synthetic-event');
        $this->assertSame($id, ManagementEvents::record('profile.updated', $this->member->id, ['fields' => ['name']], key: 'synthetic-event'));
        $event = ['schema_version' => 1, 'provider' => 'synthetic', 'external_id' => 'receipt-1', 'type' => 'payment.reported', 'user_id' => $this->member->id, 'scope' => 'installation', 'amount_minor' => 1000, 'currency' => 'BRL'];
        $payments = app(PaymentEvents::class);
        $receipt = $payments->record($event);
        $this->assertSame($receipt, $payments->record($event));
        $this->assertSame(1, DB::table('foundation_payment_events')->count());
        $this->assertSame(0, DB::table('plan_accounts')->count());
        $this->assertSame(0, DB::table('credit_entries')->count());
        $this->expectException(HttpException::class);
        $payments->record([...$event, 'amount_minor' => 9000]);
    }

    public function test_scoped_credit_rows_are_hidden_without_context_and_from_other_tenants(): void
    {
        $this->within(fn () => app(PlanFoundation::class)->adjust($this->member->id, 10, 'Scoped synthetic allocation', 'workspace', $this->workspace, (string) Str::uuid()));
        $this->assertSame(0, DB::table('plan_accounts')->count());
        $this->assertSame(0, DB::table('credit_entries')->count());
        app(TenantContext::class)->run($this->outsider->id, $this->otherTenant, function () {
            $this->assertSame(0, DB::table('plan_accounts')->count());
            $this->assertSame(0, DB::table('credit_entries')->count());
        });
        $this->within(fn () => $this->assertSame(1, DB::table('credit_entries')->count()));
    }

    public function test_last_sign_in_and_events_do_not_expose_password_or_collect_location(): void
    {
        auth()->logout();
        $this->post('/login', ['email' => $this->member->email, 'password' => 'password'])->assertRedirect();
        $this->assertNotNull($this->member->fresh()->last_login_at);
        $event = DB::table('management_events')->where('type', 'user.signed_in')->where('subject_user_id', $this->member->id)->firstOrFail();
        $this->assertSame([], json_decode($event->data, true));
        $this->assertNull($this->member->fresh()->country);
        $this->assertTrue(Hash::check('password', $this->member->fresh()->password));
    }

    public function test_plan_assignment_http_ignores_inapplicable_credit_inputs(): void
    {
        $id = $this->plan();
        $this->postJson('/operator/users/'.$this->member->id.'/entitlement', ['action' => 'assign', 'scope' => 'installation', 'plan_id' => $id, 'delta' => '0', 'reason' => '', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame(0, DB::table('credit_entries')->count());
        $this->assertDatabaseHas('plan_accounts', ['user_id' => $this->member->id, 'plan_id' => $id, 'credit_balance' => 0]);
    }

    public function test_concurrent_identical_credit_commands_only_grant_once(): void
    {
        $key = (string) Str::uuid();
        DB::purge('pgsql');
        DB::purge('migrator');
        $pids = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    app(PlanFoundation::class)->adjust($this->member->id, 25, 'Concurrent synthetic grant', 'installation', null, $key);
                    exit(0);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            $pids[] = $pid;
        }
        $results = [];
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $results[] = pcntl_wexitstatus($status);
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->assertSame([0, 0], $results);
        $this->assertSame(25, (int) DB::table('plan_accounts')->where('user_id', $this->member->id)->value('credit_balance'));
        $this->assertSame(1, DB::table('credit_entries')->count());
    }

    public function test_concurrent_admin_demotions_preserve_one_confirmed_admin(): void
    {
        $this->member->forceFill(['is_operator' => true, 'two_factor_confirmed_at' => now()])->save();
        DB::purge('pgsql');
        DB::purge('migrator');
        $pids = [];
        foreach ([$this->admin->id, $this->member->id] as $target) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    app(UserDirectory::class)->changeAccount($target, ['account_status' => 'active', 'is_operator' => false, 'management_version' => 1, 'reason' => 'Concurrent synthetic demotion']);
                    exit(0);
                } catch (ValidationException) {
                    exit(2);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            $pids[] = $pid;
        }
        $results = [];
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $results[] = pcntl_wexitstatus($status);
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        sort($results);
        $this->assertSame([0, 2], $results);
        $this->assertSame(1, User::where('is_operator', true)->where('account_status', 'active')->whereNotNull('two_factor_confirmed_at')->count());
    }

    public function test_community_entitlements_work_in_verified_member_jobs_without_browser_auth(): void
    {
        auth()->logout();
        app(TenantContext::class)->run($this->member->id, $this->tenant, function () {
            app(PlanFoundation::class)->assertAllowed($this->workspace, 'chat');
            $this->assertTrue(app(PlanFoundation::class)->summary($this->member->id, $this->workspace)['capabilities']['documents']);
        });
    }

    public function test_management_event_rejects_an_unverified_scope(): void
    {
        $this->expectException(HttpException::class);
        $this->within(fn () => ManagementEvents::record('profile.updated', $this->member->id, [], $this->otherTenant, $this->otherWorkspace));
    }

    public function test_html_form_versions_and_boolean_policy_values_persist(): void
    {
        $id = $this->plan();
        $this->post('/operator/plans', ['id' => $id, 'version' => '1', 'name' => 'Edited from HTML', 'manual_paid' => '0', 'capabilities' => array_fill_keys(PlanFoundation::CAPABILITIES, '0')])->assertRedirect();
        $row = DB::table('foundation_plans')->where('id', $id)->firstOrFail();
        $this->assertSame(2, $row->version);
        $this->assertSame(false, json_decode($row->capabilities, true)['chat']);
        $field = ['key' => 'synthetic_field', 'label' => 'Before', 'type' => 'text', 'required' => '0', 'visibility' => 'self', 'active' => '1'];
        $this->post('/operator/profile-fields', $field)->assertRedirect();
        $this->post('/operator/profile-fields', [...$field, 'version' => '1', 'label' => 'After'])->assertRedirect();
        $this->assertDatabaseHas('profile_fields', ['key' => 'synthetic_field', 'label' => 'After', 'version' => 2]);
    }
}
