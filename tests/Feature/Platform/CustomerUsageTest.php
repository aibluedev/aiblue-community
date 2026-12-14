<?php

namespace Tests\Feature\Platform;

use App\Contracts\CustomerBillingStatus;
use App\Contracts\CustomerUsage;
use App\Models\User;
use App\Platform\Credits\NeutralBillingStatus;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class CustomerUsageTest extends TestCase
{
    use DatabaseMigrations;

    public function test_customer_usage_clean_community_has_neutral_status_and_read_only_wallet_summary(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $tenant = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'SYNTHETIC usage']);
        DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'SYNTHETIC usage']);
        foreach ([$user, $other] as $person) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $person->id, 'role' => 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $person->id]);
        }
        DB::setDefaultConnection('pgsql');
        $this->actingAs($user);
        try {
            $this->assertInstanceOf(NeutralBillingStatus::class, app(CustomerBillingStatus::class));
            app(TenantContext::class)->run($user->id, $tenant, function () use ($workspace, $user, $other) {
                $this->assertNull(app(CustomerBillingStatus::class)->read($workspace, $user->id));
                $summary = app(CustomerUsage::class)->workspace($workspace, $user->id);
                $this->assertSame([], $summary['wallets']);
                DB::enableQueryLog();
                try {
                    $funding = app(CustomerUsage::class)->funding($workspace, $user->id);
                    $this->assertArrayNotHasKey('activity', $funding);
                    foreach (DB::getQueryLog() as $query) {
                        $this->assertDoesNotMatchRegularExpression('/credit_entries|credit_executions|credit_reservations|credit_settlements/', $query['query']);
                    }
                } finally {
                    DB::disableQueryLog();
                }

                $this->assertSame(0, DB::table('plan_accounts')->count());
                $this->assertSame(0, DB::table('credit_entries')->count());
                foreach ([CustomerUsage::class, CustomerBillingStatus::class] as $contract) {
                    try {
                        $contract === CustomerUsage::class ? app($contract)->workspace($workspace, $other->id) : app($contract)->read($workspace, $other->id);
                        $this->fail('Another user admitted to own usage');
                    } catch (HttpException $error) {
                        $this->assertSame(403, $error->getStatusCode());
                    }
                }
            });
        } finally {
            DB::setDefaultConnection('migrator');
        }
    }
}
