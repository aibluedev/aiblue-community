<?php

namespace App\Platform\Processing;

use App\Contracts\RecordingTranscription;
use App\Infrastructure\Processing\Transcription;
use App\Jobs\PrepareRecording;
use App\Jobs\TranscribeRecording;
use App\Platform\AI\Credentials;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Documents\Library;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Private uploaded audio; all paid processing still goes through the existing Broker. */
final class Recordings implements RecordingTranscription
{
    public const LANGUAGES = ['auto', 'en', 'pt', 'es', 'fr', 'it', 'de', 'ru', 'ar', 'hi', 'zh-cn'];

    public const FORMATS = ['mp3', 'wav', 'webm', 'm4a', 'ogg'];

    public function __construct(private Scope $s, private Settings $settings) {}

    /** @return array<string,mixed> */
    public function metadata(string $w): array
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        $cfg = $this->settings->get($w, 'transcription');
        $c = app(Credentials::class)->metadata($w);
        $worker = Cache::has('transcription-worker-heartbeat');
        $canPrepare = app(RecordingProbe::class)->available() && $worker;
        $reason = ! $cfg?->enabled ? 'transcription_not_configured' : (! $c['verified_at'] || ! $c['spending_enabled'] ? 'provider_not_ready' : (! $canPrepare ? 'transcription_worker_unavailable' : null));

