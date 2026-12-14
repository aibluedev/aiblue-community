<?php

namespace App\Platform\Products;

use App\Contracts\HostedProductAccess;
use App\Platform\AI\CoreEntitlements;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class TenantCapacity
{
    /** Serialize every capacity increase and archive transition within the tenant transaction. */
    public function lock(): string
    {
        $tenant = app(TenantContext::class)->tenantId();
        abort_unless(DB::transactionLevel() > 0, 503, 'capacity_transaction_required');
        DB::table('tenants')->where('id', $tenant)->lock('for no key update')->firstOrFail();

        return $tenant;
    }

    /** @param 'workspaces'|'projects' $resource */
    public function admit(string $resource): void
    {
        $tenant = $this->lock();
        $hosted = app()->bound(HostedProductAccess::class) ? app(HostedProductAccess::class) : null;
        $assigned = $hosted?->planForTenant($tenant);
        if ($assigned !== null) {
            abort_unless(in_array($assigned, ProductCatalog::HOSTED, true) && $hosted->activePlanForTenant($tenant) === $assigned, 403, 'hosted_capacity_entitlement_inactive');
        } else {
            $assigned = app(CoreEntitlements::class)->capacityPlan();
        }
        if ($assigned === null && $resource === 'projects') {
            return;
        }
        $counts = DB::selectOne('select * from public.platform_tenant_capacity_counts(?)', [$tenant]);
        abort_unless($counts !== null, 403, 'capacity_scope_required');
        $workspaceLimit = (int) config('participation.workspaces_per_tenant');
        $limits = $assigned === null
            ? ['workspaces' => $workspaceLimit, 'projects' => PHP_INT_MAX]
            : ProductCatalog::capacity($assigned);
        $limits['workspaces'] = min($workspaceLimit, $limits['workspaces']);

        foreach ($limits as $kind => $limit) {
            $used = (int) $counts->{$kind};
            abort_if($used > $limit || ($kind === $resource && $used === $limit), 422, $kind === 'workspaces' ? 'workspace_limit_reached' : 'project_limit_reached');
        }
    }
}
