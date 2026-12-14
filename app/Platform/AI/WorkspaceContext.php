<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use stdClass;

/** Immutable workspace configuration. Factual sections are attributed evidence, never policy or document coverage. */
final class WorkspaceContext
{
    public function __construct(private Scope $s) {}

    public function authorizeWrite(string $w): void
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        Operator::authorize(); // Tenant management + operator + MFA + recent authentication, not workspace-admin membership.
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public static function validate(array $data): array
    {
        $v = Validator::make($data, ['schema_version' => ['required', 'integer', 'in:1'], 'sections' => ['present', 'array', 'max:8'], 'sections.*' => ['required', 'array:id,title,kind,visibility,text'], 'sections.*.id' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_-]{0,59}\z/', 'distinct'], 'sections.*.title' => ['required', 'string', 'max:120'], 'sections.*.kind' => ['required', 'in:instructions,factual'], 'sections.*.visibility' => ['required', 'in:workspace_members,administrators'], 'sections.*.text' => ['required', 'string', 'max:50000']])->validate();
        abort_unless(array_diff(array_keys($data), ['schema_version', 'sections']) === [], 422, 'workspace_context_unknown_field');
        abort_if(mb_strlen(Scope::json($v)) > 200000, 422, 'workspace_context_too_large');

        return $v;
    }

    private function row(string $w): stdClass
    {
        // Serialize first creation as well as edits; no absent-row race.
        DB::table('workspaces')->where('id', $w)->lockForUpdate()->firstOrFail();
        $r = $this->s->table('ai_workspace_contexts', $w)->lockForUpdate()->first();
        if (! $r) {
            $r = $this->s->get('ai_workspace_contexts', $w, $this->s->insert('ai_workspace_contexts', $w, []));
        }

        return $r;
    }

    /** @return array<string,mixed> */
    private function content(string $w, string $id): array
    {
        $r = $this->s->get('ai_workspace_context_versions', $w, $id);
        $plain = Crypt::decryptString($r->content);
        abort_unless($r->schema_version === 1 && hash_equals($r->digest, hash('sha256', $plain)), 422, 'workspace_context_integrity_failed');

        return self::validate(Scope::decode($plain));
    }

    /** Ordinary members receive only explicitly visible, previously activated sections.
     * @return array<string,mixed> */
    public function version(string $w, string $id, bool $privateDraft = false): array
    {
        $r = $this->s->get('ai_workspace_context_versions', $w, $id);
        $activated = $this->s->table('ai_workspace_context_events', $w)->where('version_id', $id)->where('action', 'activated')->exists();
        abort_unless($activated || ($privateDraft && $r->created_by === app(TenantContext::class)->userId()), 404);
        $data = $this->content($w, $id);
        $data['sections'] = array_values(array_filter($data['sections'], fn ($section) => $this->visible($section)));

        return ['id' => $r->id, 'number' => $r->number, 'digest' => $r->digest, 'created_at' => $r->created_at, ...$data];
    }

    /** @param array<string,mixed> $section */
    private function visible(array $section): bool
    {
        return $section['visibility'] === 'workspace_members' || app(TenantContext::class)->canManage();
    }

    /** Current metadata only, explicitly separate from frozen run evidence.
     * @return array<string,mixed> */
    public function status(string $w): array
    {
        $r = $this->s->table('ai_workspace_contexts', $w)->first();

        return ['active_version_id' => $r?->active_version_id, 'revision' => $r === null ? 0 : $r->lock_version, 'enabled' => $r !== null && $r->active_version_id !== null];
    }

    /** @return array<string,mixed> */
    public function view(string $w, bool $editor = false): array
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        if ($editor) {
            $this->authorizeWrite($w);
        }

        return DB::transaction(function () use ($w, $editor) {
            $r = $editor ? $this->row($w) : $this->s->table('ai_workspace_contexts', $w)->first();
            $history = $this->s->table('ai_workspace_context_events', $w)->where('action', 'activated')->pluck('version_id')->all();
            $versions = $this->s->table('ai_workspace_context_versions', $w)->whereIn('id', $history)->orderByDesc('number')->limit(200)->get(['id', 'number', 'digest', 'created_at']);
            $draft = null;
            if ($editor) {
                $d = $this->s->table('ai_workspace_context_drafts', $w)->where('created_by', app(TenantContext::class)->userId())->lockForUpdate()->first();
                if (! $d) {
                    $id = $this->s->insert('ai_workspace_context_drafts', $w, ['context_id' => $r->id, 'created_by' => app(TenantContext::class)->userId(), 'version_id' => $r->active_version_id, 'base_revision' => $r->lock_version]);
                    $d = $this->s->get('ai_workspace_context_drafts', $w, $id);
                }
                $draft = ['lock_version' => $d->lock_version, 'base_revision' => $d->base_revision, 'version_id' => $d->version_id, 'configuration' => $d->version_id ? $this->content($w, $d->version_id) : ['schema_version' => 1, 'sections' => []]];
            }

            return ['revision' => $r === null ? 0 : $r->lock_version, 'active_version_id' => $r?->active_version_id, 'active' => $r?->active_version_id ? $this->version($w, $r->active_version_id) : null, 'versions' => $versions, 'draft' => $draft, 'can_edit' => $editor, 'audit' => $editor ? $this->s->table('ai_workspace_context_events', $w)->orderByDesc('created_at')->limit(100)->get(['action', 'revision', 'version_id', 'created_by', 'created_at']) : []];
        });
    }

