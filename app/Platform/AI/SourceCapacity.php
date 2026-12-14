<?php

namespace App\Platform\AI;

use Illuminate\Support\Facades\Storage;

final class SourceCapacity
{
    public const SPREADSHEET_MIMES = ['text/csv', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    public const SPREADSHEET_SEGMENTS = 512;

    public static function expanded(): bool
    {
        return (bool) config('source_capacity.enabled') && (bool) config('ai.document_evidence_integrity_verified', false);
    }

    /** @return array<string,int> */
    public static function limits(): array
    {
        $targets = array_map(intval(...), config('source_capacity'));
        foreach (array_diff(array_keys($targets), ['enabled']) as $key) {
            abort_if($targets[$key] <= 0, 503, 'invalid_source_capacity_configuration');
        }
        $targets['retrieval_max_hits'] = min(64, $targets['retrieval_max_hits']);
        $targets['retrieval_min_hits'] = min($targets['retrieval_max_hits'], $targets['retrieval_min_hits']);

        return self::expanded() ? $targets : [...$targets, 'pdf_bytes' => 5242880, 'text_bytes' => 128000, 'pdf_pages' => 32, 'extracted_characters' => 64000, 'active_sources' => 20, 'stored_versions' => 20];
    }

    public static function value(string $key): int
    {
        return self::limits()[$key];
    }

    public static function assertAnalysisWorkingSet(int $textBytes, int $manifestBytes = 0, string $stage = 'document_text'): void
    {
        if ($textBytes > self::value('analysis_text_bytes') || $manifestBytes > self::value('analysis_manifest_bytes')) {
            throw new AdmissionFailure('document_assembly_limit_split_or_use_retrieval', ['stage' => $stage, 'text_utf8_bytes' => $textBytes, 'maximum_text_utf8_bytes' => self::value('analysis_text_bytes'), 'manifest_bytes' => $manifestBytes, 'maximum_manifest_bytes' => self::value('analysis_manifest_bytes'), 'measurement' => 'utf8_bytes_not_tokens', 'provider_generation_started' => false, 'truncated' => false]);
        }
    }

    public static function fileBytes(string $extension): int
    {
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return 5242880;
        }

        return self::value(match ($extension) {
            'doc', 'docx' => 'word_bytes',
            'pdf' => 'pdf_bytes',
            default => 'text_bytes',
        });
    }

    /** Caller holds project lock. Retained history and physical unique object bytes are separate from active sources. */
    public function reserve(string $w, string $project, int $bytes, ?string $existingObject = null, ?string $document = null): void
    {
        $s = app(Scope::class);
        $q = $s->table('ai_sources', $w)->where('project_id', $project);
        $documents = (clone $q)->whereNull('detached_at')->selectRaw('count(distinct coalesce(document_id,id)) as total')->value('total');
        $versions = 0;
        if ($document !== null) {
            $versions = (clone $q)->where(fn ($query) => $query->where('document_id', $document)->orWhere('id', $document))->count();
            abort_if($versions >= SourceCapacity::value('versions_per_document'), 422, 'source_document_version_quota');
        }
        abort_if($versions === 0 && $documents >= SourceCapacity::value('active_sources'), 422, 'source_document_quota');
        abort_if((clone $q)->count() >= SourceCapacity::value('stored_versions'), 422, 'source_version_retention_quota');
        $used = (int) $s->table('ai_websites', $w)->where('project_id', $project)->sum('preview_bytes');
        foreach ((clone $q)->distinct()->pluck('object_key') as $key) {
            if (Storage::disk('local')->exists($key)) {
                $used += Storage::disk('local')->size($key);
            }
        }
        abort_if($used + ($existingObject === null ? $bytes : 0) > SourceCapacity::value('project_bytes'), 422, 'source_storage_quota');
    }

    /** Caller holds the project lock. Preview bytes count alongside retained source objects. */
    public function reserveWebsitePreview(string $w, string $project, string $site, int $bytes): void
    {
        $s = app(Scope::class);
        $used = (int) $s->table('ai_websites', $w)->where('project_id', $project)->where('id', '<>', $site)->sum('preview_bytes');
        foreach ($s->table('ai_sources', $w)->where('project_id', $project)->distinct()->pluck('object_key') as $key) {
            if (Storage::disk('local')->exists($key)) {
                $used += Storage::disk('local')->size($key);
            }
        }
        abort_if($used + $bytes > self::value('project_bytes'), 422, 'source_storage_quota');
    }

    /** Caller holds the project lock, so concurrent parsers/publications cannot exceed this quota. */
    public function reserveIndex(string $w, string $project, int $chunks): void
    {
        $used = app(Scope::class)->table('ai_chunks', $w)->where('project_id', $project)->count();
        abort_if($used + $chunks > self::value('indexed_chunks'), 422, 'source_index_quota');
    }
}
