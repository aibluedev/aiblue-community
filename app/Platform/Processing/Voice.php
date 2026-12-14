<?php

namespace App\Platform\Processing;

use App\Infrastructure\Processing\Transcription;
use App\Platform\AI\Credentials;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Non-generative dictation gateway. It never loads Core, chat models, messages or project prompts. */
final class Voice
{
    public function __construct(private Scope $s, private Settings $settings) {}

    /** @return array<string,mixed> */
    public function metadata(string $w): array
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        $installed = Schema::hasColumn('ai_processing_operations', 'cancel_requested');
        $cfg = $installed ? $this->settings->get($w, 'voice') : null;
        $credential = app(Credentials::class)->metadata($w);
        $reason = ! $installed ? 'voice_installation_required' : (! $cfg?->enabled ? 'voice_not_configured' : (! $credential['verified_at'] || ! $credential['spending_enabled'] ? 'provider_not_ready' : (! app(AudioProbe::class)->available() || ! Cache::has('voice-worker-heartbeat') ? 'voice_service_unavailable' : ($cfg->budget_limit - $cfg->used - $cfg->reserved < 121 ? 'processing_budget_exhausted' : null))));

        return ['ready' => $reason === null, 'reason' => $reason, 'provider' => 'OpenAI', 'model' => $cfg->model ?? 'gpt-transcribe', 'max_seconds' => 120, 'max_bytes' => config('processing.voice_bytes'), 'enabled' => (bool) $cfg?->enabled, 'budget_seconds' => $cfg->budget_limit ?? 0, 'used_seconds' => $cfg->used ?? 0, 'reserved_seconds' => $cfg->reserved ?? 0];
    }

    /** @return array<string,mixed> */
    public function start(string $w, string $project, ?string $conversation, UploadedFile $file, string $key): array
    {
        abort_unless(Schema::hasColumn('ai_processing_operations', 'cancel_requested'), 422, 'voice_installation_required');
        $this->s->get('ai_projects', $w, $project);
        if ($conversation) {
            app(Knowledge::class)->conversation($w, $project, $conversation);
        }
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{16,80}\z/', $key) === 1, 422, 'idempotency_key_required');
        abort_unless(in_array(strtolower($file->getClientOriginalExtension()), ['webm', 'm4a', 'mp4', 'ogg', 'wav'], true) && $file->getSize() >= 64 && $file->getSize() <= config('processing.voice_bytes'), 422, 'voice_audio_limit');
        $bytes = file_get_contents($file->getRealPath());
        abort_unless(is_string($bytes), 422, 'voice_audio_limit');
        $sha = hash('sha256', $bytes);
        $existing = $this->byKey($w, $project, $key);
        if (! $existing) {
            $cfg = $this->settings->get($w, 'voice');
            abort_unless($cfg !== null, 422, 'voice_not_configured');
            $this->s->table('ai_processing_settings', $w)->where('id', $cfg->id)->lockForUpdate()->firstOrFail();
            $existing = $this->byKey($w, $project, $key);
        }
        if ($existing) {
            $old = Scope::decode(Crypt::decryptString($existing->payload));
            abort_unless(hash_equals($old['sha256'], $sha) && ($old['conversation_id'] ?? null) === $conversation, 409, 'processing_key_conflict');

            return $this->view($w, $project, $existing->id);
        }
        app(PlanFoundation::class)->assertAllowed($w, 'voice');
        $availability = $this->metadata($w);
        abort_unless($availability['ready'], 422, $availability['reason']);
        $object = app(TenantContext::class)->tenantId().'/'.$w.'/voice/'.Str::uuid().'.bin';
        abort_unless(Storage::disk('local')->put($object, $bytes) === true, 503, 'private_storage_unavailable');
        try {
            $op = app(Broker::class)->submit($w, $project, 'voice', ['kind' => 'voice', 'object' => $object, 'sha256' => $sha, 'conversation_id' => $conversation, 'credential_fingerprint' => app(Credentials::class)->metadata($w)['fingerprint']], $key, 121);
            $this->s->table('ai_processing_operations', $w)->where('id', $op->id)->update(['expires_at' => now()->addSeconds(config('processing.temporary_audio_seconds'))]);

            return $this->view($w, $project, $op->id);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($object);
            throw $e;
        }
    }

    public function byKey(string $w, string $project, string $key): ?\stdClass
    {
        $this->s->get('ai_projects', $w, $project);

        return $this->s->table('ai_processing_operations', $w)->where('feature', 'voice')->where('project_id', $project)->where('principal_id', app(TenantContext::class)->userId())->where('mutation_key', $key)->first();
    }

    public function owned(string $w, string $project, string $id): \stdClass
    {
        $this->s->get('ai_projects', $w, $project);
        $op = $this->s->get('ai_processing_operations', $w, $id);
        abort_unless($op->feature === 'voice' && $op->project_id === $project && $op->principal_id === app(TenantContext::class)->userId(), 404);
        $p = Scope::decode(Crypt::decryptString($op->payload));
        if ($p['conversation_id'] ?? null) {
            app(Knowledge::class)->conversation($w, $project, $p['conversation_id']);
        }

        return $op;
    }

    /** @return array<string,mixed> */
    public function view(string $w, string $project, string $id): array
    {
        $op = $this->owned($w, $project, $id);
        $expired = $op->expires_at && strtotime($op->expires_at) <= time();
        $r = ! $expired && $op->state === 'completed' && $op->result ? Scope::decode(Crypt::decryptString($op->result)) : null;

        return ['id' => $op->id, 'state' => $op->state, 'error' => $expired ? 'voice_expired' : $op->error_code, 'transcript' => $r['text'] ?? null, 'cancel_requested' => $op->cancel_requested];
    }

    /** @return array<string,mixed> */
    public function cancel(string $w, string $project, string $id): array
    {
        $op = $this->owned($w, $project, $id);
        $op = $this->s->table('ai_processing_operations', $w)->where('id', $op->id)->lockForUpdate()->firstOrFail();
        $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['cancel_requested' => true]);
        if (in_array($op->state, ['queued', 'preparing'], true)) {
            $this->finish($w, $id, ['state' => 'cancelled']);
        }
        $this->removeAudio($op, Scope::decode(Crypt::decryptString($op->payload)));

        return $this->view($w, $project, $id);
    }

    /** @param array<string,mixed> $payload */
    private function removeAudio(\stdClass $op, array $payload): void
    {
        $prefix = $op->tenant_id.'/'.$op->workspace_id.'/voice/';
        $object = $payload['object'] ?? '';
        if (str_starts_with($object, $prefix) && preg_match('/\A[a-f0-9-]{36}\.bin\z/', substr($object, strlen($prefix))) === 1) {
            Storage::disk('local')->delete($object);
        }
    }

    public function execute(int $actor, string $tenant, string $w, string $id): void
    {
        $ctx = app(TenantContext::class);
        $within = fn ($fn) => $ctx->run($actor, $tenant, fn () => $ctx->accountingOperation($id, $fn));
        $prepared = null;
        $sent = false;
        try {
            $prepared = $within(function () use ($w, $id) {
                $op = $this->s->table('ai_processing_operations', $w)->where('id', $id)->where('feature', 'voice')->lockForUpdate()->firstOrFail();
                if ($op->state !== 'queued') {
                    return null;
                }
                app(Participation::class)->authorize($w, $op->project_id);
                app(PlanFoundation::class)->assertAllowed($w, 'voice');
                $this->owned($w, $op->project_id, $id);
                $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => 'preparing', 'lease_until' => now()->addSeconds(240), 'updated_at' => now()]);

                return ['op' => $op, 'payload' => Scope::decode(Crypt::decryptString($op->payload))];
            });
            if (! $prepared) {
                return;
            }
            $op = $prepared['op'];
            $p = $prepared['payload'];
            abort_unless(strtotime($op->expires_at) > time(), 422, 'voice_expired');
            $prefix = $op->tenant_id.'/'.$w.'/voice/';
            abort_unless(str_starts_with($p['object'], $prefix) && preg_match('/\A[a-f0-9-]{36}\.bin\z/', substr($p['object'], strlen($prefix))) === 1, 422, 'voice_storage_boundary');
            $disk = Storage::disk('local');
            abort_unless($disk->exists($p['object']) && $disk->size($p['object']) <= config('processing.voice_bytes'), 422, 'voice_audio_limit');
            $bytes = $disk->get($p['object']);
            abort_unless(hash_equals($p['sha256'], hash('sha256', $bytes)), 422, 'voice_validation_failed');
            $audio = app(AudioProbe::class)->inspect($bytes);
            abort_unless($audio['signal_present'], 422, 'voice_no_speech');
            $authorization = $within(function () use ($w, $id, $p) {
                $op = $this->owned($w, $this->s->get('ai_processing_operations', $w, $id)->project_id, $id);
                app(Participation::class)->authorize($w, $op->project_id);
                abort_unless($op->state === 'preparing' && ! $op->cancel_requested && strtotime($op->lease_until) > time(), 422, 'voice_cancelled');
                $cfg = $this->s->get('ai_processing_settings', $w, $op->setting_id);
                $c = app(Credentials::class)->metadata($w);
                abort_unless($cfg->enabled && $cfg->generation === $op->generation && hash_equals($p['credential_fingerprint'], $c['fingerprint']) && $c['verified_at'] && $c['spending_enabled'], 422, 'processing_configuration_changed');
                $key = app(Credentials::class)->key($w);
                $credits = app(CreditEngine::class);
                if ($e = $credits->forOperation($w, $id)) {
                    $credits->reserve($w, $e->id, 'operation', $op->held, 0, false, $op->id);
                }
                $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => 'sending', 'updated_at' => now()]);

                return ['key' => $key, 'cfg' => $cfg];
            });
            $sent = true;
            $r = app(Transcription::class)->execute($authorization['cfg'], $authorization['key'], $audio['wav'], 'wav', (int) ceil($audio['seconds']));
            $within(fn () => $this->finish($w, $id, $r));
        } catch (\Throwable $e) {
            try {
                $code = $e instanceof HttpException && preg_match('/\A(?:voice|processing)_[a-z_]+\z/', $e->getMessage()) ? $e->getMessage() : 'voice_preparation_failed';
                $within(fn () => $this->finish($w, $id, ['state' => $sent ? 'reconciling' : 'failed', 'error' => $sent ? 'processing_outcome_unknown' : $code]));
            } catch (\Throwable) { /* Revoked context is never replaced by a privileged connection. */
            }
        } finally {
            if ($prepared) {
                $this->removeAudio($prepared['op'], $prepared['payload']);
            }
        }
    }

    /** @param array<string,mixed> $r */
    public function finish(string $w, string $id, array $r): void
    {
        app(Broker::class)->finish($w, $id, 'voice', $r);
    }

    /** Called only from a verified tenant/workspace maintenance context; never a provider retry. */
    public function maintain(string $w, \stdClass $op): void
    {
        $op = $this->s->get('ai_processing_operations', $w, $op->id);
        if ($op->feature !== 'voice') {
            return;
        }
        $expired = $op->expires_at && strtotime($op->expires_at) <= time();
        $stale = $op->lease_until && strtotime($op->lease_until) <= time();
        if ($expired || $stale) {
            $this->finish($w, $op->id, ['state' => $op->state === 'sending' ? 'reconciling' : 'failed', 'error' => $op->state === 'sending' ? 'processing_outcome_unknown' : 'voice_expired']);
            $this->removeAudio($op, Scope::decode(Crypt::decryptString($op->payload)));
            if ($expired) {
                $this->s->table('ai_processing_operations', $w)->where('id', $op->id)->update(['result' => null]);
            }
        }
    }
}
