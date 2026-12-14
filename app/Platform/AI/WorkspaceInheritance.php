<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Only inheritance is accepted from the manager. Protected profile fields are copied server-side. */
final class WorkspaceInheritance
{
    public function __construct(private Scope $s, private Profiles $profiles, private WorkspaceContext $context) {}

    /** Current authorized inheritance for readers; no draft, Core text, or edit grant.
     * @return array<string,mixed> */
    public function view(string $w, string $project): array
    {
        $p = $this->s->get('ai_projects', $w, $project);
        $config = $this->profiles->configuration($this->s->get('ai_profiles', $w, $p->published_profile));
        $selection = $this->context->select($w, $config);
        if ($selection['manifest'] === null) {
            return ['enabled' => false, 'sections' => [], 'version' => null, 'can_edit' => false];
        }
        $version = $this->context->version($w, $selection['manifest']['version_id']);
        $included = array_column($selection['manifest']['sections'], 'id');

        return ['enabled' => true, 'version' => $version['number'], 'sections' => array_values(array_filter($version['sections'], fn ($section) => in_array($section['id'], $included, true))), 'can_edit' => false];
    }

    /** @param array<string,mixed> $selection
     * @return array<string,mixed> */
    public function configure(string $w, string $project, string $expected, array $selection, string $key): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $project);
        $selection = WorkspaceContext::inheritance($selection);
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key) === 1, 422, 'idempotency_key_required');

        return DB::transaction(function () use ($w, $project, $expected, $selection, $key) {
            $p = $this->s->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
            $actor = app(TenantContext::class)->userId();
            $hash = hash('sha256', Scope::json([$expected, $selection]));
            $prior = $this->s->table('ai_configuration_events', $w)->where('project_id', $project)->where('actor_id', $actor)->where('action', 'workspace_context.configured')->whereRaw("(data::jsonb)->>'mutation_key' = ?", [$key])->first();
            if ($prior) {
                $data = Scope::decode($prior->data);
                abort_unless(hash_equals($data['request_hash'], $hash), 409, 'workspace_context_key_conflict');

                return $data['result'];
            }
            abort_unless($p->published_profile === $expected, 409, 'assistant_configuration_changed');
            $config = $this->profiles->configuration($this->s->get('ai_profiles', $w, $expected));
            $config = [...$config, 'schema_version' => 2, 'workspace_context' => $selection];
            $this->context->select($w, $config);
            $id = $this->profiles->inheritanceDraft($w, $project, $selection);
            try {
                $this->profiles->publish($w, $project, $id);
                $result = ['activated' => true, 'profile_id' => $id];
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 422) {
                    throw $e;
                }
                $result = ['activated' => false, 'draft_profile_id' => $id, 'problem' => $e->getMessage()];
            }
            $this->s->insert('ai_configuration_events', $w, ['project_id' => $project, 'actor_id' => $actor, 'action' => 'workspace_context.configured', 'data' => Scope::json(['mutation_key' => $key, 'request_hash' => $hash, 'previous_profile_id' => $expected, 'result' => $result])]);

            return $result;
        });
    }
}
