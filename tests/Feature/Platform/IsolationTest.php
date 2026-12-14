<?php

namespace Tests\Feature\Platform;

use App\Jobs\CountWorkspaceRecords;
use App\Models\User;
use App\Platform\Identity\Invitations;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\WorkspaceAccess;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class IsolationTest extends TestCase
{
    use DatabaseMigrations;

    private User $alice;

    private User $bob;

    private string $tenantA;

    private string $tenantB;

    private string $workspaceA;

    private string $workspaceB;

    private string $recordB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->alice = User::factory()->create();
        $this->bob = User::factory()->create();
        $this->tenantA = (string) Str::uuid();
        $this->tenantB = (string) Str::uuid();
        $this->workspaceA = (string) Str::uuid();
        $this->workspaceB = (string) Str::uuid();
        $this->recordB = (string) Str::uuid();
        foreach ([[$this->alice, $this->tenantA, $this->workspaceA], [$this->bob, $this->tenantB, $this->workspaceB]] as [$user, $tenant, $workspace]) {
            DB::table('tenants')->insert(['id' => $tenant, 'name' => $tenant]);
            DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role' => 'admin']);
            DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => $workspace]);
            DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $user->id]);
        }
        DB::table('workspace_records')->insert(['id' => $this->recordB, 'tenant_id' => $this->tenantB, 'workspace_id' => $this->workspaceB, 'kind' => 'conversation', 'title' => 'Private Bob']);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    public function test_runtime_role_and_missing_context_enforce_rls(): void
    {
        $role = DB::selectOne('select current_user, rolsuper, rolbypassrls from pg_roles where rolname = current_user');
        $this->assertSame('platform_runtime', $role->current_user);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
        $this->assertSame(0, DB::table('workspace_records')->count());
        $this->assertSame(0, DB::table('workspaces')->count());
        $this->expectException(HttpException::class);
        app(WorkspaceAccess::class)->records($this->workspaceA);
    }

    public function test_cross_tenant_web_api_search_export_objects_and_events_are_denied(): void
    {
        $this->actingAs($this->alice);
        foreach (['', '/search?q=Private', '/export', '/events', '/records/'.$this->recordB, '/objects/'.$this->recordB] as $suffix) {
            $this->getJson('/tenants/'.$this->tenantB.'/workspaces/'.$this->workspaceB.$suffix)->assertForbidden();
            $this->getJson('/tenants/'.$this->tenantA.'/workspaces/'.$this->workspaceB.$suffix)->assertNotFound();
        }
        $this->getJson('/tenants/'.$this->tenantA.'/workspaces/'.$this->workspaceA.'/search?q=Private')->assertExactJson([]);
    }

    public function test_context_is_cleared_after_success_and_failure_on_reused_connection(): void
    {
        $context = app(TenantContext::class);
        $context->run($this->bob->id, $this->tenantB, function () {
            $this->assertSame(1, DB::table('workspace_records')->count());
        });
        $this->assertSame(0, DB::table('workspace_records')->count());
        try {
            $context->run($this->bob->id, $this->tenantB, fn () => throw new \RuntimeException('fixture'));
        } catch (\RuntimeException) {
        }
        $context->run($this->alice->id, $this->tenantA, function () {
            $this->assertSame(0, DB::table('workspace_records')->count());
        });
        $this->assertSame(0, DB::table('workspace_records')->count());
    }

    public function test_revocation_removes_access_including_cached_paths_and_jobs(): void
    {
        $context = app(TenantContext::class);
        $access = app(WorkspaceAccess::class);
        $context->run($this->alice->id, $this->tenantA, fn () => $access->cachedCount($this->workspaceA));
        DB::connection('migrator')->table('tenant_memberships')->where('user_id', $this->alice->id)->delete();
        $this->actingAs($this->alice)->getJson('/tenants/'.$this->tenantA.'/workspaces/'.$this->workspaceA.'/events')->assertForbidden();
        $this->expectException(HttpException::class);
        (new CountWorkspaceRecords($this->alice->id, $this->tenantA, $this->workspaceA))->handle($context, $access);
    }

    public function test_jobs_and_infrastructure_paths_remain_scoped(): void
    {
        $context = app(TenantContext::class);
        $access = app(WorkspaceAccess::class);
        (new CountWorkspaceRecords($this->alice->id, $this->tenantA, $this->workspaceA))->handle($context, $access);
        $context->run($this->alice->id, $this->tenantA, function () use ($access) {
            $this->assertSame(0, Cache::get($access->cacheKey($this->workspaceA, 'job-result')));
            $key = $access->objectKey($this->workspaceA, (string) Str::uuid());
            $this->assertStringContainsString($this->tenantA, $key);
            $this->assertStringNotContainsString($this->tenantB, $key);
        });
        $this->assertSame(0, DB::table('workspaces')->count());
        $this->expectException(HttpException::class);
        (new CountWorkspaceRecords($this->alice->id, $this->tenantA, $this->workspaceB))->handle($context, $access);
    }

    public function test_composite_constraints_reject_cross_tenant_parent(): void
    {
        $this->expectException(QueryException::class);
        app(TenantContext::class)->run($this->alice->id, $this->tenantA, function () {
            DB::table('workspace_records')->insert(['id' => Str::uuid(), 'tenant_id' => $this->tenantA, 'workspace_id' => $this->workspaceB, 'kind' => 'conversation', 'title' => 'forged']);
        });
    }

    public function test_members_cannot_access_operator_and_operator_requires_confirmed_mfa(): void
    {
        $this->actingAs($this->alice)->get('/operator')->assertForbidden();
        $this->alice->forceFill(['is_operator' => true])->save();
        $this->get('/operator')->assertRedirect('/settings/security');
        $this->alice->forceFill(['two_factor_secret' => encrypt('fixture'), 'two_factor_confirmed_at' => now()])->save();
        $this->get('/operator')->assertRedirect('/user/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/operator')->assertOk();
    }

    public function test_public_registration_is_disabled(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'attacker'])->assertNotFound();
    }

    public function test_invitation_is_hashed_expiring_and_single_use(): void
    {
        Mail::fake();
        $context = app(TenantContext::class);
        $context->run($this->alice->id, $this->tenantA, fn () => app(Invitations::class)->issue($this->workspaceA, 'invite@example.test'));
        $stored = DB::table('invitations')->first();
        $this->assertSame(64, strlen($stored->token_hash));
        $token = Str::random(64);
        DB::table('invitations')->where('id', $stored->id)->update(['token_hash' => hash('sha256', $token)]);
        app(Invitations::class)->accept($token, 'Invited', 'long-test-password', null);
        $user = User::where('email', 'invite@example.test')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->is_operator);
        $context->run($user->id, $this->tenantA, fn () => $context->authorizeWorkspace($this->workspaceA));
        $this->expectException(HttpException::class);
        app(Invitations::class)->accept($token, 'Again', 'long-test-password', null);
    }

    public function test_invitation_expiry_and_revoked_inviter_fail_closed(): void
    {
        $token = Str::random(64);
        DB::table('invitations')->insert(['id' => Str::uuid(), 'tenant_id' => $this->tenantA, 'workspace_id' => $this->workspaceA, 'email' => 'expired@example.test', 'token_hash' => hash('sha256', $token), 'invited_by' => $this->alice->id, 'expires_at' => now()->subMinute()]);
        $this->get('/invitations/'.$token)->assertNotFound();
        DB::table('invitations')->update(['expires_at' => now()->addDay()]);
        DB::table('tenant_memberships')->where('user_id', $this->alice->id)->update(['role' => 'member']);
        $this->get('/invitations/'.$token)->assertForbidden();
    }

    public function test_concurrent_invitation_acceptance_creates_one_membership(): void
    {
        $token = Str::random(64);
        DB::table('invitations')->insert(['id' => Str::uuid(), 'tenant_id' => $this->tenantA, 'workspace_id' => $this->workspaceA, 'email' => 'race@example.test', 'token_hash' => hash('sha256', $token), 'invited_by' => $this->alice->id, 'expires_at' => now()->addDay()]);
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    app(Invitations::class)->accept($token, 'Race', 'long-race-password', null);
                    exit(0);
                } catch (HttpException $exception) {
                    exit($exception->getStatusCode() === 404 ? 2 : 3);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            $children[] = $pid;
        }
        $results = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $results[] = pcntl_wexitstatus($status);
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        sort($results);
        $this->assertSame([0, 2], $results);
        $this->assertSame(1, User::where('email', 'race@example.test')->count());
    }

    public function test_private_objects_require_current_workspace_membership(): void
    {
        Storage::fake('local');
        $context = app(TenantContext::class);
        $access = app(WorkspaceAccess::class);
        $context->run($this->bob->id, $this->tenantB, function () use ($access) {
            DB::table('workspace_records')->where('id', $this->recordB)->update(['kind' => 'object']);
            Storage::disk('local')->put($access->objectKey($this->workspaceB, $this->recordB), 'private fixture');
        });
        $url = '/tenants/'.$this->tenantB.'/workspaces/'.$this->workspaceB.'/objects/'.$this->recordB;
        $this->actingAs($this->bob)->get($url)->assertOk()->assertContent('private fixture');
        DB::connection('migrator')->table('workspace_memberships')->where('user_id', $this->bob->id)->delete();
        $this->get($url)->assertNotFound();
    }

    public function test_two_factor_challenge_requires_valid_code(): void
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $this->alice->forceFill(['password' => 'long-login-password', 'two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        $this->post('/login', ['email' => $this->alice->email, 'password' => 'long-login-password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => 'invalid'])->assertSessionHasErrors('code');
        $code = (new Google2FA)->getCurrentOtp($secret);
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/chat');
        $this->assertAuthenticatedAs($this->alice);
    }

    public function test_member_management_enforces_admin_scope_and_revokes_access(): void
    {
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $this->tenantA, 'user_id' => $this->bob->id, 'role' => 'member']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenantA, 'workspace_id' => $this->workspaceA, 'user_id' => $this->bob->id]);
        $base = '/tenants/'.$this->tenantA.'/workspaces/'.$this->workspaceA;
        $this->actingAs($this->bob)->post($base.'/invitations', ['email' => 'forged@example.test'])->assertForbidden();
        $this->actingAs($this->bob)->delete($base.'/members', ['user_id' => $this->alice->id])->assertForbidden();
        $this->actingAs($this->alice)->delete($base.'/members', ['user_id' => $this->bob->id])->assertRedirect($base);
        $this->actingAs($this->bob)->getJson($base.'/events')->assertForbidden();
        // Revoking membership in A must not revoke independent membership in B.
        $this->getJson('/tenants/'.$this->tenantB.'/workspaces/'.$this->workspaceB.'/search')->assertOk();
    }
}
