<?php

namespace App\Platform\Documents;

use App\Platform\AI\DocumentBridge;
use App\Platform\AI\Scope;
use App\Platform\AI\SourceCapacity;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use League\CommonMark\CommonMarkConverter;
use stdClass;

/** Community-native documents. Manual operations never resolve a credential or execute a provider. */
final class Library
{
    public function __construct(private Scope $scope, private DocumentBridge $bridge) {}

    private function project(string $w, string $project): void
    {
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        if (! $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->exists()) {
            $this->scope->insert('document_storage_accounts', $w, ['project_id' => $project, 'used_documents' => 0, 'used_bytes' => 0]);
        }
    }

    /** @return array<string,stdClass> */
    private function folderMap(string $w, string $project): array
    {
        return $this->scope->table('document_folders', $w)->where('project_id', $project)->get()->keyBy('id')->all();
    }

    /** @param array<string,stdClass> $map */
    private function folderActive(array $map, ?string $id, ?string $exclude = null): bool
    {
        $seen = [];
        while ($id !== null) {
            if (count($seen) >= 8 || isset($seen[$id]) || $id === $exclude || ! isset($map[$id]) || $map[$id]->trashed_at) {
                return false;
            }
            $seen[$id] = true;
            $id = $map[$id]->parent_id;
        }

        return true;
    }

    private function folder(string $w, string $project, ?string $id, ?string $exclude = null): void
    {
        abort_unless($this->folderActive($this->folderMap($w, $project), $id, $exclude), 422, 'document_folder_unavailable_or_cycle');
    }

    private function document(string $w, string $project, string $id, bool $trashed = false, bool $lock = false): stdClass
    {
        $this->scope->get('ai_projects', $w, $project);
        $q = $this->scope->table('project_documents', $w)->where('project_id', $project)->where('id', $id);
        if ($lock) {
            $q->lockForUpdate();
        }
        $d = $q->firstOrFail();
        abort_unless($d->visibility === 'project' || $d->created_by === app(TenantContext::class)->userId(), 404);
        if ($this->managed($w, $d)) {
            abort_unless($this->bridge->canOpenOrigin($w, $project, $d->managed_conversation_id ?? $d->origin_conversation_id), 404);
        }
        if (! $trashed) {
            abort_if($d->trashed_at || ! $this->folderActive($this->folderMap($w, $project), $d->folder_id), 404);
        }

        return $d;
    }

    private function managed(string $w, stdClass $d): bool
    {
        return $d->managed_conversation_id !== null || ($d->origin_conversation_id !== null && $this->bridge->managedOrigin($w, $d->project_id, $d->origin_conversation_id));
    }

    private function revision(string $w, string $project, string $document, string $id): stdClass
    {
        return $this->scope->table('document_revisions', $w)->where('project_id', $project)->where('document_id', $document)->where('id', $id)->firstOrFail();
    }

    private function title(string $title): string
    {
        $title = trim($title);
        Validator::make(['title' => $title], ['title' => ['required', 'string', 'max:160', 'not_regex:/[\x00-\x1f\x7f]/u']])->validate();

        return $title;
    }

