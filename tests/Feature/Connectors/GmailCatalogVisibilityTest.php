<?php

namespace Tests\Feature\Connectors;

use App\Contracts\OfficialConnectorCatalog;
use App\Models\User;
use App\Platform\AI\Profiles;
use App\Platform\Connectors\Connectors;
use App\Platform\Connectors\Providers;
use App\Platform\Connectors\UnavailableOfficialConnectorCatalog;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Original public catalog contract only; no Gmail code, license, OAuth or external transport. */
final class GmailCatalogVisibilityTest extends TestCase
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
        config(['app.url' => 'https://fixture.example']);
        $this->app->instance(OfficialConnectorCatalog::class, new UnavailableOfficialConnectorCatalog);
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED catalog tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED catalog workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->operator->id]);
        $this->actingAs($this->operator);
        DB::setDefaultConnection('pgsql');
        $this->within(function (): void {
            $this->project = app(Profiles::class)->create($this->workspace, 'SIMULATED catalog project', 'writing');
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $operation): mixed
    {
        app()->forgetScopedInstances();

        return app(TenantContext::class)->run($this->operator->id, $this->tenant, $operation);
    }

    public function test_empty_official_catalog_preserves_operator_discovery_without_authorizing_use(): void
    {
        $this->within(function (): void {
            $listing = app(Connectors::class)->listing($this->workspace, $this->project);
            $this->assertTrue($listing['marketplaceAvailable']);
            $gmail = array_values(array_filter($listing['catalog'], fn ($entry) => $entry['id'] === 'gmail'));
            $this->assertCount(1, $gmail);
            $this->assertSame('official.connector.gmail', $gmail[0]['module_id']);
            $this->assertSame('commercial', $gmail[0]['license']);
            $this->assertSame('package_unavailable', $gmail[0]['connection_status']);
            foreach (['configured', 'available_to_customer', 'can_open', 'show_purchase'] as $key) {
                $this->assertFalse($gmail[0][$key]);
            }
            $this->assertArrayNotHasKey('href', $gmail[0]);
            $this->assertArrayNotHasKey('entitlement', $gmail[0]);
            $this->assertFalse(app(Providers::class)->configured('gmail'));
            $this->assertSame([], $listing['accounts']);
        });
        Http::assertNothingSent();
    }

    public function test_official_public_projection_replaces_fallback_once_and_retains_its_separate_gates(): void
    {
        $official = [
            'id' => 'gmail', 'name' => 'Gmail', 'license' => 'commercial', 'category' => 'collaboration',
            'description' => 'connectors.gmail_description', 'permission' => 'connectors.gmail_permission',
            'planned' => false, 'configured' => false, 'can_open' => false, 'show_purchase' => false,
            'available_to_customer' => false, 'connection_status' => 'setup_required', 'entitlement' => 'required',
        ];
        $this->app->instance(OfficialConnectorCatalog::class, new class($official) implements OfficialConnectorCatalog
        {
            public function __construct(private array $projection) {}

            public function entries(string $workspace, string $project): array
            {
                return [$this->projection];
            }
        });
        $this->within(function () use ($official): void {
            $catalog = app(Connectors::class)->listing($this->workspace, $this->project)['catalog'];
            $gmail = array_values(array_filter($catalog, fn ($entry) => $entry['id'] === 'gmail'));
            $this->assertSame([$official], $gmail);
        });
        Http::assertNothingSent();
    }

    public function test_discovery_does_not_publish_commercial_rights_or_unavailable_packages_to_nonoperator(): void
    {
        $this->operator->forceFill(['is_operator' => false])->save();
        $this->within(function (): void {
            $listing = app(Connectors::class)->listing($this->workspace, $this->project);
            $this->assertFalse($listing['marketplaceAvailable']);
            $this->assertNotContains('gmail', array_column($listing['catalog'], 'id'));
            $this->assertNotContains('commercial', array_column($listing['catalog'], 'license'));
        });
        Http::assertNothingSent();
    }
}
