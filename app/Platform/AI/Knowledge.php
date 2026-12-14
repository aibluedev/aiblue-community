<?php

namespace App\Platform\AI;

use App\Contracts\NativeChatWorkspace;
use App\Jobs\ParseAISource;
use App\Platform\Connectors\ConnectorFailure;
use App\Platform\Connectors\Connectors;
use App\Platform\Connectors\ContentPolicy;
use App\Platform\Documents\Library;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class Knowledge
{
    public function __construct(private Scope $scope) {}

    public function upload(string $w, string $project, UploadedFile $file, string $kind, ?string $conversation): string
    {
        if ($kind === 'knowledge') {
            app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        }
        abort_unless($file->getSize() <= SourceCapacity::fileBytes(strtolower($file->getClientOriginalExtension())), 422, 'unsupported_or_oversized_source');
        $bytes = file_get_contents($file->getRealPath());
        abort_unless(is_string($bytes), 422);

        return $this->store($w, $project, $file->getClientOriginalName(), strtolower($file->getClientOriginalExtension()), $bytes, $kind, $conversation);
    }

    /** Public bounded source ingestion contract; library storage never implies retrieval publication. */
    public function store(string $w, string $project, string $name, string $extension, string $bytes, string $kind, ?string $conversation, ?string $logicalDocument = null): string
    {
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($kind, ['knowledge', 'attachment', 'library'], true), 422);
        if ($kind === 'knowledge') {
            app(ProjectAccess::class)->authorizeManage($w, $project);
        }
        if ($kind === 'attachment') {
            abort_unless($conversation !== null && $conversation !== '', 422, 'attachment_requires_conversation');
            $this->conversation($w, $project, $conversation);
        }
        app(SourceCapacity::class)->reserve($w, $project, strlen($bytes), null, $logicalDocument);
        abort_unless(in_array($extension, ['txt', 'md', 'pdf', 'doc', 'docx', 'csv', 'xls', 'xlsx', 'jpg', 'jpeg', 'png', 'webp'], true) && strlen($bytes) <= SourceCapacity::fileBytes($extension), 422, 'unsupported_or_oversized_source');
        if (in_array($extension, ['csv', 'xls', 'xlsx'], true)) {
            abort_unless($kind === 'attachment', 422, 'spreadsheet_chat_attachment_only');
        }
        $mime = $extension === 'pdf' ? 'application/pdf' : 'text/plain';
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $info = @getimagesizefromstring($bytes);
            $expected = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$extension];
            abort_unless($info && $info['mime'] === $expected && $info[0] > 0 && $info[1] > 0 && $info[0] <= 8000 && $info[1] <= 8000 && $info[0] * $info[1] <= 12000000, 422, 'invalid_image_or_dimension_limit');
            $mime = $expected;
        } elseif ($extension === 'pdf') {
            abort_unless(str_starts_with($bytes, '%PDF-'), 422, 'invalid_pdf_signature');
        } elseif (in_array($extension, ['xls', 'xlsx'], true)) {
            // Signatures admit private quarantine only; bounded structural checks run in the existing parser.
            abort_unless($extension === 'xls' ? str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") : str_starts_with($bytes, "PK\x03\x04"), 422, 'spreadsheet_invalid_format');
            $mime = $extension === 'xls' ? 'application/vnd.ms-excel' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        } elseif (in_array($extension, ['doc', 'docx'], true)) {
            // Structural validation is isolated in the parser; signatures only admit quarantine.
            abort_unless($extension === 'doc' ? str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") : str_starts_with($bytes, "PK\x03\x04"), 422, 'word_invalid_format');
            $mime = $extension === 'doc' ? 'application/msword' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        } else {
            abort_unless(mb_check_encoding($bytes, 'UTF-8') && ! str_contains($bytes, "\0") && strlen($bytes) <= SourceCapacity::value('text_bytes'), 422, 'invalid_or_oversized_text');
        }
        if ($extension === 'csv') {
            $mime = 'text/csv';
        }
        $ctx = app(TenantContext::class);
        $object = $ctx->tenantId().'/'.$w.'/sources/'.Str::uuid().'.bin';
        abort_unless(Storage::disk('local')->put($object, $bytes) === true, 503, 'private_storage_unavailable');
        $id = $this->scope->insert('ai_sources', $w, ['document_id' => $logicalDocument ?? (string) Str::uuid(), 'project_id' => $project, 'conversation_id' => $kind === 'attachment' ? $conversation : null, 'created_by' => $ctx->userId(), 'name' => mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', basename($name)), 0, 160), 'kind' => $kind, 'mime' => $mime, 'checksum' => hash('sha256', $bytes), 'status' => 'quarantined', 'coverage' => Scope::json(['parser' => 'pending', 'malware_scan' => 'not_available', 'message' => 'isolated_validation_pending']), 'object_key' => $object]);
        ParseAISource::dispatch($ctx->userId(), $ctx->tenantId(), $w, $id)->afterCommit();

        return $id;
    }

    public function retry(string $w, string $project, string $source): string
    {
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $s = $this->scope->get('ai_sources', $w, $source);
        $this->source($w, $project, $source, $s->conversation_id);
        abort_if(($s->connector_item_id ?? null) !== null, 422, 'connector_refresh_required');
        abort_unless($s->project_id === $project && $s->status === 'failed', 422, 'only_failed_source_can_be_reprocessed');
        if ($s->kind === 'knowledge') {
            app(ProjectAccess::class)->authorizeManage($w, $project);
        }
        app(SourceCapacity::class)->reserve($w, $project, 0, $s->object_key, $s->document_id ?? $s->id);
        $ctx = app(TenantContext::class);
        $id = $this->scope->insert('ai_sources', $w, ['document_id' => $s->document_id ?? $s->id, 'project_id' => $project, 'conversation_id' => $s->conversation_id, 'created_by' => $ctx->userId(), 'name' => $s->name, 'kind' => $s->kind, 'mime' => $s->mime, 'checksum' => $s->checksum, 'status' => 'quarantined', 'coverage' => Scope::json(['supersedes_source_version' => $source, 'malware_scan' => 'not_available']), 'object_key' => $s->object_key]);
        ParseAISource::dispatch($ctx->userId(), $ctx->tenantId(), $w, $id)->afterCommit();

        return $id;
    }

    /** @return array{task:string,max_hits:int,max_characters:int} */
    public function retrievalPlan(string $query): array
    {
        $broad = (bool) preg_match('/\b(compare|comparison|summari[sz]e|summary|overview|all|across|compar[ae]|comparação|resum[ao]|síntese|panorama|todos|todas)\b/ui', $query);

        return ['task' => $broad ? 'comparison_or_overview' : 'focused_lookup', 'max_hits' => min(64, SourceCapacity::value($broad ? 'retrieval_max_hits' : 'retrieval_min_hits')), 'max_characters' => SourceCapacity::value('context_characters')];
    }

    /** @return list<array{id:string,name:string,origin:string}> */
    public function composerSources(string $w, string $project): array
    {
        $this->scope->get('ai_projects', $w, $project);
        $sources = $this->retrievableSources($w, $project)->whereNull('website_id')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'connector_item_id', 'coverage']);

        $choices = [];
        foreach ($sources as $source) {
            $origin = $source->connector_item_id === null
                ? 'project'
                : (Scope::decode($source->coverage)['connector']['provider'] ?? null);
            if (in_array($origin, ['project', 'google_drive', 'github'], true)) {
                $choices[] = ['id' => (string) $source->id, 'name' => (string) $source->name, 'origin' => $origin];
            }
        }

        return $choices;
    }

    private function retrievableSources(string $w, string $project): Builder
    {
        $sources = $this->scope->table('ai_sources', $w)->where('project_id', $project)
            ->where('kind', 'knowledge')->whereNull('detached_at')->whereIn('status', ['ready', 'partial']);
        app(Websites::class)->eligible($sources, $w);
        app(Connectors::class)->eligible($sources, $w, $project);

        return $sources;
    }

    /** Authorized indexed lexical retrieval, bounded by task and context; never claims exhaustive analysis.
     * @param  list<string>|null  $sourceVersions  Limit retrieval to explicitly selected published versions.
     * @return array<int, array<string, mixed>>
     */
    public function retrieve(string $w, string $project, string $conversation, string $query, string $mode = 'retrieve', ?array $sourceVersions = null): array
    {
        $this->conversation($w, $project, $conversation);
        abort_unless($mode === 'retrieve', 422, 'analysis_requires_conversation_attachments');
        $sources = $this->retrievableSources($w, $project)->select('id');
        $sourceCache = [];
        if ($sourceVersions !== null) {
            if ($sourceVersions === []) {
                return [];
            }
            $sources->whereNull('website_id')->whereIn('id', $sourceVersions);
            abort_unless((clone $sources)->count() === count($sourceVersions), 404, 'knowledge_selection_unavailable');
            // Validate every explicit selection even if there are no lexical matches.
            foreach ($sourceVersions as $id) {
                $source = $this->source($w, $project, $id, $conversation);
                $sourceCache[$id] = [$source, $this->coverageSummary($source, Scope::decode($source->coverage))];
            }
        }
        $terms = array_values(array_filter(array_unique(preg_split('/[^\pL\pN]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: []), fn ($t) => mb_strlen($t) > 2));
        if (! $terms) {
            return [];
        }
        $search = implode(' | ', array_slice($terms, 0, 30));
        $plan = $this->retrievalPlan($query);
        $selected = $this->scope->table('ai_chunks', $w)->where('project_id', $project)->whereIn('source_id', $sources)->whereRaw("search_vector @@ to_tsquery('simple', ?)", [$search])->orderByRaw("ts_rank_cd(search_vector, to_tsquery('simple', ?)) DESC", [$search])->orderBy('source_id')->orderBy('page')->orderBy('position')->limit($plan['max_hits'])->get();
        $result = [];
        $characters = 0;
        foreach ($selected as $chunk) {
            $length = mb_strlen($chunk->content);
            if ($characters + $length > $plan['max_characters']) {
                break;
            }
            if (! isset($sourceCache[$chunk->source_id])) {
                $source = $this->source($w, $project, $chunk->source_id, $conversation);
                $sourceCache[$chunk->source_id] = [$source, $this->coverageSummary($source, Scope::decode($source->coverage))];
            }
            [$source, $summary] = $sourceCache[$chunk->source_id];
            $result[] = $this->evidence($chunk, $source, 'knowledge_excerpt', $summary);
            $characters += $length;
        }

        return $result;
    }

    /** A distinct analysis path: ALL extracted chunks, in source/page order. No 10k cutoff or search fallback.
     * @return array{evidence: array<int, array<string, mixed>>, coverage: array<int, array<string, mixed>>}
     */
    public function analysis(string $w, string $project, string $conversation): array
    {
        $sources = $this->attachments($w, $project, $conversation);
        $evidence = [];
        $coverage = [];
        $totalBytes = 0;
        // Bound the complete selected input before materializing chunks or serializing a snapshot.
        // This is a host working-set limit, not a tokenizer measurement or an upload restriction.
        foreach ($sources as $source) {
            $totalBytes += (int) $this->scope->table('ai_chunks', $w)->where('source_id', $source->id)->where('project_id', $project)->selectRaw('coalesce(sum(octet_length(content)),0) as bytes')->value('bytes');
        }
        SourceCapacity::assertAnalysisWorkingSet($totalBytes, (int) $sources->sum(fn ($source) => strlen($source->coverage)));
        foreach ($sources as $source) {
            abort_unless($source->status === 'ready', 422, $source->status === 'partial' ? 'document_extraction_incomplete_split_or_replace' : 'attachments_not_ready');
            $extraction = Scope::decode($source->coverage);
            $summary = $this->coverageSummary($source, $extraction);
            $chunks = $this->scope->table('ai_chunks', $w)->where('source_id', $source->id)->where('project_id', $project)->orderBy('page')->orderBy('position')->get();
            abort_if($chunks->isEmpty(), 422, 'document_has_no_text');
            $characters = 0;
            $pages = [];
            foreach ($chunks as $chunk) {
                $evidence[] = $this->evidence($chunk, $source, 'attachment_full_text', $summary);
                $characters += mb_strlen($chunk->content);
                $pages[] = $chunk->page;
            }
            $coverage[] = ['source_version' => $source->id, 'name' => $source->name, 'extraction' => $extraction, 'supplied_characters' => $characters, 'supplied_pages' => array_values(array_unique($pages)), 'supplied_chunks' => $chunks->count(), 'strategy' => 'all_extracted_text', 'analysis_verified' => false];
        }

        return ['evidence' => $evidence, 'coverage' => $coverage];
    }

    /** @return Collection<int, \stdClass> */
    public function attachments(string $w, string $project, string $conversation): Collection
    {
        $this->conversation($w, $project, $conversation);

        return $this->scope->table('ai_sources', $w)->where('project_id', $project)->where('kind', 'attachment')->where('conversation_id', $conversation)->whereNull('detached_at')->orderBy('created_at')->get();
    }

    public function conversation(string $w, string $project, string $conversation, bool $scoped = false): void
    {
        $row = $this->scope->get('ai_conversations', $w, $conversation);
        abort_unless($row->project_id === $project && (! $row->scoped_execution || $scoped), 404);
        abort_unless($row->created_by === app(TenantContext::class)->userId()
            || (app(TenantContext::class)->canManage() && ! app(ChatSkillRuntime::class)->conversationIsPrivate($w, $conversation)), 404);
        if (! $row->scoped_execution) {
            app(ScopedDrafts::class)->assertConversationAccess($w, $conversation);
        }
        abort_if($row->trashed_at !== null, 410, 'conversation_in_trash');
        if ($row->managed_workspace) {
            abort_unless(app()->bound(NativeChatWorkspace::class), 404);
            app(NativeChatWorkspace::class)->authorize($w, $project, $conversation);
        }
    }

    /** Recheck each distinct source once at this boundary, retaining all chunks.
     * No provider-authorization result is cached across calls or transactions.
     *
     * @param array<int,array<string,mixed>> $evidence */
    public function authorizeEvidence(string $w, string $project, string $conversation, array $evidence, bool $scoped = false): void
    {
        $this->conversation($w, $project, $conversation, $scoped);
        $seen = [];
        foreach ($evidence as $item) {
            if (($item['purpose'] ?? null) === 'crm_linked_document') {
                app(ChatCrm::class)->authorizeEvidence($w, $project, $item);

                continue;
            }
            abort_unless(is_string($item['source_version'] ?? null), 422, 'source_reference_invalid');
            $id = $item['source_version'];
            if (! isset($seen[$id])) {
                $seen[$id] = $this->source($w, $project, $id, $conversation);
            }
            // Deduplicate authorization only. Every supplied integrity reference
            // is still checked, including conflicting duplicates later in input.
            if (array_key_exists('source_sha256', $item)) {
                abort_unless(is_string($item['source_sha256']) && hash_equals($seen[$id]->checksum, $item['source_sha256']), 422, 'source_reference_integrity');
            }
            if (array_key_exists('chunk_id', $item) || array_key_exists('chunk_sha256', $item)) {
                abort_unless(is_string($item['chunk_id'] ?? null) && is_string($item['chunk_sha256'] ?? null), 422, 'source_reference_invalid');
                $chunk = $this->scope->get('ai_chunks', $w, $item['chunk_id']);
                abort_unless($chunk->project_id === $project && $chunk->source_id === $id && hash_equals($chunk->checksum, $item['chunk_sha256']) && hash_equals($chunk->checksum, hash('sha256', $chunk->content)), 422, 'source_reference_integrity');
                if (array_key_exists('text', $item)) {
                    abort_unless(is_string($item['text']) && hash_equals($chunk->content, $item['text']), 422, 'source_reference_integrity');
                }
            }
        }
    }

    public function source(string $w, string $project, string $source, ?string $conversation): \stdClass
    {
        $row = $this->scope->get('ai_sources', $w, $source);
        abort_unless($row->project_id === $project && ! $row->detached_at, 404);
        app(Websites::class)->authorizeSource($w, $row);
        try {
            app(Connectors::class)->authorizeSource($w, $row);
        } catch (ConnectorFailure $e) {
            abort(403, $e->getMessage());
        }
        if ($row->kind === 'library') {
            app(Library::class)->authorizeSource($w, $project, $source);
        }
        if ($row->kind === 'attachment') {
            abort_unless($conversation !== null && $row->conversation_id === $conversation, 404);
            $this->conversation($w, $project, $conversation);
        }

        return $row;
    }

    /** Read bounded private bytes while verified tenant context is still active, before response delivery.
     * @return array{name: string, bytes: string}
     */
    public function download(string $w, string $project, string $source, ?string $conversation): array
    {
        $row = $this->source($w, $project, $source, $conversation);
        if ($this->connectorDocument($row)) {
            abort_unless(in_array($row->status, ['ready', 'partial'], true), 422, 'connector_document_not_validated');
        }

        return $this->privateBytes($w, $row);
    }

    /** Queue-only preparation contract. Pending website versions cannot be downloaded by users. */
    public function preparationBytes(string $w, string $source): string
    {
        $row = $this->scope->get('ai_sources', $w, $source);
        if (($row->website_id ?? null) !== null) {
            app(Websites::class)->authorizePreparation($w, $row);

            return $this->privateBytes($w, $row)['bytes'];
        }
        if ($this->connectorDocument($row)) {
            return $this->privateBytes($w, $this->source($w, $row->project_id, $source, null))['bytes'];
        }

        return $this->download($w, $row->project_id, $source, $row->conversation_id)['bytes'];
    }

    private function connectorDocument(\stdClass $row): bool
    {
        return ($row->connector_item_id ?? null) !== null && isset(ContentPolicy::DRIVE_DOCUMENTS[$row->mime]);
    }

    /** @return array{name:string,bytes:string} */
    private function privateBytes(string $w, \stdClass $row): array
    {
        $prefix = app(TenantContext::class)->tenantId().'/'.$w.'/sources/';
        abort_unless(str_starts_with($row->object_key, $prefix), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($row->object_key) && $disk->size($row->object_key) <= SourceCapacity::fileBytes(match ($row->mime) {
            'text/csv' => 'csv', 'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx', 'application/pdf' => 'pdf', 'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'image/jpeg', 'image/png', 'image/webp' => 'png', default => 'txt',
        }), 404);
        $bytes = $disk->get($row->object_key);
        abort_unless(hash_equals($row->checksum, hash('sha256', $bytes)), 409, 'source_digest_mismatch');

        return ['name' => $row->name, 'bytes' => $bytes];
    }

    public function detach(string $w, string $project, string $conversation, string $source): void
    {
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $row = $this->source($w, $project, $source, $conversation);
        abort_unless($row->kind === 'attachment', 404);
        $chunks = $this->scope->table('ai_chunks', $w)->where('source_id', $source)->pluck('id');
        abort_if($this->scope->table('ai_retrievals', $w)->whereIn('chunk_id', $chunks)->exists(), 409, 'attachment_already_sent_retained_for_followup');
        $this->scope->table('ai_sources', $w)->where('id', $source)->update(['detached_at' => now()]);
    }

    /** Explicit admin promotion creates a separate project-visible version. Never changes the original ACL. */
    public function promote(string $w, string $project, string $conversation, string $source): string
    {
        app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        app(ProjectAccess::class)->authorizeManage($w, $project);
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $row = $this->source($w, $project, $source, $conversation);
        abort_unless($row->kind === 'attachment' && $row->status === 'ready', 422, 'only_ready_attachment_can_be_promoted');
        $existing = $this->scope->table('ai_sources', $w)->where('promoted_from', $source)->first();
        if ($existing) {
            return $existing->id;
        }
        app(SourceCapacity::class)->reserve($w, $project, 0, $row->object_key);
        app(SourceCapacity::class)->reserveIndex($w, $project, $this->scope->table('ai_chunks', $w)->where('source_id', $source)->count());
        $id = $this->scope->insert('ai_sources', $w, ['project_id' => $project, 'conversation_id' => null, 'promoted_from' => $source, 'created_by' => app(TenantContext::class)->userId(), 'name' => $row->name, 'kind' => 'knowledge', 'mime' => $row->mime, 'checksum' => $row->checksum, 'status' => 'ready', 'coverage' => $row->coverage, 'object_key' => $row->object_key]);
        foreach ($this->scope->table('ai_chunks', $w)->where('source_id', $source)->get() as $chunk) {
            $this->scope->insert('ai_chunks', $w, ['project_id' => $project, 'source_id' => $id, 'page' => $chunk->page, 'position' => $chunk->position, 'content' => $chunk->content, 'checksum' => $chunk->checksum]);
        }

        return $id;
    }

    /** Compact grouping avoids repeating parser diagnostics/identifiers in paid context, without dropping any text.
     * @param  array<int, array<string, mixed>>  $evidence
     */
    public function providerContext(array $evidence): string
    {
        $groups = [];
        foreach ($evidence as $e) {
            $key = $e['source_version'];
            $groups[$key]['name'] = $e['title'];
            $groups[$key]['purpose'] = $e['purpose'];
            $groups[$key]['website_url'] = $e['coverage']['website_url'] ?? $e['coverage']['connector']['url'] ?? null;
            $groups[$key]['unit'] = in_array($e['coverage']['page_unit'] ?? '', ['logical_text_segment', 'word_text_segment'], true) ? 'text segment' : 'page';
            $groups[$key]['pages'][$e['page']][] = $e['text'];
            if (isset($e['coverage']['spreadsheet_reference'])) {
                $groups[$key]['references'][$e['page']] = $e['coverage']['spreadsheet_reference'];
            }
        }
        $text = '';
        foreach ($groups as $source => $group) {
            $text .= "\nSOURCE ".$source.' | '.$group['name'].' | '.$group['purpose'].($group['website_url'] ? ' | URL '.$group['website_url'] : '')."\n";
            foreach ($group['pages'] as $page => $chunks) {
                $reference = $group['references'][$page] ?? null;
                $label = $reference ? 'spreadsheet '.Scope::json($reference).' | literal cells; cached formulas not recalculated; no verified aggregate' : $group['unit'].' '.$page;
                $text .= '['.$label."]\n".implode('', $chunks)."\n";
            }
        }

        return $text;
    }

    /** @param array<string,mixed> $extraction
     * @return array<string,mixed> */
    private function coverageSummary(\stdClass $source, array $extraction): array
    {
        // A page manifest belongs to its source, not to each of its hundreds of chunks.
        // Keep the full immutable extraction once in document_analysis and ai_sources;
        // citations carry a small, hash-linked summary. Legacy snapshots remain readable.
        $website = $extraction['website'] ?? null;
        $web = $website ? ['website_url' => $website['effective_url'], 'website_version' => $website['version_id'], 'website_retrieved_at' => $website['retrieved_at'], 'website_complete' => false, 'untrusted_website_evidence' => true] : [];

        $spreadsheetReferences = ($extraction['page_unit'] ?? null) === 'spreadsheet_row_range' ? ['_spreadsheet_references' => array_column($extraction['page_results'] ?? [], null, 'page')] : [];

        return [...$spreadsheetReferences, 'summary_version' => 1, 'extraction_manifest_sha256' => hash('sha256', $source->coverage), ...$web, ...(isset($extraction['connector']) ? ['connector' => $extraction['connector']] : []), ...array_intersect_key($extraction, array_flip(['page_unit', 'pages', 'extracted_pages', 'characters', 'ocr', 'reason', 'malware_scan', 'visual_interpretation', 'table_layout_verified', 'spreadsheet_policy']))];
    }

    /** @param array<string,mixed> $summary
     * @return array<string, mixed> */
    private function evidence(\stdClass $chunk, \stdClass $source, string $purpose, array $summary): array
    {
        if (($summary['page_unit'] ?? null) === 'spreadsheet_row_range') {
            $reference = $summary['_spreadsheet_references'][$chunk->page] ?? [];
            unset($summary['_spreadsheet_references']);
            $summary['spreadsheet_reference'] = array_intersect_key($reference, array_flip(['sheet_index', 'sheet', 'row_start', 'row_end', 'column_start', 'column_end']));
        }

        return ['chunk_id' => $chunk->id, 'source_version' => $source->id, 'source_sha256' => $source->checksum, 'title' => $source->name, 'page' => $chunk->page, 'position' => $chunk->position, 'chunk_sha256' => $chunk->checksum, 'coverage' => $summary, 'purpose' => $purpose, 'text' => $chunk->content];
    }
}
