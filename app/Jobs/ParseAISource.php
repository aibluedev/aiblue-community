<?php

namespace App\Jobs;

use App\Platform\AI\Knowledge;
use App\Platform\AI\Scope;
use App\Platform\AI\SourceCapacity;
use App\Platform\AI\Websites;
use App\Platform\Connectors\ContentPolicy;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class ParseAISource implements ShouldQueue
{
    use Queueable;

    // Capacity contention may release this non-billable parsing job. Actual
    // exceptions fail once; provider-generation retry policies are untouched.
    public int $tries = 60;

    public int $maxExceptions = 1;

    public int $timeout = 300;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $source)
    {
        // OCR uses the bounded document queue independently of capacity expansion.
        $this->onQueue('documents');
    }

    public function handle(TenantContext $context, Scope $scope): void
    {
        $read = $context->run($this->principal, $this->tenant, function () use ($scope) {
            $s = $scope->table('ai_sources', $this->workspace)->where('id', $this->source)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'quarantined') {
                return null;
            }
            $scope->table('ai_sources', $this->workspace)->where('id', $s->id)->update(['status' => 'processing']);

            return $s;
        });
        if (! $read) {
            return;
        }
        $job = (string) Str::uuid();
        $lease = null;
        $locked = false;
        $wordSource = in_array($read->mime, ['application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true);
        $root = storage_path($wordSource ? 'app/parser-word' : 'app/parser');
        try {
            $lease = Cache::lock('parser-capacity:global', 310);
            $locked = $lease->get();
            if (! $locked) {
                $context->run($this->principal, $this->tenant, fn () => $scope->table('ai_sources', $this->workspace)->where('id', $this->source)->update(['status' => 'quarantined']));
                $this->release(5);

                return;
            }
            if (! is_dir($root)) {
                mkdir($root, 0770, true);
            }
            $bytes = $context->run($this->principal, $this->tenant, fn () => app(Knowledge::class)->preparationBytes($this->workspace, $read->id));
            abort_unless(hash_equals($read->checksum, hash('sha256', $bytes)), 422);
            file_put_contents($root.'/'.$job.'.bin', $bytes, LOCK_EX);
            file_put_contents($root.'/'.$job.'.tmp', Scope::json(['id' => $job, 'sha256' => $read->checksum, 'mime' => $read->mime]), LOCK_EX);
            rename($root.'/'.$job.'.tmp', $root.'/'.$job.'.job');
            $deadline = microtime(true) + SourceCapacity::value('parser_seconds');
            while (! is_file($root.'/'.$job.'.result') && microtime(true) < $deadline) {
                usleep(250000);
            }
            $raw = is_file($root.'/'.$job.'.result') ? file_get_contents($root.'/'.$job.'.result') : false;
            $result = $raw && strlen($raw) <= SourceCapacity::value('extracted_characters') * 6 + 1000000 ? Scope::decode($raw) : ['status' => 'failed', 'reason' => 'parser_unavailable', 'pages' => []];
            $context->run($this->principal, $this->tenant, function () use ($scope, $result) {
                $s = $scope->get('ai_sources', $this->workspace, $this->source);
                abort_unless($s->status === 'processing', 409);
                $scope->table('ai_projects', $this->workspace)->where('id', $s->project_id)->lockForUpdate()->firstOrFail();
                if (($s->connector_item_id ?? null) !== null) {
                    app(Knowledge::class)->source($this->workspace, $s->project_id, $s->id, null);
                }
                $pages = $result['pages'] ?? [];
                $word = in_array($s->mime, ['application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true);
                if ($word && in_array($result['status'] ?? null, ['ready', 'partial'], true)) {
                    abort_unless(($result['page_unit'] ?? null) === 'word_text_segment' && ($result['verified_page_mapping'] ?? null) === false && hash_equals($s->checksum, $result['source_sha256'] ?? ''), 422);
                }
                $spreadsheet = in_array($s->mime, SourceCapacity::SPREADSHEET_MIMES, true);
                if ($spreadsheet && in_array($result['status'] ?? null, ['ready', 'partial'], true)) {
                    abort_unless(($result['page_unit'] ?? null) === 'spreadsheet_row_range' && ($result['verified_page_mapping'] ?? null) === false && hash_equals($s->checksum, $result['source_sha256'] ?? '') && is_array($result['spreadsheet'] ?? null), 422);
                    abort_unless(($result['status'] === 'ready') === (($result['spreadsheet']['complete_cell_extraction'] ?? null) === true), 422);
                    abort_unless(array_column($pages, 'page') === range(1, count($pages)) && array_column($result['page_results'] ?? [], 'page') === array_column($pages, 'page'), 422);
                    foreach ($result['page_results'] ?? [] as $reference) {
                        abort_unless(is_int($reference['page'] ?? null) && is_int($reference['sheet_index'] ?? null) && $reference['sheet_index'] >= 1 && $reference['sheet_index'] <= 32 && is_string($reference['sheet'] ?? null) && mb_strlen($reference['sheet']) <= 32768 && is_int($reference['row_start'] ?? null) && is_int($reference['row_end'] ?? null) && $reference['row_start'] >= 1 && $reference['row_end'] >= $reference['row_start'] && $reference['row_end'] <= 1048576, 422);
                    }
                    abort_unless(count($result['page_results'] ?? []) === count($pages), 422);
                }
                $maximumUnits = $spreadsheet ? SourceCapacity::SPREADSHEET_SEGMENTS : ($s->mime === 'application/pdf' ? SourceCapacity::value('pdf_pages') : ($word ? SourceCapacity::value('word_segments') : (int) ceil(SourceCapacity::value('extracted_characters') / 6000)));
                abort_unless(is_array($pages) && count($pages) <= $maximumUnits, 422);
                if (($s->connector_item_id ?? null) !== null && isset(ContentPolicy::DRIVE_DOCUMENTS[$s->mime])) {
                    if (! in_array($result['status'] ?? null, ['ready', 'partial'], true)) {
                        $pages = [];
                    }
                    $text = implode("\n", array_column($pages, 'text'));
                    if (trim($text) === '' && in_array($result['status'] ?? null, ['ready', 'partial'], true)) {
                        $pages = [];
                        $result['status'] = 'failed';
                        $result['reason'] = 'no_readable_text';
                    }
                    ContentPolicy::excludeSecrets($text);
                }
                $neededChunks = array_sum(array_map(fn ($page) => (int) ceil(mb_strlen($page['text']) / 1200), $pages));
                app(SourceCapacity::class)->reserveIndex($this->workspace, $s->project_id, $neededChunks);
                $total = 0;
                foreach ($pages as $page) {
                    abort_unless(is_array($page) && is_int($page['page']) && $page['page'] >= 1 && $page['page'] <= $maximumUnits && is_string($page['text']), 422);
                    $total += mb_strlen($page['text']);
                    abort_if($total > SourceCapacity::value('extracted_characters'), 422);
                    foreach (mb_str_split($page['text'], 1200) as $position => $text) {
                        if (trim($text) !== '') {
                            $scope->insert('ai_chunks', $this->workspace, ['project_id' => $s->project_id, 'source_id' => $s->id, 'page' => $page['page'], 'position' => $position * 1200, 'content' => $text, 'checksum' => hash('sha256', $text)]);
                        }
                    }
                }
                $scope->table('ai_sources', $this->workspace)->where('id', $s->id)->update(['status' => in_array($result['status'], ['ready', 'partial', 'failed'], true) ? $result['status'] : 'failed', 'coverage' => Scope::json([...Scope::decode($s->coverage), 'parser' => $result['parser'] ?? 'bounded-poppler-v1-legacy', 'malware_scan' => 'not_available', 'pages' => $result['page_count'] ?? 0, 'extracted_pages' => count($pages), 'characters' => $total, 'reason' => $result['reason'] ?? null, 'ocr' => (bool) ($result['ocr'] ?? false), 'page_results' => $result['page_results'] ?? [], 'extraction_warning' => $result['warning'] ?? null, 'missing_text_pages' => $result['missing_text_pages'] ?? [], 'blank_pages' => $result['blank_pages'] ?? [], 'usable_text_pages' => $result['usable_text_pages'] ?? [], 'incomplete_visual_pages' => $result['incomplete_visual_pages'] ?? [], 'evaluated_pages' => $result['evaluated_pages'] ?? null, 'ocr_budget_seconds' => $result['ocr_budget_seconds'] ?? null, 'table_layout_verified' => false, 'visual_interpretation' => false, 'observed_characters' => $result['observed_characters'] ?? $total, 'page_unit' => $result['page_unit'] ?? ($spreadsheet ? 'spreadsheet_row_range' : ($word ? 'word_text_segment' : ($s->mime === 'application/pdf' ? 'pdf_page' : 'logical_text_segment'))), 'verified_page_mapping' => $result['verified_page_mapping'] ?? ($s->mime === 'application/pdf'), 'word_structure' => $result['word_structure'] ?? null, 'word_content_policy' => $result['content_policy'] ?? null, 'conversion' => $result['conversion'] ?? null, 'spreadsheet' => $spreadsheet ? ($result['spreadsheet'] ?? null) : null, 'spreadsheet_policy' => $spreadsheet ? ['formula_execution' => false, 'aggregate_verified' => false, 'complete_cell_extraction' => (bool) ($result['spreadsheet']['complete_cell_extraction'] ?? false), 'model_analysis_verified' => false] : null]), 'updated_at' => now()]);
                if (($s->website_id ?? null) !== null) {
                    app(Websites::class)->prepared($this->workspace, $s->id);
                }
            });
        } catch (\Throwable $error) {
            try {
                $reason = ! $locked ? 'parser_unavailable' : match ($error->getMessage()) {
                    'source_index_quota', 'connector_content_excluded', 'connector_authorization_required', 'connector_source_changed',
                    'connector_source_inactive', 'connector_expired' => $error->getMessage(),
                    default => 'parsing_failed',
                };
                $context->run($this->principal, $this->tenant, function () use ($scope, $reason, $wordSource, $read) {
                    $scope->table('ai_projects', $this->workspace)->where('id', $read->project_id)->lockForUpdate()->firstOrFail();
                    $scope->table('ai_sources', $this->workspace)->where('id', $this->source)->whereIn('status', ['quarantined', 'processing'])->update(['status' => 'failed', 'coverage' => Scope::json([...Scope::decode($read->coverage), 'reason' => $reason, 'malware_scan' => 'not_available', 'page_unit' => in_array($read->mime, SourceCapacity::SPREADSHEET_MIMES, true) ? 'spreadsheet_row_range' : ($wordSource ? 'word_text_segment' : ($read->mime === 'application/pdf' ? 'pdf_page' : 'logical_text_segment')), 'verified_page_mapping' => false])]);
                    if (($read->website_id ?? null) !== null) {
                        app(Websites::class)->prepared($this->workspace, $read->id);
                    }
                });
            } catch (\Throwable) {
            }
        } finally {
            if ($locked) {
                $lease?->release();
            }
            foreach (['.job', '.bin', '.tmp', '.result'] as $suffix) {
                if (is_file($root.'/'.$job.$suffix)) {
                    unlink($root.'/'.$job.$suffix);
                }
            }
        }
    }

    /** Queue exhaustion/timeout must not leave preparation spinning indefinitely. */
    public function failed(?\Throwable $error): void
    {
        try {
            app(TenantContext::class)->run($this->principal, $this->tenant, function () {
                $scope = app(Scope::class);
                $source = $scope->get('ai_sources', $this->workspace, $this->source);
                if (! in_array($source->status, ['quarantined', 'processing'], true)) {
                    return;
                }
                $scope->table('ai_projects', $this->workspace)->where('id', $source->project_id)->lockForUpdate()->firstOrFail();
                $word = in_array($source->mime, ['application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true);
                $scope->table('ai_sources', $this->workspace)->where('id', $source->id)->whereIn('status', ['quarantined', 'processing'])->update(['status' => 'failed', 'coverage' => Scope::json([...Scope::decode($source->coverage), 'reason' => 'parser_unavailable', 'queue_failed' => true, 'page_unit' => in_array($source->mime, SourceCapacity::SPREADSHEET_MIMES, true) ? 'spreadsheet_row_range' : ($word ? 'word_text_segment' : ($source->mime === 'application/pdf' ? 'pdf_page' : 'logical_text_segment')), 'verified_page_mapping' => false]), 'updated_at' => now()]);
                if (($source->website_id ?? null) !== null) {
                    app(Websites::class)->prepared($this->workspace, $source->id);
                }
            });
        } catch (\Throwable) {
            // Revoked tenant/workspace access still fails closed. Never log payloads.
        }
    }
}
