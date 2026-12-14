<?php

namespace App\Platform\Processing;

use App\Infrastructure\Processing\Embeddings;
use App\Infrastructure\Processing\HostedFileSearch;
use App\Infrastructure\Processing\Transcription;
use App\Jobs\IndexAISource;
use App\Platform\AI\Credentials;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

final class Processor
{
    public function __construct(private Scope $s) {}

    /**
     * @param array<string,mixed> $payload */
    private function authorize(string $w, \stdClass $op, array $payload): void
    {
        $this->s->get('ai_projects', $w, $op->project_id);
        if (isset($payload['source_id'])) {
            $src = $this->s->get('ai_sources', $w, $payload['source_id']);
            app(Knowledge::class)->source($w, $op->project_id, $src->id, $src->conversation_id);
        }
        if (isset($payload['conversation_id'])) {
            app(Knowledge::class)->conversation($w, $op->project_id, $payload['conversation_id']);
        }
    }

    public function run(int $actor, string $tenant, string $w, string $id): void
    {
        $context = app(TenantContext::class);
        $within = fn ($fn) => $context->run($actor, $tenant, $fn);
        $prepared = null;
        $sent = false;
        try {
            $prepared = $within(function () use ($w, $id) {
                $op = $this->s->table('ai_processing_operations', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
                if ($op->state !== 'queued') {
                    return null;
                }
                $p = Scope::decode(Crypt::decryptString($op->payload));
                $this->authorize($w, $op, $p);
                $cfg = $this->s->get('ai_processing_settings', $w, $op->setting_id);
                abort_unless($cfg->enabled && $cfg->generation === $op->generation, 422, 'processing_configuration_changed');
                $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => 'preparing', 'updated_at' => now()]);
                if ($p['kind'] === 'index_batch') {
                    $p['texts'] = [];
                    foreach ($p['chunk_ids'] as $chunk) {
                        $c = $this->s->get('ai_chunks', $w, $chunk);
                        abort_unless($c->source_id === $p['source_id'], 404);
                        $p['texts'][] = $c->content;
                    }
                } elseif ($p['kind'] === 'hosted_index') {
                    $p['text'] = '';
                    foreach ($this->s->table('ai_chunks', $w)->where('source_id', $p['source_id'])->orderBy('page')->orderBy('position')->cursor() as $c) {
                        $p['text'] .= "\n[AIBLUE_CHUNK:{$c->id}] [PAGE:{$c->page}]\n".$c->content;
                    }
                    $p['attributes'] = ['tenant' => $op->tenant_id, 'workspace' => $w, 'project' => $op->project_id, 'source_version' => $p['source_id']];
                }

                return ['op' => $op, 'cfg' => $cfg, 'payload' => $p];
            });
            if (! $prepared) {
                return;
            }$p = $prepared['payload'];
            $cfg = $prepared['cfg'];
            if ($p['kind'] === 'voice') {
                $bytes = Storage::disk('local')->get($p['object']);
                abort_unless(hash_equals($p['sha256'], hash('sha256', $bytes)), 422);
                $probe = app(IsolatedExtraction::class)->run($bytes, $p['mime']);
                abort_unless($probe['status'] === 'ready' && ($probe['audio_seconds'] ?? 999) > 0 && $probe['audio_seconds'] <= config('processing.voice_seconds'), 422, 'audio_duration_or_format_limit');
                $p['audio'] = $bytes;
                $p['seconds'] = (int) ceil($probe['audio_seconds']);
            }
            $key = $within(function () use ($w, $id, $p) {
                $op = $this->s->get('ai_processing_operations', $w, $id);
                abort_unless($op->state === 'preparing', 409);
                $this->authorize($w, $op, $p);
                $cfg = $this->s->get('ai_processing_settings', $w, $op->setting_id);
                abort_unless($cfg->enabled && $cfg->generation === $op->generation, 422, 'processing_configuration_changed');
                $key = $cfg->backend === 'openai' ? app(Credentials::class)->key($w) : null;
                $credits = app(CreditEngine::class);
                if ($e = $credits->forOperation($w, $id)) {
                    $credits->reserve($w, $e->id, 'operation', $op->held, 0, false, $op->id);
                }
                $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => 'sending', 'updated_at' => now()]);

                return $key;
            });
            $sent = true;
            $result = match ($p['kind']) {
                'index_batch' => app(Embeddings::class)->execute($cfg, $key, $p['texts']),
                'query' => app(Embeddings::class)->execute($cfg, $key, [$p['query']]),
                'voice' => app(Transcription::class)->execute($cfg, $key, $p['audio'], $p['extension'], $p['seconds']),
                'hosted_index','hosted_query' => app(HostedFileSearch::class)->execute($key, $p),
                default => throw new \RuntimeException('processing_kind_invalid')
            };
            $within(fn () => $this->finish($w, $id, $result, $p));
        } catch (\Throwable) {
            try {
                $within(fn () => $this->finish($w, $id, ['state' => $sent ? 'reconciling' : 'failed', 'error' => $sent ? 'processing_outcome_unknown' : 'processing_preparation_failed'], $prepared['payload'] ?? []));
            } catch (\Throwable) {/* Revoked actor cannot write stale context; hold remains for reviewed reconciliation. */
            }
        } finally {
            if (($prepared['payload']['kind'] ?? '') === 'voice') {
                Storage::disk('local')->delete($prepared['payload']['object']);
            }
        }
    }

    /** @param array<string,mixed> $result
     * @param array<string,mixed> $payload */
    private function finish(string $w, string $id, array $result, array $payload): void
    {
        $op = $this->s->table('ai_processing_operations', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        if (! in_array($op->state, ['queued', 'preparing', 'sending'], true)) {
            return;
        }
        $cfg = $this->s->table('ai_processing_settings', $w)->where('id', $op->setting_id)->lockForUpdate()->firstOrFail();
        $state = $result['state'];
        $known = $state !== 'reconciling';
        $units = (int) ($result['units'] ?? 0);
        abort_if($units < 0, 422);
        if ($known) {
            $this->s->table('ai_processing_settings', $w)->where('id', $cfg->id)->update(['used' => $cfg->used + $units, 'reserved' => $cfg->reserved - $op->held]);
            $this->s->insert('ai_processing_usage', $w, ['project_id' => $op->project_id, 'operation_id' => $id, 'units' => $units, 'usage' => Scope::json($result['usage'] ?? []), 'basis' => $result['basis'] ?? 'rejected_before_execution']);
        }
        app(CreditEngine::class)->processingReceipt($w, $op, $result);
        $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => $state, 'held' => $known ? 0 : $op->held, 'result' => isset($result['result']) ? Crypt::encryptString(Scope::json($result['result'])) : null, 'error_code' => $result['error'] ?? null, 'updated_at' => now()]);
        if (isset($payload['index_id'])) {
            if ($state === 'completed' && $payload['kind'] === 'index_batch') {
                foreach ($payload['chunk_ids'] as $n => $chunk) {
                    $this->s->insert('ai_embeddings', $w, ['project_id' => $op->project_id, 'source_id' => $payload['source_id'], 'chunk_id' => $chunk, 'setting_id' => $cfg->id, 'generation' => $op->generation, 'dimensions' => $cfg->dimensions, 'vector' => Scope::json($result['result']['vectors'][$n])]);
                }
                IndexAISource::dispatch($op->principal_id, $op->tenant_id, $w, $payload['index_id'])->afterCommit();
            } else {
                $this->s->table('ai_source_indexes', $w)->where('id', $payload['index_id'])->update(['status' => $state === 'completed' ? 'ready' : $state, 'remote' => isset($result['result']['store_id']) ? Crypt::encryptString(Scope::json($result['result'])) : null, 'error_code' => $result['error'] ?? null, 'updated_at' => now()]);
            }
        }
    }
}
