<?php

namespace App\Platform\Participation;

use App\Platform\AI\Projects;
use App\Platform\AI\Scope;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Live grants only. Never cache authorization or derive it from a run snapshot. */
final class Participation
{
    public function __construct(private Scope $scope, private TenantContext $context) {}

    public function role(string $w, string $p): ?string
    {
        $this->context->authorizeWorkspace($w);

        return DB::selectOne('SELECT public.platform_project_role(?::uuid,?::uuid,?::uuid) AS role', [$this->context->tenantId(), $w, $p])->role;
    }

    public function authorize(string $w, string $p, bool $manage = false): void
    {
        $role = $this->role($w, $p);
        abort_unless($role !== null && (! $manage || $role === 'manager'), $manage ? 403 : 404, $manage ? 'project_management_required' : 'project_participation_required');
    }

    public function browse(string $w): bool
    {
        return (bool) DB::selectOne('SELECT public.platform_workspace_browse(?::uuid,?::uuid) AS allowed', [$this->context->tenantId(), $w])->allowed;
    }

    public function authorizeTeams(string $w): void
    {
        $this->context->authorizeWorkspace($w);
        abort_unless($this->browse($w) && app(WorkspacePolicy::class)->manageMembers($this->context->userId(), $this->context->tenantId(), $w), 403);
    }

