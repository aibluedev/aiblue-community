<?php

namespace App\Platform\AI;

use App\Platform\Products\TenantCapacity;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;

final class Projects
{
    public function __construct(private Scope $scope) {}

    public function active(string $workspace): Builder
    {
        return $this->scope->table('ai_projects', $workspace)->whereNull('ai_projects.archived_at');
    }

    /** @return array{projects: list<\stdClass>, archivePage: ?array{current: int, last: int}} */
    public function listing(string $workspace, bool $archived, string $search, int $page): array
    {
        $query = $archived
            ? $this->scope->table('ai_projects', $workspace)->whereNotNull('ai_projects.archived_at')
            : $this->active($workspace);
        $query->select(['id', 'name', 'archived_at'])
            ->selectRaw("COALESCE(public.platform_project_role(tenant_id,workspace_id,id) = 'manager', false) AS can_archive");
        if ($search !== '') {
            $query->where('name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%');
        }

        if (! $archived) {
            return ['projects' => array_values($query->orderBy('created_at')->orderBy('id')->get()->all()), 'archivePage' => null];
        }

        $results = $query->orderByDesc('archived_at')->orderBy('id')->paginate(20, page: $page);

        /** @var list<\stdClass> $items */
        $items = array_values($results->items());

        return ['projects' => $items, 'archivePage' => ['current' => $results->currentPage(), 'last' => $results->lastPage()]];
    }

    /** @return list<array{id:string,name:string}> */
    public function directory(string $workspace): array
    {
        return array_values($this->scope->table('ai_projects', $workspace)->whereNull('archived_at')
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn ($project) => ['id' => (string) $project->id, 'name' => (string) $project->name])->all());
    }

    /** @param array<string, mixed> $data */
    public function brand(string $w, string $id, array $data): void
    {
        Operator::authorize();
        $project = $this->scope->table('ai_projects', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_if($data['budget_limit'] < $project->budget_used + $project->budget_reserved, 422, 'budget_below_current_usage');
        $this->scope->table('ai_projects', $w)->where('id', $id)->update(['name' => $data['title'], 'brand' => Scope::json(array_intersect_key($data, array_flip(['title', 'theme', 'mark']))), 'budget_limit' => $data['budget_limit'], 'updated_at' => now()]);
    }

    public function archive(string $w, string $id, bool $archive): void
    {
        app(ProjectAccess::class)->authorizeManage($w, $id);
        $capacity = app(TenantCapacity::class);
        $capacity->lock();
        $query = $this->scope->table('ai_projects', $w)->where('id', $id);
        $project = (clone $query)->lockForUpdate()->firstOrFail();
        if (($project->archived_at !== null) === $archive) {
            return;
        }
        $attributes = ['archived_at' => $archive ? now() : null, 'updated_at' => now()];
        if (! $archive) {
            $capacity->admit('projects');
            // A newer active default may have been created while this project was archived.
            if ($project->is_default && $this->scope->table('ai_projects', $w)->whereNull('archived_at')->where('is_default', true)->where('default_owner_id', $project->default_owner_id)->exists()) {
                $attributes += ['is_default' => false, 'default_owner_id' => null];
            }
        }
        $query->update($attributes);
        $this->scope->insert('ai_configuration_events', $w, ['project_id' => $id, 'actor_id' => app(TenantContext::class)->userId(), 'action' => $archive ? 'project.archived' : 'project.unarchived', 'data' => '{}']);
    }

    /** @return array{id: string, name: string} */
    public function navigation(string $workspace, string $project): array
    {
        $record = $this->scope->get('ai_projects', $workspace, $project);

        return ['id' => (string) $record->id, 'name' => (string) $record->name];
    }

    public function assertActive(string $w, string $id): void
    {
        abort_if($this->scope->get('ai_projects', $w, $id)->archived_at !== null, 422, 'project_archived');
    }

    /** @return list<array{id:string,name:string}> Active projects visible to the verified actor. */
    public function activeChoices(string $workspace): array
    {
        return array_values($this->scope->table('ai_projects', $workspace)->whereNull('archived_at')->orderBy('name')->orderBy('id')
            ->get(['id', 'name'])->map(fn ($project) => ['id' => $project->id, 'name' => $project->name])->all());
    }

    public function basic(string $w): string
    {
        return app(Profiles::class)->basic($w);
    }

    public function conversation(string $w, string $project, string $title, bool $managedWorkspace = false, bool $scoped = false): string
    {
        $this->scope->get('ai_projects', $w, $project);

        return $this->scope->insert('ai_conversations', $w, ['project_id' => $project, 'title' => $title, 'created_by' => app(TenantContext::class)->userId(), 'managed_workspace' => $managedWorkspace, 'scoped_execution' => $scoped]);
    }
}
