<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use stdClass;

/** Actor-private working pointers; all content versions are immutable encrypted profiles. Never publishes. */
final class InstructionDrafts
{
    public function __construct(private Scope $scope, private Profiles $profiles) {}

    private function authorize(string $w, string $project, string $kind): void
    {
        abort_unless(in_array($kind, ['guided', 'advanced', 'assistant'], true), 404);
        app(ProjectAccess::class)->authorizeManage($w, $project);
        if ($kind === 'advanced') {
            Operator::authorize();
        }
    }

    private function row(string $w, string $project, string $kind): stdClass
    {
        $this->authorize($w, $project, $kind);
        $p = $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $q = $this->scope->table('ai_instruction_drafts', $w)->where('project_id', $project)->where('created_by', app(TenantContext::class)->userId())->where('kind', $kind);
        $row = (clone $q)->lockForUpdate()->first();
        if ($row) {
            return $row;
        }
        $id = $this->scope->insert('ai_instruction_drafts', $w, ['project_id' => $project, 'created_by' => app(TenantContext::class)->userId(), 'kind' => $kind, 'profile_id' => $p->published_profile, 'base_profile_id' => $p->published_profile, 'title' => $p->name]);

        return $this->scope->get('ai_instruction_drafts', $w, $id);
    }

    /** @return array<string,mixed> */
    private function view(string $w, stdClass $row): array
    {
        $profile = $this->scope->get('ai_profiles', $w, $row->profile_id);
        $configuration = $this->profiles->configuration($profile);
        if ($row->kind === 'guided') {
            $configuration = array_intersect_key($configuration, array_flip(['goal', 'tone', 'language', 'knowledge', 'web_search']));
        }
        if ($row->kind === 'assistant') {
            $configuration = ['name' => $row->title ?? $this->scope->get('ai_projects', $w, $row->project_id)->name, ...array_intersect_key($configuration, array_flip(AssistantConfiguration::FIELDS))];
        }
        $versions = $this->scope->table('ai_profiles', $w)->where('project_id', $row->project_id);
        if (in_array($row->kind, ['guided', 'assistant'], true)) {
            $versions->where('requires_operator', false);
        }

        return ['id' => $row->id, 'kind' => $row->kind, 'lock_version' => $row->lock_version, 'profile_id' => $profile->id, 'profile_version' => $profile->version, 'digest' => $profile->digest, 'configuration' => $configuration, 'versions' => $versions->orderByDesc('version')->limit(200)->get(['id', 'version', 'digest']), 'published' => false, 'base_profile_id' => $row->base_profile_id ?? $this->scope->get('ai_projects', $w, $row->project_id)->published_profile, 'legacy_default_candidate' => AssistantConfiguration::legacyCandidate($this->profiles->configuration($profile)['instructions']), 'legacy_acceptance_candidate' => AssistantConfiguration::withoutAcceptanceDirective($this->profiles->configuration($profile)['goal']) !== $this->profiles->configuration($profile)['goal'], 'acceptance_clean_goal' => AssistantConfiguration::withoutAcceptanceDirective($this->profiles->configuration($profile)['goal']), 'neutral_default' => AssistantConfiguration::NEUTRAL];
    }

    /** @return array<string,mixed> */
    public function open(string $w, string $project, string $kind): array
    {
        return DB::transaction(fn () => $this->view($w, $this->row($w, $project, $kind)));
    }

    /** @param array<string,mixed> $configuration
     * @return array<string,mixed>
     */
    public function save(string $w, string $project, string $kind, int $expected, array $configuration, string $key): array
    {
        return DB::transaction(function () use ($w, $project, $kind, $expected, $configuration, $key) {
            abort_unless(preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key) === 1, 422, 'idempotency_key_required');
            $row = $this->row($w, $project, $kind);
            $hash = hash('sha256', Scope::json($configuration));
            if ($row->mutation_key === $key) {
                abort_unless(hash_equals($row->mutation_hash, $hash), 409, 'instruction_draft_key_conflict');

                return $this->view($w, $row);
            }
            abort_unless($expected === $row->lock_version, 409, 'instruction_draft_changed');
            if ($kind === 'assistant') {
                Validator::make($configuration, ['name' => ['required', 'string', 'max:100']])->validate();
                $active = $this->scope->get('ai_projects', $w, $project);
                abort_unless($active->published_profile === ($row->base_profile_id ?? $active->published_profile), 409, 'assistant_configuration_changed');
            }
            // Identical accepted content does not create needless immutable revisions.
            $current = $this->view($w, $row);
            if (Scope::json($current['configuration']) === Scope::json($configuration)) {
                return $current;
            }
            $profile = $kind === 'assistant' ? $this->profiles->assistantDraft($w, $project, $configuration) : ($kind === 'advanced' ? $this->profiles->advanced($w, $project, $configuration) : $this->profiles->guided($w, $project, $configuration));
            $this->scope->table('ai_instruction_drafts', $w)->where('id', $row->id)->update(['title' => $kind === 'assistant' ? $configuration['name'] : $row->title, 'profile_id' => $profile, 'lock_version' => $row->lock_version + 1, 'mutation_key' => $key, 'mutation_hash' => $hash, 'updated_at' => now()]);

            return $this->view($w, $this->scope->get('ai_instruction_drafts', $w, $row->id));
        });
    }

    /** Explicitly start from current active instructions; prior encrypted versions remain available.
     * @return array<string,mixed> */
    public function reloadActive(string $w, string $project, int $expected): array
    {
        return DB::transaction(function () use ($w, $project, $expected) {
            $row = $this->row($w, $project, 'assistant');
            abort_unless($row->lock_version === $expected, 409, 'instruction_draft_changed');
            $active = $this->scope->get('ai_projects', $w, $project);
            $this->scope->table('ai_instruction_drafts', $w)->where('id', $row->id)->update(['profile_id' => $active->published_profile, 'base_profile_id' => $active->published_profile, 'title' => $active->name, 'lock_version' => $row->lock_version + 1, 'mutation_key' => null, 'mutation_hash' => null, 'updated_at' => now()]);

            return $this->view($w, $this->scope->get('ai_instruction_drafts', $w, $row->id));
        });
    }

    /** An authorized historical version can be loaded into the editor; saving/restoring creates another version.
     * @return array<string,mixed>
     */
    public function version(string $w, string $project, string $kind, string $profile): array
    {
        $this->authorize($w, $project, $kind);
        $p = $this->scope->get('ai_profiles', $w, $profile);
        abort_unless($p->project_id === $project, 404);
        if ($p->requires_operator) {
            Operator::authorize();
        }
        $configuration = $this->profiles->configuration($p);

        if ($kind === 'assistant') {
            return ['name' => $this->scope->get('ai_projects', $w, $project)->name, ...array_intersect_key($configuration, array_flip(AssistantConfiguration::FIELDS))];
        }

        return $kind === 'guided' ? array_intersect_key($configuration, array_flip(['goal', 'tone', 'language', 'knowledge', 'web_search'])) : $configuration;
    }
}