    /** Serializes permission writers before checking effective authority. */
    public function lock(string $w): void
    {
        $this->context->authorizeWorkspace($w);
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['project-participation:'.$this->context->tenantId().':'.$w]);
    }

    private function table(string $table, string $w): Builder
    {
        return DB::table($table)->where($table.'.tenant_id', $this->context->tenantId())->where($table.'.workspace_id', $w);
    }

    /** @param array<string,mixed> $data */
    public function audit(string $w, string $action, array $data): void
    {
        DB::table('project_access_events')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->context->tenantId(), 'workspace_id' => $w, 'actor_id' => $this->context->userId(), 'action' => $action, 'data' => Scope::json($data), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string,mixed> */
    public function inspect(string $w, string $p, int $page = 1, string $query = ''): array
    {
        $this->authorize($w, $p);
        $project = $this->scope->get('ai_projects', $w, $p);
        $manage = $this->role($w, $p) === 'manager';
        $directQuery = $this->table('project_participants', $w)->where('project_id', $p)->whereNull('revoked_at')->join('users', 'users.id', '=', 'project_participants.user_id')->when($query !== '', fn ($q) => $q->where('users.name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%'));
        $total = (clone $directQuery)->count();
        $direct = $directQuery->orderBy('users.name')->orderBy('project_participants.id')->offset(($page - 1) * 50)->limit(50)->get(['project_participants.id', 'project_participants.user_id', 'project_participants.role', 'project_participants.origin', 'project_participants.version', 'users.name'])->all();
        $teams = $this->table('project_team_grants', $w)->where('project_id', $p)->whereNull('revoked_at')->join('project_teams', 'project_teams.id', '=', 'project_team_grants.team_id')->where('project_teams.active', true)->get(['project_team_grants.id', 'project_team_grants.role', 'project_team_grants.version', 'project_teams.name', 'project_teams.id as team_id'])->all();
        $origins = [];
        if ($this->table('project_participants', $w)->where('project_id', $p)->where('user_id', $this->context->userId())->whereNull('revoked_at')->exists()) {
            $origins[] = 'direct';
        }
        foreach ($teams as $team) {
            if ($this->table('project_team_members', $w)->where('team_id', $team->team_id)->where('user_id', $this->context->userId())->whereNull('revoked_at')->exists()) {
                $origins[] = 'team:'.$team->name;
            }
        }
        if (app(WorkspacePolicy::class)->manageMembers($this->context->userId(), $this->context->tenantId(), $w)) {
            $origins[] = 'workspace_or_tenant_administration';
        }
        $settings = $this->table('project_access_settings', $w)->where('project_id', $p)->firstOrFail();
        if ($settings->workspace_shared && $this->browse($w)) {
            $origins[] = 'explicit_workspace_sharing';
        }

        return ['project' => ['id' => $p, 'name' => $project->name], 'role' => $this->role($w, $p), 'origins' => $origins, 'canManage' => $manage, 'participants' => $direct, 'pagination' => ['page' => $page, 'pages' => max(1, (int) ceil($total / 50)), 'total' => $total, 'q' => $query], 'teams' => $teams, 'settings' => ['workspace_shared' => $settings->workspace_shared, 'version' => $settings->version], 'invitations' => $manage ? $this->table('invitations', $w)->where('project_id', $p)->whereNull('accepted_at')->whereNull('declined_at')->whereNull('revoked_at')->where('expires_at', '>', now())->orderByDesc('created_at')->limit(100)->get(['id', 'email', 'project_role', 'expires_at'])->all() : []];
    }

    /** Existing workspace grants are never escalated or silently unsuspended. */
    public function associate(string $w, int $user): void
    {
        $tenant = $this->context->tenantId();
        DB::table('tenant_memberships')->insertOrIgnore(['tenant_id' => $tenant, 'user_id' => $user, 'role' => 'member']);
        DB::table('workspace_memberships')->insertOrIgnore(['tenant_id' => $tenant, 'workspace_id' => $w, 'user_id' => $user, 'role' => 'member', 'access_status' => 'active', 'access_scope' => 'project']);
        abort_unless(DB::table('workspace_memberships')->where('tenant_id', $tenant)->where('workspace_id', $w)->where('user_id', $user)->where('access_status', 'active')->exists(), 403, 'workspace_membership_suspended');
    }

    public function grant(string $w, string $p, int $user, string $role, string $origin = 'explicit'): void
    {
        $this->lock($w);
        $this->authorize($w, $p, true);
        abort_unless(in_array($role, ['member', 'manager'], true), 422);
        $this->associate($w, $user);
        $q = $this->table('project_participants', $w)->where('project_id', $p)->where('user_id', $user);
        $row = $q->lockForUpdate()->first();
        if ($row) {
            $q->update(['role' => $origin === 'invitation' && $row->revoked_at === null && $row->role === 'manager' ? 'manager' : $role, 'origin' => $origin, 'revoked_at' => null, 'version' => $row->version + 1, 'updated_at' => now()]);
        } else {
            DB::table('project_participants')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->context->tenantId(), 'workspace_id' => $w, 'project_id' => $p, 'user_id' => $user, 'role' => $role, 'origin' => $origin, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->audit($w, 'project.participant.granted', ['project_id' => $p, 'user_id' => $user, 'role' => $role, 'origin' => $origin]);
    }

    public function member(string $w, string $p, string $id, int $version, ?string $role): void
    {
        $this->lock($w);
        $this->authorize($w, $p, true);
        $q = $this->table('project_participants', $w)->where('project_id', $p)->where('id', $id);
        $r = $q->lockForUpdate()->firstOrFail();
        abort_unless($r->version === $version, 409, 'project_participation_changed');
        abort_unless($role === null || in_array($role, ['member', 'manager'], true), 422);
        $q->update(['role' => $role ?? $r->role, 'revoked_at' => $role === null ? now() : null, 'version' => $r->version + 1, 'updated_at' => now()]);
        $this->audit($w, $role === null ? 'project.participant.revoked' : 'project.participant.changed', ['project_id' => $p, 'user_id' => $r->user_id, 'role' => $role]);
    }

    public function sharing(string $w, string $p, int $version, bool $enabled): void
    {
        $this->lock($w);
        $this->authorize($w, $p, true);
        $q = $this->table('project_access_settings', $w)->where('project_id', $p);
        $row = $q->lockForUpdate()->firstOrFail();
        abort_unless($row->version === $version, 409, 'project_participation_changed');
        $q->update(['workspace_shared' => $enabled, 'version' => $row->version + 1, 'updated_at' => now()]);
        $this->audit($w, 'project.workspace_sharing.changed', ['project_id' => $p, 'enabled' => $enabled]);
    }

    /** @return array<string,mixed> */
    public function teams(string $w): array
    {
        $this->authorizeTeams($w);
        $teams = $this->table('project_teams', $w)->orderBy('name')->limit(100)->get()->map(function ($team) use ($w) {
            return ['id' => $team->id, 'name' => $team->name, 'active' => $team->active, 'version' => $team->version, 'members' => $this->table('project_team_members', $w)->where('team_id', $team->id)->whereNull('revoked_at')->join('users', 'users.id', '=', 'project_team_members.user_id')->get(['users.id', 'users.name'])->all(), 'projects' => $this->table('project_team_grants', $w)->where('team_id', $team->id)->whereNull('revoked_at')->get(['project_id', 'role'])->all()];
        })->all();

        return ['items' => $teams, 'people' => DB::table('workspace_memberships')->where('tenant_id', $this->context->tenantId())->where('workspace_id', $w)->where('access_status', 'active')->join('users', 'users.id', '=', 'workspace_memberships.user_id')->orderBy('name')->limit(200)->get(['users.id', 'users.name'])->all(), 'projects' => app(Projects::class)->active($w)->orderBy('name')->limit(200)->get(['id', 'name'])->all()];
    }

    /** @param array<string,mixed> $data */
    public function team(string $w, ?string $id, string $action, array $data): void
    {
        $this->lock($w);
        $this->authorizeTeams($w);
        if ($id === null) {
            abort_unless($action === 'create', 422);
            abort_if($this->table('project_teams', $w)->count() >= 100, 422, 'workspace_team_limit');
            $id = (string) Str::uuid();
            DB::table('project_teams')->insert(['id' => $id, 'tenant_id' => $this->context->tenantId(), 'workspace_id' => $w, 'name' => $data['name'], 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($w, 'team.created', ['team_id' => $id]);

            return;
        }
        $q = $this->table('project_teams', $w)->where('id', $id);
        $team = $q->lockForUpdate()->firstOrFail();
        abort_unless($team->version === $data['version'], 409, 'team_changed');
        if (in_array($action, ['rename', 'activate', 'deactivate'])) {
            $q->update($action === 'rename' ? ['name' => $data['name']] : ['active' => $action === 'activate']);
        } elseif (in_array($action, ['add_member', 'remove_member'])) {
            $user = (int) $data['user_id'];
            abort_unless(DB::table('workspace_memberships')->where('tenant_id', $this->context->tenantId())->where('workspace_id', $w)->where('user_id', $user)->where('access_status', 'active')->exists(), 404);
            $this->upsertTeam($w, $id, 'project_team_members', ['user_id' => $user], $action === 'remove_member');
        } else {
            abort_unless(in_array($action, ['assign_project', 'remove_project']), 422);
            $this->scope->get('ai_projects', $w, $data['project_id']);
            $this->upsertTeam($w, $id, 'project_team_grants', ['project_id' => $data['project_id']], $action === 'remove_project', $data['role'] ?? 'member');
        }
        $q->increment('version');
        $q->update(['updated_at' => now()]);
        $this->audit($w, 'team.'.$action, ['team_id' => $id, ...array_intersect_key($data, array_flip(['user_id', 'project_id', 'role']))]);
    }

    /** @param array<string,mixed> $keys */
    private function upsertTeam(string $w, string $team, string $table, array $keys, bool $remove, ?string $role = null): void
    {
        abort_unless($role === null || in_array($role, ['member', 'manager'], true), 422);
        $q = $this->table($table, $w)->where('team_id', $team)->where($keys);
        $row = $q->first();
        $values = ['revoked_at' => $remove ? now() : null, 'updated_at' => now(), ...($role ? ['role' => $role] : [])];
        if ($row) {
            $q->update([...$values, 'version' => $row->version + 1]);
        } elseif (! $remove) {
            abort_if($this->table($table, $w)->where('team_id', $team)->count() >= 200, 422, 'team_grant_limit');
            DB::table($table)->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->context->tenantId(), 'workspace_id' => $w, 'team_id' => $team, ...$keys, ...$values, 'created_at' => now()]);
        }
    }
}
