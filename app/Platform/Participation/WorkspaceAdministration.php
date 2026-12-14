<?php

namespace App\Platform\Participation;

use App\Platform\AI\Operator;
use App\Platform\Products\TenantCapacity;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WorkspaceAdministration
{
    /** @return array<string,mixed> */
    public function listing(int $principal): array
    {
        $tenants = DB::table('tenant_memberships')->join('tenants', 'tenants.id', '=', 'tenant_memberships.tenant_id')->where('user_id', $principal)->where('role', 'admin')->orderBy('tenants.name')->get(['tenants.id', 'tenants.name']);
        $workspaces = [];
        foreach ($tenants as $tenant) {
            $rows = app(TenantContext::class)->run($principal, $tenant->id, fn () => DB::table('workspaces')->join('workspace_memberships as wm', 'wm.workspace_id', '=', 'workspaces.id')->where('wm.tenant_id', $tenant->id)->where('wm.user_id', $principal)->where('wm.access_status', 'active')->where('wm.access_scope', 'full')->orderBy('workspaces.name')->limit(100)->get(['workspaces.id', 'workspaces.tenant_id', 'workspaces.name'])->all());
            $workspaces = [...$workspaces, ...$rows];
        }

        return ['tenants' => $tenants->all(), 'workspaces' => $workspaces, 'limit' => (int) config('participation.workspaces_per_tenant')];
    }

    public function create(string $name): string
    {
        Operator::authorize();
        $ctx = app(TenantContext::class);
        $tenant = $ctx->tenantId();
        app(TenantCapacity::class)->admit('workspaces');
        $id = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $id, 'tenant_id' => $tenant, 'name' => $name]);
        DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $id, 'user_id' => $ctx->userId(), 'role' => 'admin', 'access_status' => 'active', 'access_scope' => 'full']);
        app(Participation::class)->audit($id, 'workspace.created', ['initial_admin' => $ctx->userId(), 'copied_configuration' => false]);

        return $id;
    }

    public function rename(string $w, string $name): void
    {
        app(Participation::class)->lock($w);
        app(Participation::class)->authorizeTeams($w);
        DB::table('workspaces')->where('tenant_id', app(TenantContext::class)->tenantId())->where('id', $w)->update(['name' => $name]);
        app(Participation::class)->audit($w, 'workspace.renamed', []);
    }
}
