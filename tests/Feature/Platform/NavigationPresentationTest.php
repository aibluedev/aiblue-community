<?php

namespace Tests\Feature\Platform;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class NavigationPresentationTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $outsider;

    private string $tenant;

    private string $workspace;

    private string $otherTenant;

    private string $unassignedWorkspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->outsider = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->otherTenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        $this->unassignedWorkspace = (string) Str::uuid();
        DB::table('tenants')->insert([
            ['id' => $this->tenant, 'name' => 'Synthetic navigation tenant'],
            ['id' => $this->otherTenant, 'name' => 'Other synthetic navigation tenant'],
        ]);
        DB::table('workspaces')->insert([
            ['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic navigation workspace'],
            ['id' => $this->unassignedWorkspace, 'tenant_id' => $this->tenant, 'name' => 'Unassigned synthetic workspace'],
        ]);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->owner->id]);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->disableQueryLog();
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    public function test_four_administration_props_keep_the_exact_projection_with_at_most_five_queries(): void
    {
        app(TenantContext::class)->run($this->owner->id, $this->tenant, function () {
            // share() may initialize localization. Measure only these four lazy
            // administration callbacks, not locale setup or the whole request.
            $props = app(HandleInertiaRequests::class)->share($this->request());
            $connection = DB::connection();
            $connection->enableQueryLog();
            $connection->flushQueryLog();
            try {
                $this->assertSame($this->allowed(), $this->administration($props));
                $queries = $connection->getQueryLog();
                $this->assertNotEmpty($queries);
                $this->assertLessThanOrEqual(5, count($queries), 'Four administration props exceeded their scoped query budget');
                foreach ($queries as $query) {
                    $this->assertMatchesRegularExpression('/^select\b/i', ltrim($query['query']));
                }
                $connection->flushQueryLog();
                $this->assertSame($this->allowed(), $this->administration($props));
                $this->assertLessThanOrEqual(1, count($connection->getQueryLog()), 'Only the workspace display name may be fetched again within one share');
            } finally {
                $connection->disableQueryLog();
            }
        });
    }

    public function test_navigation_hints_do_not_leak_across_request_actors_tenants_or_workspaces(): void
    {
        app(TenantContext::class)->run($this->owner->id, $this->tenant, function () {
            $middleware = app(HandleInertiaRequests::class);
            $request = $this->request();
            $props = $middleware->share($request);
            $this->assertSame($this->allowed(), $this->administration($props));

            $request->setUserResolver(fn () => $this->outsider);
            $this->assertSame($this->denied(), $this->administration($props));
            $request->setUserResolver(fn () => $this->owner);
            $request->route()->setParameter('tenant', $this->otherTenant);
            $this->assertSame($this->denied(), $this->administration($props));
            $request->route()->setParameter('tenant', $this->tenant);
            $request->route()->setParameter('workspace', $this->unassignedWorkspace);
            $this->assertSame($this->denied(), $this->administration($props));

            $this->assertSame($this->denied(), $this->administration($middleware->share($this->request($this->outsider))));
            $this->assertSame($this->allowed(), $this->administration($middleware->share($this->request())));
        });
    }

    public function test_a_new_share_and_live_authorization_recheck_revoked_membership(): void
    {
        app(TenantContext::class)->run($this->owner->id, $this->tenant, function () {
            $middleware = app(HandleInertiaRequests::class);
            $this->assertSame($this->allowed(), $this->administration($middleware->share($this->request())));
            DB::connection('migrator')->table('workspace_memberships')
                ->where('tenant_id', $this->tenant)->where('workspace_id', $this->workspace)->where('user_id', $this->owner->id)
                ->update(['access_status' => 'revoked']);

            $this->assertFalse(app(WorkspacePolicy::class)->view($this->owner->id, $this->tenant, $this->workspace));
            $this->assertSame($this->denied(), $this->administration($middleware->share($this->request())));
            try {
                app(TenantContext::class)->authorizeWorkspace($this->workspace);
                $this->fail('Live workspace authorization accepted a revoked membership');
            } catch (HttpExceptionInterface $error) {
                $this->assertContains($error->getStatusCode(), [403, 404]);
            }
        });
    }

    private function request(?User $user = null): Request
    {
        $request = Request::create('/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects', 'GET');
        $route = new Route(['GET'], '/tenants/{tenant}/workspaces/{workspace}/projects', static fn () => null);
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);
        $request->setUserResolver(fn () => $user ?? $this->owner);
        $request->setLaravelSession(app('session')->driver('array'));

        return $request;
    }

    private function administration(array $props): array
    {
        $result = [];
        foreach (['administrationWorkspaceName', 'canManageUsers', 'canAdminister', 'tenantExtensionAccess'] as $name) {
            $this->assertArrayHasKey($name, $props);
            $this->assertInstanceOf(\Closure::class, $props[$name]);
            $result[$name] = $props[$name]();
        }

        return $result;
    }

    private function allowed(): array
    {
        return ['administrationWorkspaceName' => 'Synthetic navigation workspace', 'canManageUsers' => true, 'canAdminister' => true,
            'tenantExtensionAccess' => '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/extensions/access'];
    }

    private function denied(): array
    {
        return ['administrationWorkspaceName' => null, 'canManageUsers' => false, 'canAdminister' => false, 'tenantExtensionAccess' => null];
    }
}
