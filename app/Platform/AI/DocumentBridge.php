<?php

namespace App\Platform\AI;

use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use League\CommonMark\CommonMarkConverter;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Public native-library boundary. Exposes user-facing content, never snapshots, kernels or provider state. */
final class DocumentBridge
{
    public function __construct(private Scope $scope, private Knowledge $knowledge) {}

    /** @return array{content:string,title:string,run_id:string,document_requested:bool} */
    public function completedResponse(string $w, string $project, string $conversation, string $message, ?string $selection = null): array
    {
        $this->knowledge->conversation($w, $project, $conversation);
        abort_if($this->managedOrigin($w, $project, $conversation), 403, 'managed_document_release_unavailable');
        $m = $this->scope->table('ai_messages', $w)->where('conversation_id', $conversation)->where('id', $message)->where('role', 'assistant')->firstOrFail();
        $r = $this->scope->get('ai_runs', $w, $m->run_id);
        abort_unless($r->project_id === $project && $r->conversation_id === $conversation, 404);
        abort_unless(RunDelivery::state($r->state, $r->error_code) === 'completed' && ! $r->cancel_requested, 409, 'response_not_completed');
        abort_if($r->provider === 'gemini' && $r->native_search_requested, 422, 'grounded_result_document_reuse_unavailable');
        $refs = $this->responseReferences($w, $project, $conversation, $r->id);
        $projected = app(RichResponseProjection::class)->project($m->content);
        if ($selection !== null) {
            $rendered = html_entity_decode(strip_tags((string) (new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]))->convert($projected['content'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $normalize = fn (string $text) => trim(preg_replace('/\s+/u', ' ', $text));
            if ($projected['rich']) {
                // Rich DOM selection has no stable raw JSON offsets. Admit only one exact readable occurrence.
                abort_unless($normalize($selection) !== '' && substr_count($normalize($rendered), $normalize($selection)) === 1, 422, 'document_selection_not_in_response');
            } else {
                abort_unless($normalize($selection) !== '' && (str_contains($m->content, $selection) || str_contains($normalize($rendered), $normalize($selection))), 422, 'document_selection_not_in_response');
            }
        }
        $content = $selection ?? $projected['content'];
        if ($refs) {
            $content .= "\n\n---\n\n## Sources / Fontes\n\n".implode("\n", array_map(fn ($v) => '- '.$v, array_slice(array_values($refs), 0, 64)));
        }
        $title = mb_substr(trim(preg_replace('/[#*`_\r\n]+/u', ' ', $selection ?? $projected['content'])), 0, 80) ?: 'Document';

        return ['content' => $content, 'title' => $title, 'run_id' => $r->id, 'document_requested' => is_array(Scope::decode(Crypt::decryptString($r->snapshot))['document_intent'] ?? null)];
    }

    /** @return array<string,string> Live source checks precede every derived export. */
    private function responseReferences(string $w, string $project, string $conversation, string $run): array
    {
        $refs = [];
        foreach ($this->scope->table('ai_events', $w)->where('run_id', $run)->where('type', 'citation.added')->get() as $e) {
            $d = Scope::decode($e->data);
            $title = preg_replace('/[\r\n\[\]<>]/u', ' ', mb_substr($d['title'] ?? 'Source', 0, 200));
            if (($d['kind'] ?? null) === 'web' && is_string($d['url'] ?? null) && preg_match('~\Ahttps?://[^\s<>]+\z~', $d['url'])) {
                $refs[$d['url']] = $title.' — '.$d['url'];
            } elseif (($d['kind'] ?? null) === 'document' && isset($d['source_version'],$d['page'])) {
                $this->knowledge->source($w, $project, $d['source_version'], $conversation);
                $refs[$d['source_version'].':'.$d['page']] = $title.(in_array($d['coverage']['page_unit'] ?? '', ['logical_text_segment', 'word_text_segment'], true) ? ' · segment ' : ' · p. ').(int) $d['page'];
            }
        }

        return $refs;
    }

    /** Visible response only. No credentials, snapshot instructions or provider state cross this boundary.
     * @return array{title:string,content:string,completed:bool}
     */
    public function workingResponse(string $w, string $project, string $run): array
    {
        $r = $this->scope->get('ai_runs', $w, $run);
        abort_unless($r->project_id === $project, 404);
        $this->knowledge->conversation($w, $project, $r->conversation_id);
        abort_if($this->managedOrigin($w, $project, $r->conversation_id), 403, 'managed_document_release_unavailable');
        abort_if($r->provider === 'gemini' && $r->native_search_requested, 422, 'grounded_result_document_reuse_unavailable');
        $snapshot = Scope::decode(Crypt::decryptString($r->snapshot));
        abort_unless(is_array($snapshot['document_intent'] ?? null), 422, 'document_not_requested');

        $completed = RunDelivery::state($r->state, $r->error_code) === 'completed' && ! $r->cancel_requested;
        abort_unless($completed || (! $r->cancel_requested && in_array($r->state, ['queued', 'running'], true)), 409, 'document_generation_incomplete');
        abort_if($completed && trim($r->output) === '', 422, 'document_generation_empty');

        $refs = $this->responseReferences($w, $project, $r->conversation_id, $r->id);
        $projected = app(RichResponseProjection::class)->project((string) $r->output);
        $content = $projected['content'];
        if ($completed && $projected['rich'] && $refs) {
            $content .= "\n\n---\n\n## Sources / Fontes\n\n".implode("\n", array_map(fn ($v) => '- '.$v, array_slice(array_values($refs), 0, 64)));
        }

        return ['title' => mb_substr($snapshot['document_intent']['title'], 0, 160), 'content' => $content, 'completed' => $completed];
    }

    /** @return list<array{id:string,title:string}> */
    public function conversations(string $w, string $project): array
    {
        $this->scope->get('ai_projects', $w, $project);

        return array_map(fn ($c) => ['id' => $c['id'], 'title' => $c['title']], app(Conversations::class)->listing($w, $project));
    }

    /** @return array{conversation_id:string,message_id:?string}|null */
    public function runOrigin(string $w, string $project, string $run): ?array
    {
        $r = $this->scope->get('ai_runs', $w, $run);
        if ($r->project_id !== $project || ! $this->canOpenOrigin($w, $project, $r->conversation_id)) {
            return null;
        }

        return ['conversation_id' => $r->conversation_id, 'message_id' => $this->scope->table('ai_messages', $w)->where('run_id', $run)->where('role', 'assistant')->value('id')];
    }

    public function managedOrigin(string $w, string $project, string $conversation): bool
    {
        return (bool) $this->scope->table('ai_conversations', $w)->where('project_id', $project)
            ->where('id', $conversation)->value('managed_workspace');
    }

    public function canOpenOrigin(string $w, string $project, string $conversation): bool
    {
        try {
            $this->knowledge->conversation($w, $project, $conversation);

            return true;
        } catch (HttpException|RecordNotFoundException) {
            return false;
        }
    }

    /** @return array<string,mixed> */
    public function upload(string $w, string $project, UploadedFile $file): array
    {
        $id = $this->knowledge->upload($w, $project, $file, 'library', null);
        $s = $this->scope->get('ai_sources', $w, $id);

        return ['id' => $id, 'name' => $s->name, 'mime' => $s->mime, 'checksum' => $s->checksum];
    }

    /** @return array<string,mixed> */
    public function source(string $w, string $project, string $id): array
    {
        $s = $this->knowledge->source($w, $project, $id, null);
        abort_unless($s->kind === 'library', 404);

        return ['id' => $s->id, 'name' => $s->name, 'mime' => $s->mime, 'checksum' => $s->checksum, 'status' => $s->status, 'coverage' => Scope::decode($s->coverage)];
    }

    /** @return array{name:string,bytes:string} */
    public function read(string $w, string $project, string $id): array
    {
        $this->source($w, $project, $id);

        return $this->knowledge->download($w, $project, $id, null);
    }

    /** @return list<string> */
    public function matchingSources(string $w, string $project, string $query): array
    {
        $ids = $this->scope->table('ai_sources', $w)->where('project_id', $project)->where('kind', 'library')->whereIn('status', ['ready', 'partial'])->pluck('id');
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%';

        return array_values(array_map(fn ($id) => (string) $id, $this->scope->table('ai_chunks', $w)->where('project_id', $project)->whereIn('source_id', $ids)->where('content', 'ilike', $pattern)->distinct()->pluck('source_id')->all()));
    }

    /** Explicit immutable copy into a conversation or the existing knowledge indexing path. */
    public function exposeVersion(string $w, string $project, string $revision, string $name, string $bytes, string $extension, string $kind, ?string $conversation, ?string $logicalDocument = null): string
    {
        abort_unless(in_array($kind, ['attachment', 'knowledge'], true), 422);
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        if ($kind === 'knowledge') {
            app(ProjectAccess::class)->authorizeManage($w, $project);
        } else {
            abort_unless($conversation !== null && $conversation !== '', 422);
            $this->knowledge->conversation($w, $project, $conversation);
        }
        $existing = $this->scope->table('ai_sources', $w)->where('project_id', $project)->where('document_revision_id', $revision)->where('kind', $kind)->where('conversation_id', $conversation)->whereNull('detached_at')->first();
        if ($existing) {
            return $existing->id;
        }
        $id = $this->knowledge->store($w, $project, $name, $extension, $bytes, $kind, $conversation, $logicalDocument);
        $this->scope->table('ai_sources', $w)->where('id', $id)->update(['document_revision_id' => $revision]);

        return $id;
    }
}
