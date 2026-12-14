<?php

namespace App\Platform\AI;

use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Project managers are explicit workspace members; no installation/vendor bypass. */
final class ProjectAccess
{
    public function __construct(private Scope $scope) {}

    public function canManage(string $w, string $project): bool
    {
        $this->scope->get('ai_projects', $w, $project);

        return app(Participation::class)->role($w, $project) === 'manager';
    }

    public function authorizeManage(string $w, string $project): void
    {
        abort_unless($this->canManage($w, $project), 403, 'project_management_required');
    }

    public function grantManager(string $w, string $project, int $user, bool $enabled): void
    {
        Operator::authorize();
        $participation = app(Participation::class);
        $participation->lock($w);
        $this->scope->get('ai_projects', $w, $project);
        abort_unless(DB::table('workspace_memberships')->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $w)->where('user_id', $user)->exists(), 404);
        $q = $this->scope->table('ai_project_managers', $w)->where('project_id', $project)->where('user_id', $user);
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $this->scope->insert('ai_configuration_events', $w, ['project_id' => $project, 'actor_id' => app(TenantContext::class)->userId(), 'action' => $enabled ? 'manager.granted' : 'manager.revoked', 'data' => Scope::json(['user_id' => $user])]);
        if (! $enabled) {
            $q->update(['revoked_at' => now()]);
            // Removing management does not discard independently granted read/use access.
            DB::table('project_participants')->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $w)->where('project_id', $project)->where('user_id', $user)->whereNull('revoked_at')->whereIn('origin', ['legacy_management', 'legacy_workspace_snapshot'])->update(['role' => 'member', 'version' => DB::raw('version+1'), 'updated_at' => now()]);

            return;
        }
        $participation->grant($w, $project, $user, 'manager', 'legacy_management');
        if ($q->exists()) {
            $q->update(['revoked_at' => null, 'granted_by' => app(TenantContext::class)->userId()]);

            return;
        }
        $this->scope->insert('ai_project_managers', $w, ['project_id' => $project, 'user_id' => $user, 'granted_by' => app(TenantContext::class)->userId()]);
    }
}
