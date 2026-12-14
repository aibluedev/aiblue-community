<?php

namespace App\Platform\Processing;

use App\Jobs\ProcessDocumentTask;
use App\Jobs\TranscribeRecording;
use App\Jobs\TranscribeVoice;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;

/** Durable non-generative processing, separately metered. No API call inside a tenant transaction. */
final class Broker
{
    public function __construct(private Scope $scope, private Settings $settings) {}

    /** @param array<string,mixed> $payload */
    public function submit(string $w, string $project, string $feature, array $payload, string $key, int $reserve): \stdClass
    {
        $this->scope->get('ai_projects', $w, $project);
        $actor = app(TenantContext::class)->userId();
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{16,80}\z/', $key) === 1, 422, 'idempotency_key_required');
        $hash = hash('sha256', Scope::json($payload));
        $q = $this->scope->table('ai_processing_operations', $w)->where('project_id', $project)->where('principal_id', $actor)->where('feature', $feature)->where('mutation_key', $key);
        if ($r = $q->first()) {
            abort_unless(hash_equals($r->input_hash, $hash), 409, 'processing_key_conflict');

            return $r;
        }
        $cfg = $this->settings->get($w, $feature);
        abort_unless($cfg && $cfg->enabled, 422, 'processing_not_configured');
        $cfg = $this->scope->table('ai_processing_settings', $w)->where('id', $cfg->id)->lockForUpdate()->firstOrFail();
        // The settings lock serializes deduplication and budget admission for concurrent submissions.
        if ($r = $q->first()) {
            abort_unless(hash_equals($r->input_hash, $hash), 409, 'processing_key_conflict');

            return $r;
        }
        $credits = app(CreditEngine::class);
        $api = match ($feature) {
            'voice', 'transcription' => 'audio-transcriptions/v1', 'embedding' => 'embeddings/v1', default => 'hosted-file-search/v1'
        };
        $creditPolicy = $credits->freeze($w, $cfg->backend, $api, $cfg->model);
        abort_unless($reserve > 0 && $cfg->used + $cfg->reserved + $reserve <= $cfg->budget_limit, 422, 'processing_budget_exhausted');
        $this->scope->table('ai_processing_settings', $w)->where('id', $cfg->id)->increment('reserved', $reserve);
        $id = $this->scope->insert('ai_processing_operations', $w, ['principal_id' => $actor, 'project_id' => $project, 'feature' => $feature, 'mutation_key' => $key, 'input_hash' => $hash, 'setting_id' => $cfg->id, 'generation' => $cfg->generation, 'payload' => Crypt::encryptString(Scope::json($payload)), 'held' => $reserve]);
        $creditId = $credits->record($w, $project, $id, 'operation', $creditPolicy);
        $credits->reserve($w, $creditId, 'operation', $reserve, 0, false);
        if ($feature === 'transcription') {
            TranscribeRecording::dispatch($actor, app(TenantContext::class)->tenantId(), $w, $id)->afterCommit();
        } elseif ($feature === 'voice') {
            TranscribeVoice::dispatch($actor, app(TenantContext::class)->tenantId(), $w, $id)->afterCommit();
        } else {
            ProcessDocumentTask::dispatch($actor, app(TenantContext::class)->tenantId(), $w, $id)->afterCommit();
        }

        return $this->scope->get('ai_processing_operations', $w, $id);
    }

    /** @return array<string,mixed> */
    public function view(string $w, string $project, string $id): array
    {
        $r = $this->scope->get('ai_processing_operations', $w, $id);
        abort_unless($r->project_id === $project && $r->principal_id === app(TenantContext::class)->userId(), 404);
        $result = $r->result ? Scope::decode(Crypt::decryptString($r->result)) : null;

        return ['id' => $r->id, 'state' => $r->state, 'error' => $r->error_code, 'transcript' => $r->feature === 'voice' ? ($result['text'] ?? null) : null];
    }

    /** @param array<string,mixed> $r */
    public function finish(string $w, string $id, string $feature, array $r): void
    {
        $op = $this->scope->table('ai_processing_operations', $w)->where('id', $id)->where('feature', $feature)->lockForUpdate()->firstOrFail();
        if (! in_array($op->state, ['queued', 'preparing', 'sending'], true)) {
            return;
        }
        $cfg = $this->scope->table('ai_processing_settings', $w)->where('id', $op->setting_id)->lockForUpdate()->firstOrFail();
        $known = $r['state'] !== 'reconciling';
        $units = (int) ($r['units'] ?? 0);
        abort_unless($units >= 0 && $units <= $op->held, 422, $feature === 'voice' ? 'voice_usage_invalid' : 'transcription_usage_invalid');
        if ($known) {
            $this->scope->table('ai_processing_settings', $w)->where('id', $cfg->id)->update(['used' => $cfg->used + $units, 'reserved' => $cfg->reserved - $op->held]);
            $this->scope->insert('ai_processing_usage', $w, ['project_id' => $op->project_id, 'operation_id' => $id, 'units' => $units, 'usage' => Scope::json($r['usage'] ?? []), 'basis' => $r['basis'] ?? 'rejected_or_cancelled_before_send']);
        }
        app(CreditEngine::class)->processingReceipt($w, $op, $r);
        $empty = $r['state'] === 'completed' && trim($r['result']['text'] ?? '') === '';
        $state = $known && $op->cancel_requested ? 'cancelled' : ($empty ? 'failed' : $r['state']);
        $this->scope->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => $state, 'held' => $known ? 0 : $op->held, 'result' => (! $op->cancel_requested || $feature === 'transcription') && isset($r['result']) ? Crypt::encryptString(Scope::json($r['result'])) : null, 'error_code' => $empty ? 'voice_no_speech' : ($r['error'] ?? null), 'lease_until' => null, 'updated_at' => now()]);
    }
}