    private function text(string $text): void
    {
        abort_unless(strlen($text) <= config('documents.max_text_bytes') && mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0"), 422, 'document_text_limit');
    }

    private function key(string $key): void
    {
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key) === 1, 422, 'document_request_key_required');
    }

    private function capacity(string $w, string $project, int $bytes): void
    {
        $used = (int) ($this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->value('used_bytes') ?? 0);
        abort_if($used + $bytes > config('documents.max_project_bytes'), 422, 'document_storage_limit');
    }

    private function expected(stdClass $d, int $version): void
    {
        abort_unless($d->lock_version === $version, 409, 'document_changed_in_another_tab');
    }

    /** @return array<string,mixed> */
    private function meta(string $w, stdClass $d): array
    {
        $r = $this->revision($w, $d->project_id, $d->id, $d->current_revision_id);
        $upload = $r->source_version ? $this->bridge->source($w, $d->project_id, $r->source_version) : null;

        return ['following_run' => (bool) $d->following_run, 'working_copy' => (bool) $d->working_copy, 'origin_run_id' => $d->origin_run_id, 'id' => $d->id, 'project_id' => $d->project_id, 'title' => $d->title, 'folder_id' => $d->folder_id, 'kind' => $d->kind, 'visibility' => $d->visibility, 'lock_version' => $d->lock_version, 'trashed_at' => $d->trashed_at, 'updated_at' => $d->updated_at, 'revision' => ['id' => $r->id, 'number' => $r->number, 'bytes' => $r->bytes, 'format' => $r->format], 'upload' => $upload ? array_intersect_key($upload, array_flip(['name', 'status', 'coverage'])) : null];
    }

    /** @return list<array{id:string,name:string,parent_id:?string}> */
    public function locations(string $w, string $project): array
    {
        $this->scope->get('ai_projects', $w, $project);
        $map = $this->folderMap($w, $project);
        $locations = [];
        foreach ($map as $f) {
            if ($this->folderActive($map, $f->id)) {
                $locations[] = ['id' => $f->id, 'name' => $f->name, 'parent_id' => $f->parent_id];
            }
        }

        return $locations;
    }

    /** @return array<string,mixed> */
    public function listing(string $w, string $project, ?string $folder, string $query, bool $trash): array
    {
        $this->scope->get('ai_projects', $w, $project);
        $map = $this->folderMap($w, $project);
        if (! $trash) {
            $this->folder($w, $project, $folder);
        }
        $q = $this->scope->table('project_documents', $w)->where('working_copy', false)->where('project_id', $project)->where(fn ($q) => $q->where('visibility', 'project')->orWhere('created_by', app(TenantContext::class)->userId()));
        if ($query !== '') {
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($query, 0, 200)).'%';
            $sources = $this->bridge->matchingSources($w, $project, $query);
            $q->where(function ($q) use ($pattern, $sources) {
                $q->where('title', 'ilike', $pattern)->orWhereIn('current_revision_id', function ($r) use ($pattern, $sources) {
                    $r->select('id')->from('document_revisions')->where(function ($r) use ($pattern, $sources) {
                        $r->where('search_text', 'ilike', $pattern)->orWhereIn('source_version', $sources);
                    });
                });
            });
        } elseif (! $trash) {
            $q->where('folder_id', $folder);
        }
        $docs = [];
        foreach ($q->orderByDesc('updated_at')->limit(100)->get() as $d) {
            $hidden = (bool) $d->trashed_at || ! $this->folderActive($map, $d->folder_id);
            if ($hidden !== $trash) {
                continue;
            }
            // A trashed upload's original is not made readable through a library listing.
            if ($trash) {
                $docs[] = ['id' => $d->id, 'title' => $d->title, 'folder_id' => $d->folder_id, 'kind' => $d->kind, 'visibility' => $d->visibility, 'lock_version' => $d->lock_version, 'trashed_at' => $d->trashed_at];
            } else {
                $docs[] = $this->meta($w, $d);
            }
        }

        return ['documents' => $docs, 'folders' => array_values($map), 'folder_id' => $folder, 'query' => $query, 'trash' => $trash, 'used_bytes' => (int) ($this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->value('used_bytes') ?? 0), 'limits' => ['documents' => config('documents.max_documents'), 'folders' => config('documents.max_folders'), 'revisions' => config('documents.max_revisions'), 'text_bytes' => config('documents.max_text_bytes'), 'project_bytes' => config('documents.max_project_bytes')]];
    }

    /** @return list<array{id:string,title:string}> */
    public function linkDirectory(string $workspace, string $project): array
    {
        $this->scope->get('ai_projects', $workspace, $project);
        $folders = $this->folderMap($workspace, $project);

        return array_values($this->scope->table('project_documents', $workspace)->where('project_id', $project)
            ->where('working_copy', false)->whereNull('trashed_at')
            ->where(fn ($query) => $query->where('visibility', 'project')->orWhere('created_by', app(TenantContext::class)->userId()))
            ->orderBy('title')->orderBy('id')->get(['id', 'title', 'folder_id'])
            ->filter(fn ($document) => $this->folderActive($folders, $document->folder_id))
            ->map(fn ($document) => ['id' => (string) $document->id, 'title' => (string) $document->title])->all());
    }

    /** Live document ACL for a link, with no content, revisions or storage access.
     * @return array{id:string,title:string} */
    public function linkReference(string $workspace, string $project, string $id): array
    {
        $document = $this->document($workspace, $project, $id);
        abort_if($document->working_copy, 404);

        return ['id' => (string) $document->id, 'title' => (string) $document->title];
    }

    /** @return array{id:string,title:string,revision:string}|null */
    public function chatSourceChoice(string $w, string $project, string $id): ?array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'documents');
        $d = $this->document($w, $project, $id);
        if ($d->working_copy || $d->current_revision_id === null) {
            return null;
        }
        $r = $this->revision($w, $project, $id, $d->current_revision_id);
        if (! in_array($r->format, ['markdown', 'text/plain', 'text/markdown'], true) || $r->bytes < 1) {
            return null;
        }

        return ['id' => $id, 'title' => $r->title, 'revision' => $r->id];
    }

    /** @return array{title:string,text:string,sha256:string} */
    public function chatSourceExcerpt(string $w, string $project, string $id, string $revision): array
    {
        $choice = $this->chatSourceChoice($w, $project, $id);
        abort_if($choice === null, 404, 'chat_crm_document_unavailable');
        abort_unless($choice['revision'] === $revision, 409, 'chat_crm_document_changed');
        $d = $this->document($w, $project, $id);
        $r = $this->revision($w, $project, $id, $revision);
        $bytes = $this->read($w, $d, $r)['bytes'];
        abort_unless(mb_check_encoding($bytes, 'UTF-8') && ! str_contains($bytes, "\0") && trim($bytes) !== '', 422, 'chat_crm_document_unavailable');

        return ['title' => $r->title, 'text' => mb_strcut($bytes, 0, 12000, 'UTF-8'), 'sha256' => hash('sha256', $bytes)];
    }

    /** @return array<string,mixed> */
    public function view(string $w, string $project, string $id, ?string $revision = null, bool $lock = false): array
    {
        $d = $this->document($w, $project, $id, lock: $lock);
        $r = $this->revision($w, $project, $id, $revision ?? $d->current_revision_id);
        $read = $this->read($w, $d, $r);
        $origin = $d->origin_run_id ? $this->bridge->runOrigin($w, $project, $d->origin_run_id) : null;
        if ($d->origin_conversation_id && $this->bridge->canOpenOrigin($w, $project, $d->origin_conversation_id)) {
            $origin = ['conversation_id' => $d->origin_conversation_id, 'message_id' => $d->origin_message_id];
        }

        if ($d->managed_conversation_id !== null) {
            $origin = ['conversation_id' => $d->managed_conversation_id, 'message_id' => null];
        }

        $folders = $this->folderMap($w, $project);
        $location = [];
        $cursor = $d->folder_id;
        while ($cursor !== null) {
            $location[] = ['id' => $cursor, 'name' => $folders[$cursor]->name];
            $cursor = $folders[$cursor]->parent_id;
        }

        return [...$this->meta($w, $d), 'location' => array_reverse($location), 'selected_revision' => ['id' => $r->id, 'number' => $r->number, 'title' => $r->title, 'reason' => $r->reason, 'created_at' => $r->created_at], 'content' => $d->kind === 'editable' || in_array($r->format, ['text/plain', 'text/markdown'], true) ? $read['bytes'] : null, 'read_only' => $d->kind !== 'editable' || $r->id !== $d->current_revision_id, 'origin' => $origin, 'versions' => $this->scope->table('document_revisions', $w)->where('project_id', $project)->where('document_id', $id)->orderByDesc('number')->get(['id', 'number', 'title', 'reason', 'created_at', 'bytes'])];
    }

    /** Public metadata-only context boundary. Referencing never publishes or reads a private draft.
     * @return array<string,mixed> */
    public function contextReference(string $w, string $project, string $id, string $revision, bool $shared): array
    {
        $d = $this->document($w, $project, $id);
        abort_if($d->working_copy || ($shared && $d->visibility !== 'project'), 422, 'context_reference_requires_shared_document');
        $r = $this->revision($w, $project, $id, $revision);

        return ['document_id' => $d->id, 'revision_id' => $r->id, 'visibility' => $d->visibility];
    }

    /** Metadata-only provenance for memory; sharing a document does not expose a private origin.
     * @return array{run_id:?string,message_id:?string}|null */
    public function memoryOrigin(string $w, string $project, string $id, string $revision, bool $shared): ?array
    {
        $this->contextReference($w, $project, $id, $revision, $shared);
        $d = $this->document($w, $project, $id);
        if ($d->origin_run_id !== null) {
            abort_unless($this->bridge->runOrigin($w, $project, $d->origin_run_id) !== null, 404);

            return ['run_id' => $d->origin_run_id, 'message_id' => null];
        }
        if ($d->origin_conversation_id !== null) {
            abort_unless($this->bridge->canOpenOrigin($w, $project, $d->origin_conversation_id), 404);

            return ['run_id' => null, 'message_id' => $d->origin_message_id];
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function create(string $w, string $project, array $data, string $key): array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'documents');

        return DB::transaction(function () use ($w, $project, $data, $key) {
            $this->key($key);
            $this->project($w, $project);
            $title = $this->title($data['title']);
            $content = $data['content'] ?? '';
            $this->text($content);
            $folder = $data['folder_id'] ?? null;
            $this->folder($w, $project, $folder);
            $origin = $data['origin'] ?? null;
            $visibility = $data['visibility'] ?? 'project';
            abort_unless(in_array($visibility, ['project', 'private'], true), 422);
            $working = (bool) ($data['working_copy'] ?? false);
            abort_if($working && $visibility !== 'private', 422);
            $managed = $data['managed_conversation'] ?? null;
            if ($managed !== null) {
                abort_unless($working && $origin === null
                    && $this->bridge->managedOrigin($w, $project, $managed)
                    && $this->bridge->canOpenOrigin($w, $project, $managed), 403);
            }
            $identity = [$project, $title, $content, $folder, $origin, $visibility];
            if ($managed !== null) {
                $identity[] = ['managed_conversation' => $managed];
            }
            if (isset($data['origin_run_id'])) {
                $identity[] = $data['origin_run_id'];
            }
            $hash = hash('sha256', Scope::json($identity));
            $existing = $this->scope->table('project_documents', $w)->where('created_by', app(TenantContext::class)->userId())->where('creation_key', $key)->first();
            if ($existing) {
                abort_unless($existing->project_id === $project && hash_equals($existing->creation_hash, $hash), 409, 'document_request_conflict');

                return $this->view($w, $project, $existing->id);
            }
            abort_if((int) $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->value('used_documents') >= config('documents.max_documents'), 422, 'document_count_limit');
            $this->capacity($w, $project, strlen($content));
            $id = $this->scope->insert('project_documents', $w, ['following_run' => (bool) ($data['following_run'] ?? false), 'origin_run_id' => $data['origin_run_id'] ?? null, 'working_copy' => $working, 'project_id' => $project, 'folder_id' => $folder, 'title' => $title, 'kind' => 'editable', 'visibility' => $visibility, 'created_by' => app(TenantContext::class)->userId(), 'creation_key' => $key, 'creation_hash' => $hash, 'origin_conversation_id' => $origin['conversation_id'] ?? null, 'origin_message_id' => $origin['message_id'] ?? null, 'managed_conversation_id' => $managed]);
            $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->increment('used_documents');
            $this->writeRevision($w, $project, $id, $title, $content, $data['revision_reason'] ?? 'created', $key);

            return $this->view($w, $project, $id);
        });
    }

    /** @return array<string,mixed> */
    public function fromResponse(string $w, string $project, string $conversation, string $message, ?string $title, ?string $folder, string $key, bool $draft = false, ?string $selection = null): array
    {
        $body = $this->bridge->completedResponse($w, $project, $conversation, $message, $selection);
        if ($draft && $selection === null) {
            if ($body['document_requested']) {
                return $this->fromRun($w, $project, $body['run_id'], $key);
            }
            $existing = $this->scope->table('project_documents', $w)->where('project_id', $project)->where('created_by', app(TenantContext::class)->userId())->where('origin_run_id', $body['run_id'])->first();
            if ($existing) {
                return $this->view($w, $project, $existing->id);
            }
        }

        return $this->create($w, $project, ['title' => $title ?? $body['title'], 'content' => $body['content'], 'folder_id' => $folder, 'origin' => ['conversation_id' => $conversation, 'message_id' => $message], 'visibility' => $draft ? 'private' : 'project', 'working_copy' => $draft], $key);
    }

    /** @return array<string,mixed> */
    public function fromRun(string $w, string $project, string $run, string $key): array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'documents');

        return DB::transaction(function () use ($w, $project, $run, $key) {
            $this->key($key);
            $this->project($w, $project);
            $body = $this->bridge->workingResponse($w, $project, $run);
            $existing = $this->scope->table('project_documents', $w)->where('project_id', $project)->where('created_by', app(TenantContext::class)->userId())->where('origin_run_id', $run)->lockForUpdate()->first();
            if ($existing) {
                $this->document($w, $project, $existing->id);
                if ($existing->following_run && $body['completed']) {
                    $this->writeRevision($w, $project, $existing->id, $existing->title, $body['content'], 'generated', 'generated-'.$run);
                    $this->scope->table('project_documents', $w)->where('id', $existing->id)->update([
                        'following_run' => false, 'lock_version' => $existing->lock_version + 1,
                    ]);
                }

                return $this->view($w, $project, $existing->id);
            }

            return $this->create($w, $project, [
                'title' => $body['title'], 'content' => $body['content'], 'visibility' => 'private',
                'working_copy' => true, 'following_run' => ! $body['completed'], 'origin_run_id' => $run,
                'revision_reason' => $body['completed'] ? 'generated' : 'generated_preview',
            ], $key);
        });
    }

    private function writeRevision(string $w, string $project, string $document, string $title, string $content, string $reason, string $key): void
    {
        $this->text($content);
        $this->capacity($w, $project, strlen($content));
        $number = 1 + (int) $this->scope->table('document_revisions', $w)->where('document_id', $document)->max('number');
        abort_if($number > config('documents.max_revisions'), 422, 'document_revision_limit');
        $object = app(TenantContext::class)->tenantId().'/'.$w.'/projects/'.$project.'/documents/'.$document.'/'.Str::uuid().'.md';
        abort_unless(Storage::disk(config('documents.disk'))->put($object, $content) === true, 503, 'private_storage_unavailable');
        $id = $this->scope->insert('document_revisions', $w, ['project_id' => $project, 'document_id' => $document, 'number' => $number, 'title' => $title, 'format' => 'markdown', 'object_key' => $object, 'source_version' => null, 'search_text' => $content, 'checksum' => hash('sha256', $content), 'bytes' => strlen($content), 'created_by' => app(TenantContext::class)->userId(), 'reason' => $reason, 'mutation_key' => $key]);
        $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->increment('used_bytes', strlen($content));
        $this->scope->table('project_documents', $w)->where('id', $document)->update(['current_revision_id' => $id, 'title' => $title, 'updated_at' => now()]);
    }

    /** @return array<string,mixed> */
    public function save(string $w, string $project, string $id, int $expected, string $title, string $content, string $key, string $reason = 'autosave'): array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'documents');

        return DB::transaction(function () use ($w, $project, $id, $expected, $title, $content, $key, $reason) {
            $this->key($key);
            $this->project($w, $project);
            $d = $this->document($w, $project, $id, false, true);
            abort_unless($d->kind === 'editable', 422, 'uploaded_file_is_not_editable');
            $title = $this->title($title);
            $existing = $this->scope->table('document_revisions', $w)->where('document_id', $id)->where('mutation_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->checksum, hash('sha256', $content)) && $existing->title === $title, 409, 'document_request_conflict');
                abort_unless($existing->id === $d->current_revision_id, 409, 'document_changed_in_another_tab');

                return $this->view($w, $project, $id);
            }
            $this->expected($d, $expected);
            $this->text($content);
            $current = $this->revision($w, $project, $id, $d->current_revision_id);
            if ($d->following_run || ! hash_equals($current->checksum, hash('sha256', $content)) || $d->title !== $title) {
                $this->writeRevision($w, $project, $id, $title, $content, $reason, $key);
                $this->scope->table('project_documents', $w)->where('id', $id)->update(['lock_version' => $d->lock_version + 1, 'following_run' => false]);
            }

            return $this->view($w, $project, $id);
        });
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function organize(string $w, string $project, string $id, int $expected, array $data): array
    {
        return DB::transaction(function () use ($w, $project, $id, $expected, $data) {
            $this->project($w, $project);
            $d = $this->document($w, $project, $id, true, true);
            abort_if($this->managed($w, $d), 403, 'managed_document_release_unavailable');
            $this->expected($d, $expected);
            $update = ['lock_version' => $d->lock_version + 1, 'updated_at' => now()];
            if (($data['save_to_documents'] ?? false) || ($data['share_to_project'] ?? false)) {
                abort_unless($d->created_by === app(TenantContext::class)->userId(), 403);
                abort_if($d->following_run, 409, 'document_generation_incomplete');
                $update['working_copy'] = false;
            }
            if ($data['share_to_project'] ?? false) {
                abort_unless($d->created_by === app(TenantContext::class)->userId(), 403);
                $update['visibility'] = 'project';
            }
            if (array_key_exists('title', $data)) {
                $update['title'] = $this->title($data['title']);
            }
            if (array_key_exists('folder_id', $data)) {
                $this->folder($w, $project, $data['folder_id']);
                $update['folder_id'] = $data['folder_id'];
            }
            if (isset($data['trash'])) {
                $update['trashed_at'] = $data['trash'] ? now() : null;
                if (! $data['trash']) {
                    $this->folder($w, $project, array_key_exists('folder_id', $data) ? $data['folder_id'] : $d->folder_id);
                }
            }
            $this->scope->table('project_documents', $w)->where('id', $id)->update($update);

            return ['id' => $id, 'lock_version' => $update['lock_version']];
        });
    }

    /** @return array<string,mixed> */
    public function restoreVersion(string $w, string $project, string $id, string $revision, int $expected, string $key): array
    {
        $d = $this->document($w, $project, $id);
        abort_unless($d->kind === 'editable', 422, 'uploaded_file_is_not_editable');
        $r = $this->revision($w, $project, $id, $revision);
        $this->assertFinalRevision($d, $r);
        $body = $this->read($w, $d, $r);

        return $this->save($w, $project, $id, $expected, $r->title, $body['bytes'], $key, 'restore');
    }

    /** @return array<string,mixed> */
    public function duplicate(string $w, string $project, string $id, string $title, ?string $folder, string $key): array
    {
        return DB::transaction(function () use ($w, $project, $id, $title, $folder, $key) {
            $this->key($key);
            $this->project($w, $project);
            $d = $this->document($w, $project, $id);
            abort_if($this->managed($w, $d), 403, 'managed_document_release_unavailable');
            abort_if($d->following_run, 409, 'document_generation_incomplete');
            $r = $this->revision($w, $project, $id, $d->current_revision_id);
            $body = $this->read($w, $d, $r);
            if ($d->kind === 'upload') {
                $this->folder($w, $project, $folder);
                $this->capacity($w, $project, strlen($body['bytes']));
                $hash = hash('sha256', Scope::json([$id, $title, $folder, $r->id]));
                $existing = $this->scope->table('project_documents', $w)->where('created_by', app(TenantContext::class)->userId())->where('creation_key', $key)->first();
                if ($existing) {
                    abort_unless(hash_equals($existing->creation_hash, $hash), 409, 'document_request_conflict');

                    return $this->view($w, $project, $existing->id);
                }
                abort_if((int) $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->value('used_documents') >= config('documents.max_documents'), 422, 'document_count_limit');
                $new = $this->uploadRecord($w, $project, ['name' => $title, 'mime' => $r->format, 'id' => $r->source_version, 'checksum' => $r->checksum], $body['bytes'], $folder, $key, $hash);

                return $this->view($w, $project, $new);
            }

            return $this->create($w, $project, ['title' => $title, 'content' => $body['bytes'], 'folder_id' => $folder, 'origin' => $d->origin_conversation_id ? ['conversation_id' => $d->origin_conversation_id, 'message_id' => $d->origin_message_id] : null, 'visibility' => $d->visibility], $key);
        });
    }

    /** @return array{name:string,bytes:string,format:string} */
    private function read(string $w, stdClass $d, stdClass $r): array
    {
        if ($r->source_version) {
            $read = $this->bridge->read($w, $d->project_id, $r->source_version);

            return [...$read, 'format' => $r->format];
        }
        $prefix = app(TenantContext::class)->tenantId().'/'.$w.'/projects/'.$d->project_id.'/documents/'.$d->id.'/';
        abort_unless(is_string($r->object_key) && str_starts_with($r->object_key, $prefix), 404);
        $disk = Storage::disk(config('documents.disk'));
        abort_unless($disk->exists($r->object_key) && $disk->size($r->object_key) === $r->bytes && $r->bytes <= config('documents.max_text_bytes'), 404);
        $bytes = $disk->get($r->object_key);
        abort_unless(hash_equals($r->checksum, hash('sha256', $bytes)), 409, 'document_integrity_failed');

        return ['name' => $r->title.'.md', 'bytes' => $bytes, 'format' => $r->format];
    }

    /** @return array{name:string,bytes:string,mime:string} */
    public function export(string $w, string $project, string $id, string $revision, string $format): array
    {
        $d = $this->document($w, $project, $id);
        abort_if($this->managed($w, $d), 403, 'managed_document_release_unavailable');
        $r = $this->revision($w, $project, $id, $revision);
        $this->assertFinalRevision($d, $r);
        $read = $this->read($w, $d, $r);
        if ($d->kind === 'upload') {
            abort_unless($format === 'original', 422, 'uploaded_file_is_not_editable');

            return ['name' => $read['name'], 'bytes' => $read['bytes'], 'mime' => 'application/octet-stream'];
        }
        if (in_array($format, ['pdf', 'docx'], true)) {
            return [
                'name' => $r->title.'.'.$format,
                'bytes' => app(RevisionExport::class)->convert($read['bytes'], $format),
                'mime' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ];
        }
        abort_unless(in_array($format, ['md', 'txt'], true), 422);
        $bytes = $read['bytes'];
        if ($format === 'txt') {
            $html = (string) (new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]))->convert($bytes);
            $html = preg_replace_callback('/<a\b[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/si', fn ($m) => strip_tags($m[2]).' ('.$m[1].')', $html);
            $html = preg_replace('~</(?:p|h[1-6]|li|pre|blockquote|ul|ol)>~i', "\n", $html);
            $bytes = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'))."\n";
        }

        return ['name' => $r->title.'.'.$format, 'bytes' => $bytes, 'mime' => $format === 'md' ? 'text/markdown; charset=UTF-8' : 'text/plain; charset=UTF-8'];
    }

    private function assertFinalRevision(stdClass $d, stdClass $r): void
    {
        abort_if($d->following_run || ($d->origin_run_id !== null && in_array($r->reason, ['created', 'generated_preview'], true)), 409, 'document_generation_incomplete');
    }

    /** A library original cannot bypass document/folder trash through a source download endpoint. */
    public function authorizeSource(string $w, string $project, string $source): void
    {
        $map = $this->folderMap($w, $project);
        $ids = $this->scope->table('document_revisions', $w)->where('project_id', $project)->where('source_version', $source)->pluck('document_id');
        foreach ($this->scope->table('project_documents', $w)->where('project_id', $project)->whereIn('id', $ids)->whereNull('trashed_at')->get() as $d) {
            if ($this->folderActive($map, $d->folder_id)) {
                return;
            }
        }
        abort(404);
    }

    /** @return array<string,mixed> */
    public function upload(string $w, string $project, UploadedFile $file, ?string $folder, string $key): array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'documents');

        return DB::transaction(function () use ($w, $project, $file, $folder, $key) {
            $this->key($key);
            $this->project($w, $project);
            abort_unless($file->getSize() <= SourceCapacity::fileBytes(strtolower($file->getClientOriginalExtension())), 422, 'unsupported_or_oversized_source');
            $bytes = file_get_contents($file->getRealPath());
            abort_unless(is_string($bytes), 422);
            $hash = hash('sha256', Scope::json([$project, $folder, $file->getClientOriginalName(), hash('sha256', $bytes)]));
            $existing = $this->scope->table('project_documents', $w)->where('created_by', app(TenantContext::class)->userId())->where('creation_key', $key)->first();
            if ($existing) {
                abort_unless($existing->project_id === $project && hash_equals($existing->creation_hash, $hash), 409, 'document_request_conflict');

                return $this->view($w, $project, $existing->id);
            }
            $this->folder($w, $project, $folder);
            $this->capacity($w, $project, strlen($bytes));
            abort_if((int) $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->value('used_documents') >= config('documents.max_documents'), 422, 'document_count_limit');
            $m = $this->bridge->upload($w, $project, $file);
            abort_unless(hash_equals($m['checksum'], hash('sha256', $bytes)), 409, 'document_integrity_failed');
            $id = $this->uploadRecord($w, $project, $m, $bytes, $folder, $key, $hash);

            return $this->view($w, $project, $id);
        });
    }

    /** @param array<string,mixed> $m */
    private function uploadRecord(string $w, string $project, array $m, string $bytes, ?string $folder, string $key, string $hash): string
    {
        $title = $this->title($m['name']);
        $id = $this->scope->insert('project_documents', $w, ['project_id' => $project, 'folder_id' => $folder, 'title' => $title, 'kind' => 'upload', 'created_by' => app(TenantContext::class)->userId(), 'creation_key' => $key, 'creation_hash' => $hash]);
        $revision = $this->scope->insert('document_revisions', $w, ['project_id' => $project, 'document_id' => $id, 'number' => 1, 'title' => $title, 'format' => $m['mime'], 'source_version' => $m['id'], 'object_key' => null, 'search_text' => $m['mime'] === 'text/plain' ? $bytes : '', 'checksum' => $m['checksum'], 'bytes' => strlen($bytes), 'created_by' => app(TenantContext::class)->userId(), 'reason' => 'upload', 'mutation_key' => $key]);
        $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->increment('used_documents');
        $this->scope->table('document_storage_accounts', $w)->where('project_id', $project)->increment('used_bytes', strlen($bytes));
        $this->scope->table('project_documents', $w)->where('id', $id)->update(['current_revision_id' => $revision]);

        return $id;
    }

    public function expose(string $w, string $project, string $id, string $revision, string $kind, ?string $conversation): string
    {
        return DB::transaction(function () use ($w, $project, $id, $revision, $kind, $conversation) {
            $d = $this->document($w, $project, $id);
            abort_if($this->managed($w, $d), 403, 'managed_document_release_unavailable');
            $r = $this->revision($w, $project, $id, $revision);
            $read = $this->read($w, $d, $r);
            abort_unless(! $d->working_copy, 422, 'save_document_before_attaching');
            abort_unless($kind !== 'knowledge' || $d->visibility === 'project', 422, 'save_document_to_project_before_publishing');
            if ($d->kind === 'upload') {
                $original = $this->bridge->source($w, $project, $r->source_version);
                abort_unless(in_array($original['status'], ['ready', 'partial'], true), 422, $original['status'] === 'failed' ? 'document_upload_preparation_failed' : 'document_upload_preparation_pending');
            }
            abort_unless($r->format === 'application/pdf' || trim($read['bytes']) !== '', 422, 'document_has_no_text');
            $extension = match ($r->format) {
                'application/pdf' => 'pdf', 'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => $d->kind === 'editable' ? 'md' : 'txt'
            };

            return $this->bridge->exposeVersion($w, $project, $r->id, $r->title.' (v'.$r->number.').'.$extension, $read['bytes'], $extension, $kind, $conversation, $d->id);
        });
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function folderWrite(string $w, string $project, ?string $id, array $data): array
    {
        return DB::transaction(function () use ($w, $project, $id, $data) {
            $this->project($w, $project);
            $map = $this->folderMap($w, $project);
            $name = isset($data['name']) ? $this->title($data['name']) : ($id ? ($map[$id]->name ?? '') : null);
            if ($name !== null) {
                abort_unless(! str_contains($name, '/') && ! str_contains($name, '\\') && ! in_array($name, ['.', '..'], true), 422, 'invalid_folder_name');
            }
            if ($id) {
                $row = $this->scope->table('document_folders', $w)->where('project_id', $project)->where('id', $id)->lockForUpdate()->firstOrFail();
                $parent = array_key_exists('parent_id', $data) ? $data['parent_id'] : $row->parent_id;
            } else {
                abort_if(count($map) >= config('documents.max_folders'), 422, 'document_folder_limit');
                $parent = $data['parent_id'] ?? null;
            }
            $this->folder($w, $project, $parent, $id);
            $candidate = $id ?? (string) Str::uuid();
            $map[$candidate] = (object) ['parent_id' => $parent];
            foreach (array_keys($map) as $start) {
                $seen = [];
                $cursor = $start;
                while ($cursor !== null) {
                    abort_if(isset($seen[$cursor]) || count($seen) >= 8 || ! isset($map[$cursor]), 422, 'document_folder_depth_limit');
                    $seen[$cursor] = true;
                    $cursor = $map[$cursor]->parent_id;
                }
            }
            $values = ['name' => $name, 'parent_id' => $parent, 'updated_at' => now()];
            if (isset($data['trash'])) {
                $values['trashed_at'] = $data['trash'] ? now() : null;
            }
            if ($id) {
                $this->scope->table('document_folders', $w)->where('id', $id)->update($values);
            } else {
                $id = $this->scope->insert('document_folders', $w, ['project_id' => $project, 'created_by' => app(TenantContext::class)->userId(), ...$values]);
            }

            return ['id' => $id];
        });
    }
}