        return ['ready' => $reason === null, 'can_prepare' => $canPrepare, 'reason' => $reason, 'provider' => 'openai', 'model' => $cfg->model ?? 'gpt-transcribe', 'languages' => self::LANGUAGES, 'formats' => self::FORMATS, 'max_bytes' => config('processing.recording_bytes'), 'max_seconds' => config('processing.recording_seconds'), 'retention_days' => config('processing.recording_retention_days'), 'max_segments' => 6, 'segment_seconds' => 600, 'boundary_overlap_seconds' => 5, 'enabled' => (bool) $cfg?->enabled, 'budget_seconds' => $cfg->budget_limit ?? 0, 'used_seconds' => $cfg->used ?? 0, 'reserved_seconds' => $cfg->reserved ?? 0];
    }

    private function owned(string $w, string $project, string $id, bool $lock = false): \stdClass
    {
        $this->s->get('ai_projects', $w, $project);

        return $this->s->table('audio_recordings', $w)->where('project_id', $project)->where('principal_id', app(TenantContext::class)->userId())->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    private function segments(string $w, string $id): Builder
    {
        return $this->s->table('audio_recording_segments', $w)->where('recording_id', $id);
    }

    /** @return array<string,mixed> */
    public function listing(string $w, string $project, int $page): array
    {
        $this->s->get('ai_projects', $w, $project);
        $q = $this->s->table('audio_recordings', $w)->where('project_id', $project)->where('principal_id', app(TenantContext::class)->userId());
        $total = (clone $q)->count();
        $items = $q->orderByDesc('created_at')->orderBy('id')->offset((max(1, $page) - 1) * 25)->limit(25)->get()->map(function ($r) {
            $source = Scope::decode(Crypt::decryptString($r->private_source));

            return ['id' => $r->id, 'name' => $source['name'], 'created_at' => $r->created_at];
        })->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 25))];
    }

    private function path(\stdClass $r, string $path): void
    {
        $prefix = $r->tenant_id.'/'.$r->workspace_id.'/recordings/'.$r->id.'/';
        abort_unless(str_starts_with($path, $prefix) && preg_match('/\A(?:original\.bin|segment-000[1-6]\.wav)\z/', substr($path, strlen($prefix))), 422, 'transcription_storage_boundary');
    }

    private function capacity(string $w, string $project, int $bytes, bool $new): void
    {
        $q = $this->s->table('audio_recordings', $w)->where('project_id', $project)->where('principal_id', app(TenantContext::class)->userId())->whereNull('purged_at');
        $used = (int) (clone $q)->sum('bytes') + (int) (clone $q)->sum('prepared_bytes');
        abort_unless((! $new || (clone $q)->count() < config('processing.recording_project_count')) && $used + $bytes <= config('processing.recording_project_bytes'), 422, 'transcription_storage_limit');
    }

    public function upload(string $w, string $project, UploadedFile $file, string $language, string $key): string
    {
        return DB::transaction(fn () => $this->storeUpload($w, $project, $file, $language, $key));
    }

    private function storeUpload(string $w, string $project, UploadedFile $file, string $language, string $key): string
    {
        $this->s->get('ai_projects', $w, $project);
        app(PlanFoundation::class)->assertAllowed($w, 'voice');
        abort_unless(in_array($language, self::LANGUAGES, true), 422, 'transcription_language_unsupported');
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key) === 1, 422, 'idempotency_key_required');
        abort_unless(in_array(strtolower($file->getClientOriginalExtension()), self::FORMATS, true) && $file->getSize() >= 64 && $file->getSize() <= config('processing.recording_bytes'), 422, 'transcription_file_limit');
        $sha = hash_file('sha256', $file->getRealPath());
        abort_unless(is_string($sha), 422, 'transcription_source_integrity');
        $hash = hash('sha256', Scope::json([$sha, $language]));
        $this->s->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $q = $this->s->table('audio_recordings', $w)->where('project_id', $project)->where('principal_id', app(TenantContext::class)->userId())->where('mutation_key', $key);
        if ($r = $q->first()) {
            abort_unless(hash_equals($r->request_hash, $hash), 409, 'processing_key_conflict');

            return $r->id;
        }
        $this->capacity($w, $project, $file->getSize(), true);
        abort_unless($this->metadata($w)['can_prepare'], 503, 'transcription_worker_unavailable');
        $id = (string) Str::uuid();
        $object = app(TenantContext::class)->tenantId().'/'.$w.'/recordings/'.$id.'/original.bin';
        $stream = fopen($file->getRealPath(), 'rb');
        abort_unless(is_resource($stream), 503, 'private_storage_unavailable');
        try {
            abort_unless(Storage::disk('local')->put($object, $stream) === true, 503, 'private_storage_unavailable');
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($object);
            throw $e;
        } finally {
            fclose($stream);
        }
        try {
            $name = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', $file->getClientOriginalName()) ?? 'recording', 0, 160);
            $this->s->insert('audio_recordings', $w, ['id' => $id, 'project_id' => $project, 'principal_id' => app(TenantContext::class)->userId(), 'mutation_key' => $key, 'request_hash' => $hash, 'bytes' => $file->getSize(), 'language' => $language, 'private_source' => Crypt::encryptString(Scope::json(['object' => $object, 'sha256' => $sha, 'name' => $name, 'mime' => $file->getMimeType()])), 'expires_at' => now()->addDays(config('processing.recording_retention_days'))]);
            PrepareRecording::dispatch(app(TenantContext::class)->userId(), app(TenantContext::class)->tenantId(), $w, $id);

            return $id;
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($object);
            throw $e;
        }
    }

    public function prepare(int $actor, string $tenant, string $w, string $id): void
    {
        $within = fn ($f) => app(TenantContext::class)->run($actor, $tenant, $f);
        $r = null;
        $copied = [];
        try {
            $r = $within(function () use ($w, $id) {
                $row = $this->s->get('audio_recordings', $w, $id);
                $row = $this->owned($w, $row->project_id, $id, true);
                if ($row->state !== 'queued' || strtotime($row->expires_at) <= now()->timestamp) {
                    return null;
                }
                $this->s->table('audio_recordings', $w)->where('id', $id)->update(['state' => 'preparing', 'lease_until' => now()->addSeconds(240), 'updated_at' => now()]);

                return $row;
            });
            if (! $r) {
                return;
            }
            $source = Scope::decode(Crypt::decryptString($r->private_source));
            $this->path($r, $source['object']);
            $disk = Storage::disk('local');
            abort_unless($disk->exists($source['object']) && $disk->size($source['object']) <= config('processing.recording_bytes'), 422, 'transcription_file_limit');
            $audio = app(RecordingProbe::class)->inspect($source['object'], $source['sha256'], function ($stream, $ordinal) use ($tenant, $w, $id, $disk, &$copied) {
                $object = $tenant.'/'.$w.'/recordings/'.$id.'/segment-'.str_pad((string) $ordinal, 4, '0', STR_PAD_LEFT).'.wav';
                $copied[] = $object;
                abort_unless($disk->put($object, $stream) === true, 503, 'private_storage_unavailable');

                return $object;
            });
            abort_unless($audio['signal_present'], 422, 'voice_no_speech');
            $saved = $within(function () use ($w, $r, $id, $audio) {
                $fresh = $this->owned($w, $r->project_id, $id, true);
                if ($fresh->state !== 'preparing' || strtotime($fresh->expires_at) <= now()->timestamp || strtotime($fresh->lease_until) <= now()->timestamp) {
                    return false;
                }
                $this->s->table('ai_projects', $w)->where('id', $r->project_id)->lockForUpdate()->firstOrFail();
                $bytes = array_sum(array_column($audio['segments'], 'bytes'));
                $this->capacity($w, $r->project_id, $bytes, false);
                foreach ($audio['segments'] as $segment) {
                    $this->path($r, $segment['object']);
                    $this->s->insert('audio_recording_segments', $w, ['project_id' => $r->project_id, 'recording_id' => $id, 'ordinal' => $segment['ordinal'], 'private_prepared' => Crypt::encryptString(Scope::json($segment))]);
                }
                $this->s->table('audio_recordings', $w)->where('id', $id)->update(['state' => 'ready', 'lease_until' => null, 'prepared_bytes' => $bytes, 'private_prepared' => Crypt::encryptString(Scope::json(['seconds' => $audio['seconds'], 'segments' => count($audio['segments']), 'coverage_basis' => 'full_offline_decode_with_contiguous_core_audio_spans'])), 'updated_at' => now()]);

                return true;
            });
            if (! $saved) {
                foreach ($copied as $path) {
                    $disk->delete($path);
                }
            }
        } catch (\Throwable $e) {
            foreach ($copied as $path) {
                Storage::disk('local')->delete($path);
            }
            if ($r) {
                try {
                    $code = $e instanceof HttpExceptionInterface && preg_match('/\A(?:voice|transcription)_[a-z_]+\z/', $e->getMessage()) ? $e->getMessage() : 'transcription_preparation_failed';
                    $within(fn () => $this->s->table('audio_recordings', $w)->where('id', $id)->where('state', 'preparing')->update(['state' => 'failed', 'error_code' => $code, 'lease_until' => null, 'updated_at' => now()]));
                } catch (\Throwable) { /* No privileged fallback after revoked access. */
                }
            }
        }
    }

    public function start(string $w, string $project, string $id): void
    {
        DB::transaction(fn () => $this->submitReady($w, $project, $id));
    }

    private function submitReady(string $w, string $project, string $id): void
    {
        $r = $this->owned($w, $project, $id, true);
        if ($r->state === 'submitted') {
            return; // The same immutable segment operations, never a second generation.
        }
        abort_unless($r->state === 'ready' && strtotime($r->expires_at) > now()->timestamp, 422, 'transcription_not_ready');
        app(PlanFoundation::class)->assertAllowed($w, 'voice');
        $meta = $this->metadata($w);
        abort_unless($meta['ready'], 422, $meta['reason']);
        $segments = $this->segments($w, $id)->orderBy('ordinal')->get();
        abort_unless($segments->count() >= 1 && $segments->count() <= 6, 422, 'transcription_coverage_invalid');
        foreach ($segments as $segment) {
            $p = Scope::decode(Crypt::decryptString($segment->private_prepared));
            $reserve = (int) ceil($p['end_seconds'] - $p['start_seconds']) + 1;
            $op = app(Broker::class)->submit($w, $project, 'transcription', [...$p, 'recording_id' => $id, 'segment_id' => $segment->id, 'model' => $meta['model'], 'provider' => 'openai', 'language' => $r->language, 'credential_fingerprint' => app(Credentials::class)->metadata($w)['fingerprint']], $segment->id, $reserve);
            $this->s->table('ai_processing_operations', $w)->where('id', $op->id)->update(['expires_at' => $r->expires_at]);
            $this->segments($w, $id)->where('id', $segment->id)->update(['operation_id' => $op->id, 'updated_at' => now()]);
        }
        $this->s->table('audio_recordings', $w)->where('id', $id)->update(['state' => 'submitted', 'updated_at' => now()]);
    }

    private function stopLater(string $w, string $recording, int $ordinal): void
    {
        foreach ($this->segments($w, $recording)->where('ordinal', '>', $ordinal)->get() as $segment) {
            if ($segment->operation_id) {
                $op = $this->s->get('ai_processing_operations', $w, $segment->operation_id);
                if (in_array($op->state, ['queued', 'preparing'], true)) {
                    app(Broker::class)->finish($w, $op->id, 'transcription', ['state' => 'cancelled', 'error' => 'transcription_previous_segment_incomplete']);
                    $record = $this->s->get('audio_recordings', $w, $recording);
                    $prepared = Scope::decode(Crypt::decryptString($segment->private_prepared));
                    $this->path($record, $prepared['object']);
                    Storage::disk('local')->delete($prepared['object']);
                }
            }
        }
    }

    public function execute(int $actor, string $tenant, string $w, string $id): void
    {
        $ctx = app(TenantContext::class);
        $within = fn ($f) => $ctx->run($actor, $tenant, fn () => $ctx->accountingOperation($id, $f));
        $prepared = null;
        $sent = false;
        try {
            $prepared = $within(function () use ($w, $id) {
                $old = $this->s->table('ai_processing_operations', $w)->where('id', $id)->where('feature', 'transcription')->where('principal_id', app(TenantContext::class)->userId())->firstOrFail();
                $p = Scope::decode(Crypt::decryptString($old->payload));
                $r = $this->owned($w, $old->project_id, $p['recording_id'], true);
                $op = $this->s->table('ai_processing_operations', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
                if ($op->state !== 'queued') {
                    return null;
                }
                app(Participation::class)->authorize($w, $op->project_id);
                app(PlanFoundation::class)->assertAllowed($w, 'voice');
                $previousIds = $this->segments($w, $r->id)->where('ordinal', '<', $p['ordinal'])->pluck('operation_id');
                $previous = $this->s->table('ai_processing_operations', $w)->whereIn('id', $previousIds)->pluck('state')->all();
                if ($r->state !== 'submitted' || strtotime($r->expires_at) <= now()->timestamp || array_diff($previous, ['completed']) !== []) {
                    if (array_intersect($previous, ['queued', 'preparing', 'sending']) === [] || $r->state !== 'submitted') {
                        app(Broker::class)->finish($w, $id, 'transcription', ['state' => 'cancelled', 'error' => 'transcription_previous_segment_incomplete']);
                    }

                    return null;
                }
                $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => 'preparing', 'lease_until' => now()->addSeconds(240), 'updated_at' => now()]);

                return ['op' => $op, 'payload' => $p, 'recording' => $r];
            });
            if (! $prepared) {
                return;
            }
            $p = $prepared['payload'];
            $this->path($prepared['recording'], $p['object']);
            $disk = Storage::disk('local');
            abort_unless($disk->exists($p['object']) && $disk->size($p['object']) <= 19400000, 422, 'transcription_not_ready');
            $bytes = $disk->get($p['object']);
            abort_unless(hash_equals($p['sha256'], hash('sha256', $bytes)), 422, 'transcription_source_integrity');
            $authorization = $within(function () use ($w, $id, $p, $prepared) {
                $r = $this->owned($w, $prepared['op']->project_id, $p['recording_id'], true);
                $op = $this->s->table('ai_processing_operations', $w)->where('id', $id)->where('feature', 'transcription')->lockForUpdate()->firstOrFail();
                app(Participation::class)->authorize($w, $op->project_id);
                abort_unless($r->state === 'submitted' && strtotime($r->expires_at) > now()->timestamp && $op->state === 'preparing' && ! $op->cancel_requested && strtotime($op->lease_until) > now()->timestamp, 422, 'transcription_cancelled');
                app(PlanFoundation::class)->assertAllowed($w, 'voice');
                $cfg = $this->s->get('ai_processing_settings', $w, $op->setting_id);
                $c = app(Credentials::class)->metadata($w);
                abort_unless($cfg->enabled && $cfg->generation === $op->generation && $cfg->model === $p['model'] && hash_equals($p['credential_fingerprint'], $c['fingerprint']) && $c['verified_at'] && $c['spending_enabled'], 422, 'processing_configuration_changed');
                if ($e = app(CreditEngine::class)->forOperation($w, $id)) {
                    app(CreditEngine::class)->reserve($w, $e->id, 'operation', $op->held, 0, false, $id);
                }
                $key = app(Credentials::class)->key($w);
                $this->s->table('ai_processing_operations', $w)->where('id', $id)->update(['state' => 'sending', 'updated_at' => now()]);
                $this->segments($w, $r->id)->where('id', $p['segment_id'])->update(['dispatch_claimed_at' => now(), 'updated_at' => now()]);

                return ['key' => $key, 'cfg' => $cfg, 'reserve' => $op->held];
            });
            $sent = true;
            $result = app(Transcription::class)->execute($authorization['cfg'], $authorization['key'], $bytes, 'wav', (int) ceil($p['end_seconds'] - $p['start_seconds']), $p['language'], $authorization['reserve'], true);
            $within(function () use ($w, $id, $result, $p) {
                $this->owned($w, $this->s->get('ai_processing_operations', $w, $id)->project_id, $p['recording_id'], true);
                app(Broker::class)->finish($w, $id, 'transcription', $result);
                if ($this->s->get('ai_processing_operations', $w, $id)->state !== 'completed') {
                    $this->stopLater($w, $p['recording_id'], $p['ordinal']);
                }
            });
        } catch (\Throwable $e) {
            try {
                $within(function () use ($w, $id, $e, $sent) {
                    $op = $this->s->get('ai_processing_operations', $w, $id);
                    $p = Scope::decode(Crypt::decryptString($op->payload));
                    $this->owned($w, $op->project_id, $p['recording_id'], true);
                    $code = $e instanceof HttpExceptionInterface && preg_match('/\A(?:processing|transcription)_[a-z_]+\z/', $e->getMessage()) ? $e->getMessage() : 'transcription_preparation_failed';
                    app(Broker::class)->finish($w, $id, 'transcription', ['state' => $sent ? 'reconciling' : 'failed', 'error' => $sent ? 'processing_outcome_unknown' : $code]);
                    $this->stopLater($w, $p['recording_id'], $p['ordinal']);
                });
            } catch (\Throwable) { /* Revocation never triggers privileged access or historical release. */
            }
        } finally {
            if ($prepared) {
                Storage::disk('local')->delete($prepared['payload']['object']);
            }
        }
    }

    /** @return array<string,mixed> */
    public function view(string $w, string $project, string $id): array
    {
        $r = $this->owned($w, $project, $id);
        $source = Scope::decode(Crypt::decryptString($r->private_source));
        $preparation = $r->private_prepared ? Scope::decode(Crypt::decryptString($r->private_prepared)) : null;
        $expired = strtotime($r->expires_at) <= now()->timestamp;
        $segments = [];
        $states = [];
        $model = 'gpt-transcribe';
        foreach ($this->segments($w, $id)->orderBy('ordinal')->get() as $segment) {
            $p = Scope::decode(Crypt::decryptString($segment->private_prepared));
            $op = $segment->operation_id ? $this->s->get('ai_processing_operations', $w, $segment->operation_id) : null;
            $result = ! $expired && $op?->result ? Scope::decode(Crypt::decryptString($op->result)) : null;
            $usage = $op ? $this->s->table('ai_processing_usage', $w)->where('operation_id', $op->id)->first(['units', 'usage', 'basis']) : null;
            if ($op) {
                $model = Scope::decode(Crypt::decryptString($op->payload))['model'];
                $states[] = $op->state;
            }
            $segments[] = ['ordinal' => $segment->ordinal, 'state' => $op->state ?? 'ready', 'error' => $op?->error_code, 'operation_id' => $op?->id, 'start_seconds' => $p['start_seconds'], 'end_seconds' => $p['end_seconds'], 'core_start_seconds' => $p['core_start_seconds'], 'core_end_seconds' => $p['core_end_seconds'], 'dispatch_claimed' => $segment->dispatch_claimed_at !== null, 'transcript' => $result['text'] ?? null, 'detected_languages' => $result['languages'] ?? [], 'language_basis' => $result['language_basis'] ?? null, 'available_receipt_seconds' => $result['usage_receipt']['seconds'] ?? null, 'usage' => $usage ? ['units' => $usage->units, 'reported_seconds' => Scope::decode($usage->usage)['seconds'] ?? null, 'basis' => $usage->basis] : null];
        }
        $joined = app(TranscriptAssembly::class)->join($segments);
        $state = $r->state;
        if ($r->state === 'submitted' || $r->state === 'cancelled') {
            $active = array_intersect(['queued', 'preparing', 'sending'], $states) !== [];
            $state = in_array('reconciling', $states, true) ? 'reconciling' : ($r->state === 'cancelled' ? ($active ? 'cancelling' : 'cancelled') : ($active ? 'processing' : (array_diff($states, ['completed']) === [] ? 'completed' : ($joined['text'] !== '' ? 'partial' : 'failed'))));
        }
        $required = (int) array_sum(array_map(fn ($segment) => (int) ceil($segment['end_seconds'] - $segment['start_seconds']) + 1, $segments));

        return ['required_reservation_seconds' => $required, 'id' => $id, 'name' => $source['name'], 'sha256' => $source['sha256'], 'bytes' => $r->bytes, 'state' => $expired ? 'expired' : $state, 'error' => $expired ? 'transcription_expired' : $r->error_code, 'selected_language' => $r->language, 'model' => $model, 'provider' => 'openai', 'seconds' => $preparation['seconds'] ?? null, 'segments' => $segments, 'boundaries' => $joined['boundaries'], 'coverage_meaning' => 'local_audio_spans_not_word_timestamps_or_accuracy_proof', 'transcript' => $joined['text'], 'partial' => $state !== 'completed' && $joined['text'] !== '', 'document_id' => $r->document_id, 'expires_at' => CarbonImmutable::parse($r->expires_at)->toIso8601String()];
    }

    public function cancel(string $w, string $project, string $id): void
    {
        $r = $this->owned($w, $project, $id, true);
        if (in_array($this->view($w, $project, $id)['state'], ['completed', 'failed', 'partial', 'cancelled', 'expired', 'reconciling'], true)) {
            return;
        }
        $this->s->table('audio_recordings', $w)->where('id', $id)->update(['state' => 'cancelled', 'updated_at' => now()]);
        foreach ($this->segments($w, $id)->get() as $segment) {
            if ($segment->operation_id) {
                $op = $this->s->table('ai_processing_operations', $w)->where('id', $segment->operation_id)->lockForUpdate()->firstOrFail();
                if (in_array($op->state, ['queued', 'preparing', 'sending'], true)) {
                    $this->s->table('ai_processing_operations', $w)->where('id', $op->id)->update(['cancel_requested' => true]);
                    if ($op->state !== 'sending') {
                        app(Broker::class)->finish($w, $op->id, 'transcription', ['state' => 'cancelled']);
                    }
                }
            }
            $p = Scope::decode(Crypt::decryptString($segment->private_prepared));
            $this->path($r, $p['object']);
            Storage::disk('local')->delete($p['object']);
        }
    }

    /** @return array<string,mixed> */
    public function saveDocument(string $w, string $project, string $id, string $title): array
    {
        $r = $this->owned($w, $project, $id, true);
        if ($r->document_id) {
            return app(Library::class)->view($w, $project, $r->document_id);
        }
        $view = $this->view($w, $project, $id);
        abort_unless($view['transcript'] !== '', 422, 'transcription_not_available');
        $d = app(Library::class)->create($w, $project, ['title' => $title, 'content' => $view['transcript'], 'visibility' => 'private'], 'transcript-'.$id);
        $this->s->table('audio_recordings', $w)->where('id', $id)->update(['document_id' => $d['id'], 'updated_at' => now()]);

        return $d;
    }

    private function purgeExpired(string $w, \stdClass $r): void
    {
        foreach ($this->segments($w, $r->id)->get() as $segment) {
            $p = Scope::decode(Crypt::decryptString($segment->private_prepared));
            $this->path($r, $p['object']);
            Storage::disk('local')->delete($p['object']);
            if ($segment->operation_id) {
                $op = $this->s->get('ai_processing_operations', $w, $segment->operation_id);
                // Retention authority is not another user's financial settlement authority.
                // A revoked owner's holds remain available for an authorized accounting review.
                if ($r->principal_id === app(TenantContext::class)->userId()) {
                    app(Broker::class)->finish($w, $op->id, 'transcription', ['state' => $op->state === 'sending' ? 'reconciling' : 'failed', 'error' => $op->state === 'sending' ? 'processing_outcome_unknown' : 'transcription_expired']);
                }
                $this->s->table('ai_processing_operations', $w)->where('id', $op->id)->update(['result' => null]);
            }
        }
        $source = Scope::decode(Crypt::decryptString($r->private_source));
        $this->path($r, $source['object']);
        Storage::disk('local')->delete($source['object']);
        // Also remove a bounded copy interrupted before its segment metadata committed.
        foreach (range(1, 6) as $ordinal) {
            $path = $r->tenant_id.'/'.$w.'/recordings/'.$r->id.'/segment-'.str_pad((string) $ordinal, 4, '0', STR_PAD_LEFT).'.wav';
            $this->path($r, $path);
            abort_unless(Storage::disk('local')->delete($path) === true, 503, 'private_storage_unavailable');
        }
        abort_unless(! Storage::disk('local')->exists($source['object']), 503, 'private_storage_unavailable');
        $this->s->table('audio_recordings', $w)->where('id', $r->id)->update(['purged_at' => now()]);
    }

    /** Recovery queues only unclaimed work. Claimed/uncertain attempts never dispatch again. */
    public function drain(): void
    {
        foreach (DB::table('tenant_memberships')->orderBy('tenant_id')->orderBy('user_id')->cursor() as $member) {
            try {
                app(TenantContext::class)->run($member->user_id, $member->tenant_id, function () use ($member) {
                    foreach (DB::table('audio_recordings')->where('principal_id', $member->user_id)->whereNull('purged_at')->orderBy('updated_at')->orderBy('id')->limit(50)->get() as $r) {
                        $w = $r->workspace_id;
                        app(TenantContext::class)->authorizeWorkspace($w);
                        $expired = strtotime($r->expires_at) <= now()->timestamp;
                        if ($expired) {
                            $this->purgeExpired($w, $r);

                            continue;
                        }
                        if ($r->state === 'queued') {
                            PrepareRecording::dispatch($member->user_id, $member->tenant_id, $w, $r->id);
                        }
                        if ($r->state === 'preparing' && $r->lease_until && strtotime($r->lease_until) <= now()->timestamp) {
                            $this->s->table('audio_recordings', $w)->where('id', $r->id)->update(['state' => 'failed', 'error_code' => 'transcription_preparation_failed', 'lease_until' => null]);
                        }
                        foreach ($this->segments($w, $r->id)->orderBy('ordinal')->get() as $segment) {
                            if ($segment->operation_id) {
                                $op = $this->s->get('ai_processing_operations', $w, $segment->operation_id);
                                if ($op->lease_until && strtotime($op->lease_until) <= now()->timestamp) {
                                    app(Broker::class)->finish($w, $op->id, 'transcription', ['state' => $op->state === 'sending' ? 'reconciling' : 'failed', 'error' => $op->state === 'sending' ? 'processing_outcome_unknown' : 'transcription_expired']);
                                    if ($op->state === 'sending') {
                                        $this->stopLater($w, $r->id, $segment->ordinal);
                                    }
                                } elseif ($op->state === 'queued' && $r->state === 'submitted') {
                                    TranscribeRecording::dispatch($member->user_id, $member->tenant_id, $w, $op->id);
                                }
                            }
                        }
                        $this->s->table('audio_recordings', $w)->where('id', $r->id)->update(['updated_at' => now()]);
                    }
                    if ($member->role === 'admin') {
                        DB::select("select set_config('platform.audio_expiry_maintenance', '1', true)");
                        foreach (DB::table('audio_recordings')->where('tenant_id', $member->tenant_id)->whereNull('purged_at')->whereRaw('expires_at <= CURRENT_TIMESTAMP')->orderBy('expires_at')->limit(50)->get() as $expiredRecording) {
                            app(TenantContext::class)->authorizeWorkspace($expiredRecording->workspace_id);
                            $this->purgeExpired($expiredRecording->workspace_id, $expiredRecording);
                        }
                    }
                });
            } catch (HttpExceptionInterface $e) {
                if (! in_array($e->getStatusCode(), [403, 404], true)) {
                    throw $e;
                }
            }
        }
    }
}