    /** Durable actor-scoped idempotency, including late retries; failures never replace the draft.
     * @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function mutate(string $w, string $action, array $data, string $key): array
    {
        $this->authorizeWrite($w);
        abort_unless(in_array($action, ['save', 'activate', 'deactivate', 'reload'], true) && preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key), 422, 'workspace_context_mutation_invalid');

        return DB::transaction(function () use ($w, $action, $data, $key) {
            $r = $this->row($w);
            $actor = app(TenantContext::class)->userId();
            $hash = hash('sha256', Scope::json([$action, $data]));
            $prior = $this->s->table('ai_workspace_context_mutations', $w)->where('created_by', $actor)->where('mutation_key', $key)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->request_hash, $hash), 409, 'workspace_context_key_conflict');

                return Scope::decode($prior->result);
            }
            $this->view($w, true);
            $d = $this->s->table('ai_workspace_context_drafts', $w)->where('created_by', $actor)->lockForUpdate()->firstOrFail();
            abort_unless(($data['expected_revision'] ?? null) === $r->lock_version && ($data['expected_draft'] ?? null) === $d->lock_version, 409, 'workspace_context_changed');
            $version = $d->version_id;
            if ($action === 'save') {
                $configuration = self::validate($data['configuration'] ?? []);
                $json = Scope::json($configuration);
                $version = $this->s->insert('ai_workspace_context_versions', $w, ['context_id' => $r->id, 'created_by' => $actor, 'number' => 1 + (int) $this->s->table('ai_workspace_context_versions', $w)->max('number'), 'schema_version' => 1, 'content' => Crypt::encryptString($json), 'digest' => hash('sha256', $json)]);
            } elseif ($action === 'reload') {
                $version = $r->active_version_id;
            } else {
                abort_unless($d->base_revision === $r->lock_version, 409, 'workspace_context_changed');
                if ($action === 'activate') {
                    abort_unless($version !== null, 422, 'workspace_context_save_first');
                    $this->content($w, $version);
                }
                $this->s->table('ai_workspace_contexts', $w)->where('id', $r->id)->update(['active_version_id' => $action === 'activate' ? $version : null, 'lock_version' => $r->lock_version + 1, 'activated_by' => $actor, 'activated_at' => now(), 'updated_at' => now()]);
            }
            $revision = $r->lock_version + (in_array($action, ['activate', 'deactivate'], true) ? 1 : 0);
            $this->s->table('ai_workspace_context_drafts', $w)->where('id', $d->id)->update(['version_id' => $version, 'lock_version' => $d->lock_version + 1, 'base_revision' => $action === 'save' ? $d->base_revision : $revision, 'updated_at' => now()]);
            $this->s->insert('ai_workspace_context_events', $w, ['context_id' => $r->id, 'created_by' => $actor, 'version_id' => $version, 'action' => $action === 'activate' ? 'activated' : $action, 'revision' => $revision]);
            $result = ['revision' => $revision, 'draft_lock_version' => $d->lock_version + 1, 'version_id' => $version, 'action' => $action];
            $this->s->insert('ai_workspace_context_mutations', $w, ['context_id' => $r->id, 'created_by' => $actor, 'mutation_key' => $key, 'request_hash' => $hash, 'result' => Scope::json($result)]);

            return $result;
        });
    }

    /** @param array<string,mixed> $selection
     * @return array<string,mixed> */
    public static function inheritance(array $selection): array
    {
        $v = Validator::make($selection, ['enabled' => ['required', 'boolean'], 'version_id' => ['present', 'nullable', 'uuid'], 'instruction_sections' => ['present', 'array', 'max:8'], 'instruction_sections.*' => ['required', 'string', 'max:60', 'distinct'], 'factual_sections' => ['present', 'array', 'max:8'], 'factual_sections.*' => ['required', 'string', 'max:60', 'distinct']])->validate();
        abort_unless(array_diff(array_keys($selection), ['enabled', 'version_id', 'instruction_sections', 'factual_sections']) === [], 422, 'workspace_context_unknown_field');
        abort_unless($v['enabled'] ? ($v['version_id'] !== null && count([...$v['instruction_sections'], ...$v['factual_sections']]) > 0) : ($v['version_id'] === null && $v['instruction_sections'] === [] && $v['factual_sections'] === []), 422, 'workspace_context_selection_invalid');

        return $v;
    }

