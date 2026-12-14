<?php

namespace App\Platform\Processing;

use App\Jobs\IndexAISource;
use App\Platform\AI\Knowledge;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\Tenancy\TenantContext;

final class Indexing
{
    public function __construct(private Scope $s, private Settings $settings) {}

    /** @return array<string,mixed> */
    public function request(string $w, string $p, string $source, ?string $conversation, string $feature, bool $consent): array
    {
        abort_unless($consent && in_array($feature, ['embedding', 'hosted'], true), 422, 'external_index_consent_required');
        $src = app(Knowledge::class)->source($w, $p, $source, $conversation);
        if ($src->kind === 'knowledge') {
            app(ProjectAccess::class)->authorizeManage($w, $p);
        }
        abort_unless(in_array($src->status, ['ready', 'partial'], true), 422, 'source_not_extracted');
        $cfg = $this->settings->get($w, $feature);
        abort_unless($cfg && $cfg->enabled, 422, 'processing_not_configured');
        $this->s->table('ai_projects', $w)->where('id', $p)->lockForUpdate()->firstOrFail();
        $index = $this->s->table('ai_source_indexes', $w)->where('source_id', $source)->where('setting_id', $cfg->id)->where('generation', $cfg->generation)->first();
        if (! $index) {
            $id = $this->s->insert('ai_source_indexes', $w, ['project_id' => $p, 'source_id' => $source, 'setting_id' => $cfg->id, 'generation' => $cfg->generation, 'total' => $this->s->table('ai_chunks', $w)->where('source_id', $source)->count()]);
            $index = $this->s->get('ai_source_indexes', $w, $id);
        }
        if ($index->status === 'queued') {
            IndexAISource::dispatch(app(TenantContext::class)->userId(), app(TenantContext::class)->tenantId(), $w, $index->id)->afterCommit();
        }

        return ['id' => $index->id, 'status' => $index->status, 'processed' => $index->processed, 'total' => $index->total];
    }

    public function next(string $w, string $id): void
    {
        $index = $this->s->table('ai_source_indexes', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        $source = $this->s->get('ai_sources', $w, $index->source_id);
        app(Knowledge::class)->source($w, $index->project_id, $source->id, $source->conversation_id);
        $cfg = $this->s->get('ai_processing_settings', $w, $index->setting_id);
        if (! $cfg->enabled || $cfg->generation !== $index->generation) {
            $this->s->table('ai_source_indexes', $w)->where('id', $id)->update(['status' => 'stale', 'error_code' => 'index_configuration_changed']);

            return;
        }
        if (in_array($index->status, ['ready', 'failed', 'reconciling', 'stale'], true)) {
            return;
        }
        if ($cfg->feature === 'hosted') {
            $payload = ['kind' => 'hosted_index', 'index_id' => $id, 'source_id' => $source->id];
            $this->s->table('ai_source_indexes', $w)->where('id', $id)->update(['status' => 'indexing']);
            app(Broker::class)->submit($w, $index->project_id, 'hosted', $payload, hash('sha256', 'hosted'.$id), 20);

            return;
        }
        $existing = $this->s->table('ai_embeddings', $w)->where('setting_id', $cfg->id)->where('generation', $cfg->generation)->where('source_id', $source->id);
        $chunks = $this->s->table('ai_chunks', $w)->where('source_id', $source->id)->whereNotIn('id', (clone $existing)->select('chunk_id'))->orderBy('page')->orderBy('position')->limit(16)->pluck('id')->all();
        $processed = (clone $existing)->count();
        $this->s->table('ai_source_indexes', $w)->where('id', $id)->update(['status' => $chunks ? 'indexing' : 'ready', 'processed' => $processed, 'updated_at' => now()]);
        if (! $chunks) {
            return;
        }
        abort_if($this->s->table('ai_embeddings', $w)->where('project_id', $index->project_id)->count() + count($chunks) > config('processing.max_vectors_per_project'), 422, 'index_retention_quota');
        app(Broker::class)->submit($w, $index->project_id, 'embedding', ['kind' => 'index_batch', 'index_id' => $id, 'source_id' => $source->id, 'chunk_ids' => $chunks], hash('sha256', $id.implode(',', $chunks)), 8192 * count($chunks));
    }
}
