<?php

namespace App\Platform\Tenancy;

use App\Contracts\AssignableMembers;
use App\Platform\AI\Projects;
use App\Platform\Participation\Participation;
use App\Policies\WorkspacePolicy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WorkspaceViews implements AssignableMembers
{
    /** Workspace name for an active participant, including project-only members. */
    public function name(string $workspace): string
    {
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);

        return (string) DB::table('workspaces')->where('tenant_id', $context->tenantId())
            ->where('id', $workspace)->firstOrFail(['name'])->name;
    }

    /** @return list<array{id:int,name:string}> */
    public function activeMembers(string $workspace): array
    {
        return $this->members($workspace);
    }

    public function members(string $workspace, ?string $project = null): array
    {
        return array_values($this->eligibleQuery($workspace, $project)->orderBy('users.name')->orderBy('users.id')
            ->get(['users.id', 'users.name'])
            ->map(fn ($user) => ['id' => (int) $user->id, 'name' => (string) $user->name])->all());
    }

    public function assertEligible(string $workspace, int $user, ?string $project = null): void
    {
        abort_unless($this->eligibleQuery($workspace, $project)->where('users.id', $user)->exists(), 422, 'assignment_member_unavailable');
    }

    private function eligibleQuery(string $workspace, ?string $project): Builder
    {
        $context = app(TenantContext::class);
        $tenant = $context->tenantId();
        $query = DB::table('workspace_memberships as membership')->join('users', 'users.id', '=', 'membership.user_id')
            ->where('membership.tenant_id', $tenant)->where('membership.workspace_id', $workspace)
            ->where('membership.access_status', 'active')->where('users.account_status', 'active');

        if ($project !== null) {
            app(Participation::class)->authorize($workspace, $project);
            app(Projects::class)->assertActive($workspace, $project);

            return $query->whereRaw('public.platform_project_recipient(?::uuid, ?::uuid, ?::uuid, users.id)', [$tenant, $workspace, $project]);
        }

        abort_unless(app(WorkspacePolicy::class)->browse($context->userId(), $tenant, $workspace), 404);

        return $query->where('membership.access_scope', 'full')->whereExists(fn ($q) => $q->from('tenant_memberships as tm')
            ->whereColumn('tm.tenant_id', 'membership.tenant_id')->whereColumn('tm.user_id', 'membership.user_id'));
    }

    /** @return array<string, mixed> */
    public function dashboard(int $principalId): array
    {
        $memberships = DB::table('tenant_memberships')->join('tenants', 'tenants.id', '=', 'tenant_memberships.tenant_id')
            ->where('user_id', $principalId)->select('tenants.id', 'tenants.name', 'tenant_memberships.role')->get();
        $workspaces = collect();
        foreach ($memberships as $membership) {
            app(TenantContext::class)->run($principalId, $membership->id, function () use (&$workspaces) {
                $workspaces = $workspaces->merge(DB::table('workspaces')->join('workspace_memberships as wm', 'wm.workspace_id', '=', 'workspaces.id')
                    ->where('wm.user_id', app(TenantContext::class)->userId())->where('wm.access_status', 'active')->select('workspaces.*')->get());
            });
        }

        return ['tenants' => $memberships, 'workspaces' => $workspaces, 'activeWorkspace' => null, 'records' => [], 'canInvite' => false, 'members' => []];
    }

    /** @return array<string, mixed> */
    public function workspace(string $workspace): array
    {
        $context = app(TenantContext::class);
        $records = app(WorkspaceAccess::class)->records($workspace);
        $active = DB::table('workspaces')->where('id', $workspace)->first();
        $canManage = $context->canManage();
        $members = $canManage ? DB::table('tenant_memberships')->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->where('tenant_id', $context->tenantId())->select('users.id', 'users.name', 'tenant_memberships.role')->get() : [];

        return ['tenants' => [], 'workspaces' => [], 'activeWorkspace' => $active, 'records' => $records, 'canInvite' => $canManage, 'members' => $members];
    }
}