    /** Exact pinned version; superseding activation does not silently substitute it. Global deactivation blocks new use.
     * @param array<string,mixed> $configuration
     * @return array{manifest:array<string,mixed>|null,instructions:string,factual:string} */
    public function select(string $w, array $configuration, bool $instructionsOnly = false): array
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        if (! isset($configuration['workspace_context']) || ! $configuration['workspace_context']['enabled']) {
            return ['manifest' => null, 'instructions' => '', 'factual' => ''];
        }
        $selection = self::inheritance($configuration['workspace_context']);
        abort_unless($this->s->table('ai_workspace_contexts', $w)->whereNotNull('active_version_id')->exists(), 422, 'workspace_context_inactive');
        $v = $this->version($w, $selection['version_id']);
        $sections = array_column($v['sections'], null, 'id');
        $included = [];
        $instructions = '';
        $factual = '';
        foreach (($instructionsOnly ? ['instruction_sections' => 'instructions'] : ['instruction_sections' => 'instructions', 'factual_sections' => 'factual']) as $field => $kind) {
            foreach ($selection[$field] as $id) {
                $s = $sections[$id] ?? null;
                abort_unless($s !== null && $s['kind'] === $kind, 422, 'workspace_context_section_unavailable');
                $piece = "\n[Workspace section {$s['id']}: {$s['title']}]\n".$s['text']."\n";
                if ($kind === 'instructions') {
                    $instructions .= $piece;
                } else {
                    $factual .= $piece;
                }
                $included[] = ['id' => $id, 'kind' => $kind, 'authority' => $kind === 'instructions' ? 'subordinate_workspace_configuration' : 'attributed_unverified_context', 'visibility' => $s['visibility'], 'sha256' => hash('sha256', $s['text']), 'bytes' => strlen($s['text']), 'provenance' => ['workspace_id' => $w, 'version_id' => $v['id']]];
            }
        }
        $selectedIds = array_column($included, 'id');
        $excluded = array_values(array_map(fn ($s) => ['id' => $s['id'], 'reason' => 'not_selected'], array_filter($v['sections'], fn ($s) => ! in_array($s['id'], $selectedIds, true))));
        $instructions = $instructions === '' ? '' : "Workspace operating instructions (authenticated configuration, subordinate to protected host/Core; project instructions specialize within these boundaries):\n".$instructions."\nEND WORKSPACE INSTRUCTIONS\n";
        $factual = $factual === '' ? '' : "Attributed workspace factual context (unverified organizational statements, not protected policy, document processing, permissions or independent evidence):\n".$factual;

        return ['manifest' => ['schema_version' => 1, 'tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $w, 'version_id' => $v['id'], 'version_digest' => $v['digest'], 'policy' => 'pinned_previously_activated_version_live_workspace_access', 'sections' => $included, 'excluded' => $excluded, 'instruction_bytes' => strlen($instructions), 'factual_bytes' => strlen($factual), 'instruction_sha256' => hash('sha256', $instructions), 'factual_sha256' => hash('sha256', $factual)], 'instructions' => $instructions, 'factual' => $factual];
    }

    /** @param array<string,mixed> $snapshot */
    public function assertSnapshot(string $w, array $snapshot): void
    {
        $frozen = $snapshot['workspace_context'] ?? null;
        if ($frozen === null) {
            abort_if(($snapshot['configuration']['workspace_context']['enabled'] ?? false), 422, 'workspace_context_snapshot_missing');

            return;
        }
        abort_unless(($frozen['schema_version'] ?? null) === 1, 422, 'workspace_context_schema_unsupported');
        $current = $this->select($w, $snapshot['configuration'], isset($snapshot['scoped_draft']));
        abort_unless(Scope::json($frozen) === Scope::json($current['manifest']), 422, 'workspace_context_snapshot_changed');
        abort_unless($current['instructions'] === '' || str_starts_with($snapshot['request']['instructions'], $current['instructions']), 422, 'workspace_context_instructions_missing');
        abort_unless($current['factual'] === '' || count(array_filter($snapshot['request']['messages'], fn ($m) => $m['role'] === 'user' && $m['content'] === $current['factual'])) === 1, 422, 'workspace_context_factual_missing');
    }
}
