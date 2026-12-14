<?php

namespace App\Policies;

use Illuminate\Support\Facades\DB;

final class WorkspacePolicy
{
    public function view(int $principalId, string $tenantId, string $workspaceId): bool
    {
        return DB::table('workspace_memberships')->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)->where('user_id', $principalId)->where('access_status', 'active')->exists();
    }

    public function manageMembers(int $principalId, string $tenantId, string $workspaceId): bool
    {
        return $this->browse($principalId, $tenantId, $workspaceId) && ($this->manage($principalId, $tenantId)
            || DB::table('workspace_memberships')->where('workspace_id', $workspaceId)->where('user_id', $principalId)->where('role', 'admin')->exists());
    }

    public function browse(int $principalId, string $tenantId, string $workspaceId): bool
    {
        return DB::table('workspace_memberships')->where('tenant_id', $tenantId)->where('workspace_id', $workspaceId)->where('user_id', $principalId)->where('access_status', 'active')->where('access_scope', 'full')->exists();
    }

    public function manage(int $principalId, string $tenantId): bool
    {
        return DB::table('tenant_memberships')->where('tenant_id', $tenantId)
            ->where('user_id', $principalId)->where('role', 'admin')->exists();
    }
}
