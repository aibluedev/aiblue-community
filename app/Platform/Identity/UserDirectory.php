<?php

namespace App\Platform\Identity;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class UserDirectory
{
    public function authorize(?string $workspace = null, bool $write = false): void
    {
        if ($workspace === null) {
            AuthenticationSettings::authorize();
        } else {
            $c = app(TenantContext::class);
            $c->authorizeWorkspace($workspace);
            abort_unless(app(WorkspacePolicy::class)->manageMembers($c->userId(), $c->tenantId(), $workspace), 403);
            if ($write) {
                AuthenticationSettings::recent();
            }
        }
    }

    private function query(?string $workspace): Builder
    {
        $this->authorize($workspace);

        return DB::table('users')->when($workspace, fn ($q) => $q->whereIn('id', DB::table('workspace_memberships')->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $workspace)->select('user_id')));
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed> */
    public function listing(array $filters, ?string $workspace = null): array
    {
        $q = $this->query($workspace);
        if ($filters['q'] ?? '') {
            $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['q']);
            $q->where(fn ($b) => $b->whereLike('name', '%'.$term.'%')->orWhereLike('email', '%'.$term.'%'));
        }
        if ($filters['status'] ?? '') {
            $q->where('account_status', $filters['status']);
        }
        if ($workspace && in_array($filters['role'] ?? '', ['admin', 'member'], true)) {
            $q->whereIn('id', DB::table('workspace_memberships')->where('workspace_id', $workspace)->where('role', $filters['role'])->select('user_id'));
        } elseif ($workspace === null && ($filters['role'] ?? '') === 'installation_admin') {
            $q->where('is_operator', true);
        } elseif ($workspace === null && ($filters['role'] ?? '') === 'member') {
            $q->where('is_operator', false);
        }
        $total = (clone $q)->count();
        $page = max(1, (int) ($filters['page'] ?? 1));
        $rows = $q->orderBy('name')->orderBy('id')->offset(($page - 1) * 20)->limit(20)->get(['id', 'name', 'email', 'email_verified_at', 'account_status', 'is_operator', 'language', 'created_at', 'last_login_at', 'management_version']);
        $items = $rows->map(function ($u) use ($workspace) {
            $account = DB::table('plan_accounts')->where('user_id', $u->id)->where('scope_key', $workspace ? 'workspace:'.$workspace : 'installation')->first(['plan_snapshot']);
            $role = $workspace ? DB::table('workspace_memberships')->where('workspace_id', $workspace)->where('user_id', $u->id)->value('role') : ($u->is_operator ? 'installation_admin' : 'member');

            return [...(array) $u, 'role' => $role, 'assigned_plan' => $account ? json_decode($account->plan_snapshot, true)['name'] : 'Free', 'plan_source' => $account ? 'manual_entitlement' : 'default', 'is_operator' => $workspace === null ? (bool) $u->is_operator : null];
        })->all();
        $invitations = DB::table('invitations')->when($workspace, fn ($q) => $q->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $workspace))->orderByDesc('created_at')->limit(20)->get(['id', 'email', 'tenant_id', 'workspace_id', 'expires_at', 'accepted_at', 'created_at']);
        if ($workspace === null) {
            // Installation audit view has metadata only; invitation tokens never leave email.
            $invitations = $invitations->map(fn ($i) => $i);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 20)), 'invitations' => $invitations, 'scope' => $workspace ? 'workspace' : 'installation'];
    }

    /** @return array<string,mixed> */
    public function detail(int $id, ?string $workspace = null): array
    {
        $this->query($workspace)->where('id', $id)->firstOrFail();
        $user = User::findOrFail($id);
        $profile = array_intersect_key($user->getAttributes(), array_flip(['id', 'name', 'email', 'email_verified_at', 'account_status', 'is_operator', 'created_at', 'last_login_at', 'management_version', ...($workspace === null ? ['phone', 'country', 'language'] : [])]));
        if ($workspace !== null) {
            unset($profile['is_operator']);
        }
        $memberships = [];
        $scopedUsage = [];
        $scopedAccounts = [];
        if ($workspace === null) {
            foreach ($this->workspaces() as $candidate) {
                app(TenantContext::class)->run((int) auth()->id(), $candidate['tenant_id'], function () use ($candidate, $id, &$memberships, &$scopedUsage, &$scopedAccounts) {
                    $m = DB::table('workspace_memberships')->where('workspace_id', $candidate['id'])->where('user_id', $id)->first(['workspace_id', 'role', 'access_status', 'access_scope']);
                    if ($m) {
                        $scopedAccounts = [...$scopedAccounts, ...app(PlanFoundation::class)->summary($id, $candidate['id'])['accounts']];
                        $memberships[] = [...(array) $m, 'name' => $candidate['name'], 'tenant_id' => $candidate['tenant_id']];
                        $runs = DB::table('ai_runs')->where('workspace_id', $candidate['id'])->where('principal_id', $id)->select('id');
                        $scopedUsage[] = ['workspace' => $candidate['name'], 'usage' => ['settled_units' => (int) DB::table('ai_usage')->whereIn('run_id', clone $runs)->sum('units'), 'reserved_units' => (int) DB::table('ai_holds')->whereIn('run_id', clone $runs)->where('state', 'held')->sum('units'), 'monetary_cost' => null, 'quotas' => $this->quotas($candidate['id'])]];
                    }
                });
            }
        }
        if ($workspace !== null) {
            $memberships = DB::table('workspace_memberships')->where('workspace_id', $workspace)->where('user_id', $id)->get(['workspace_id', 'role', 'access_status', 'access_scope'])->all();
        }
        $activity = DB::table('management_events')->where('subject_user_id', $id)->when($workspace, fn ($q) => $q->where('workspace_id', $workspace), fn ($q) => $q->whereNull('tenant_id'))->orderByDesc('created_at')->limit(20)->get(['id', 'type', 'created_at']);
        $plan = app(PlanFoundation::class)->summary($id, $workspace);
        if ($workspace === null) {
            $plan['accounts'] = array_values(collect([...$plan['accounts'], ...$scopedAccounts])->unique('id')->all());
        }
        if ($workspace !== null) {
            $plan['accounts'] = array_values(array_filter($plan['accounts'], fn ($a) => $a['scope'] === 'workspace:'.$workspace));
        }
        $usage = null;
        if ($workspace !== null) {
            $runs = DB::table('ai_runs')->where('workspace_id', $workspace)->where('principal_id', $id);
            $usage = ['settled_units' => (int) DB::table('ai_usage')->whereIn('run_id', (clone $runs)->select('id'))->sum('units'), 'reserved_units' => (int) DB::table('ai_holds')->whereIn('run_id', (clone $runs)->select('id'))->where('state', 'held')->sum('units'), 'monetary_cost' => null, 'quotas' => $this->quotas($workspace)];
        }

        return ['user' => $profile, 'custom' => app(ProfileFields::class)->view($id, $workspace ? 'workspace' : 'installation'), 'memberships' => $memberships, 'plans' => $plan, 'usage' => $usage, 'scoped_usage' => $scopedUsage, 'activity' => $activity];
    }

    /** Workspace controls are shared ceilings, not per-user token grants.
     * @return array<string,mixed> */
    private function quotas(string $workspace): array
    {
        app(TenantContext::class)->authorizeWorkspace($workspace);
        $providers = collect(app(Credentials::class)->byokUsage($workspace))->map(fn ($p) => [...(array) $p, 'allowance' => $p->token_limit, 'available' => max(0, $p->token_limit - $p->budget_used - $p->budget_reserved)])->all();
        $projects = DB::table('ai_projects')->where('workspace_id', $workspace)->selectRaw('COALESCE(SUM(budget_limit),0) AS allowance, COALESCE(SUM(budget_used),0) AS settled, COALESCE(SUM(budget_reserved),0) AS held')->first();

        return ['providers' => $providers, 'projects_aggregate' => (array) $projects, 'scope' => 'workspace_shared_not_personal_grant'];
    }

    /** @return list<array<string,mixed>> */
    public function workspaces(): array
    {
        AuthenticationSettings::authorize();
        $result = [];
        foreach (DB::table('tenant_memberships')->where('user_id', auth()->id())->pluck('tenant_id') as $tenant) {
            app(TenantContext::class)->run((int) auth()->id(), $tenant, function () use (&$result, $tenant) {
                foreach (DB::table('workspaces')->whereIn('id', DB::table('workspace_memberships')->where('user_id', auth()->id())->where('access_status', 'active')->select('workspace_id'))->get(['id', 'name']) as $w) {
                    if (! app(WorkspacePolicy::class)->manageMembers((int) auth()->id(), $tenant, $w->id)) {
                        continue;
                    }
                    $result[] = ['id' => $w->id, 'name' => $w->name, 'tenant_id' => $tenant];
                }
            });
        }

        return $result;
    }

    /** Workspaces where this installation Admin may configure providers, not merely delegate members.
     * @return list<array<string,mixed>> */
    public function operatingWorkspaces(): array
    {
        return array_values(array_filter($this->workspaces(), fn ($workspace) => app(WorkspacePolicy::class)->manage((int) auth()->id(), $workspace['tenant_id'])));
    }

    public static function guardLastAdmin(User $user, string $status, bool $operator): void
    {
        if ($user->is_operator && $user->account_status === 'active' && $user->email_verified_at && $user->two_factor_confirmed_at && (! $operator || $status !== 'active')) {
            $count = User::where('is_operator', true)->where('account_status', 'active')->whereNotNull('email_verified_at')->whereNotNull('two_factor_confirmed_at')->count();
            if ($count <= 1) {
                throw ValidationException::withMessages(['account_status' => 'Keep at least one active installation administrator with confirmed MFA.']);
            }
        }
    }

    /** @param array<string,mixed> $data */
    public function changeAccount(int $id, array $data): void
    {
        $this->authorize(null, true);
        $d = Validator::make($data, ['account_status' => ['required', 'in:active,pending,suspended'], 'is_operator' => ['required', 'boolean'], 'management_version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:8', 'max:240']])->validate();
        $d['is_operator'] = (bool) $d['is_operator'];
        DB::transaction(function () use ($id, $d) {
            DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $u = User::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($u->management_version === (int) $d['management_version'], 409);
            self::guardLastAdmin($u, $d['account_status'], $d['is_operator']);
            $u->forceFill(['account_status' => $d['account_status'], 'is_operator' => $d['is_operator'], 'management_version' => $u->management_version + 1])->save();
            ManagementEvents::record('account.status_changed', $id, ['status' => $d['account_status'], 'installation_admin' => $d['is_operator'], 'reason' => $d['reason']]);
        });
    }

    public function workspaceAccess(string $workspace, int $id, string $role, string $status, ?string $scope = null): void
    {
        $this->authorize($workspace, true);
        abort_unless(in_array($role, ['admin', 'member'], true) && in_array($status, ['active', 'suspended'], true), 422);
        $c = app(TenantContext::class);
        app(Participation::class)->lock($workspace);
        abort_unless($scope === null || in_array($scope, ['full', 'project'], true), 422);
        abort_if($role === 'admin' && $scope === 'project', 422, 'workspace_admin_requires_full_scope');
        if ($id === $c->userId() && ($status === 'suspended' || $scope === 'project')) {
            throw ValidationException::withMessages(['access_status' => 'Ask another administrator to suspend your workspace access.']);
        }
        abort_unless(DB::table('tenant_memberships')->where('tenant_id', $c->tenantId())->where('user_id', $id)->exists(), 404);
        DB::table('workspace_memberships')->updateOrInsert(['tenant_id' => $c->tenantId(), 'workspace_id' => $workspace, 'user_id' => $id], ['role' => $role, 'access_status' => $status, 'access_scope' => $scope ?? ($role === 'admin' ? 'full' : (DB::table('workspace_memberships')->where('workspace_id', $workspace)->where('user_id', $id)->value('access_scope') ?? 'full'))]);
        ManagementEvents::record('workspace.access_changed', $id, ['role' => $role, 'access_status' => $status, 'requested_access_scope' => $scope], $c->tenantId(), $workspace);
    }

    public static function deleteSelf(User $user): void
    {
        DB::transaction(function () use ($user) {
            DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            self::guardLastAdmin($user, 'deleted', false);
            abort_if(DB::table('plan_accounts')->where('user_id', $user->id)->exists(), 422, 'Account with entitlement records requires an administrator retention review.');
            abort_if(DB::table('tenant_memberships')->where('user_id', $user->id)->where('role', 'admin')->exists(), 422, 'Transfer tenant administration before deletion.');
            $user->delete();
        });
    }
}
