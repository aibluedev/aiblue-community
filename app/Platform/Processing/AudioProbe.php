<?php

namespace App\Platform\Processing;

use App\Platform\AI\Scope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Audio-only offline exchange. The existing document parser ignores .audiojob files. */
class AudioProbe
{
    public function available(): bool
    {
        $path = storage_path('app/parser/audio-heartbeat');
        clearstatcache(true, $path);

        return is_file($path) && filemtime($path) >= time() - 30;
    }

    /** @return array{wav:string,seconds:float,signal_present:bool} */
    public function inspect(string $bytes): array
    {
        $lock = Cache::lock('audio-probe-capacity', 90);
        abort_unless($lock->get(), 503, 'voice_validator_busy');
        $root = storage_path('app/parser');
        $id = (string) Str::uuid();
        try {
            abort_unless($this->available() && strlen($bytes) <= config('processing.voice_bytes'), 503, 'voice_validator_unavailable');
            file_put_contents($root.'/'.$id.'.audio.bin', $bytes, LOCK_EX);
            file_put_contents($root.'/'.$id.'.audiotmp', Scope::json(['id' => $id, 'sha256' => hash('sha256', $bytes)]), LOCK_EX);
            rename($root.'/'.$id.'.audiotmp', $root.'/'.$id.'.audiojob');
            $deadline = microtime(true) + 55;
            while (! is_file($root.'/'.$id.'.audioresult') && microtime(true) < $deadline) {
                usleep(100000);
            }
            abort_unless(is_file($root.'/'.$id.'.audioresult') && filesize($root.'/'.$id.'.audioresult') < 10000, 422, 'voice_validation_failed');
            $raw = file_get_contents($root.'/'.$id.'.audioresult');
            abort_unless(is_string($raw), 422, 'voice_validation_failed');
            $r = Scope::decode($raw);
            abort_unless(($r['status'] ?? '') === 'ready', 422, $r['error'] ?? 'voice_validation_failed');
            $path = $root.'/'.$id.'.wav';
            abort_unless(is_file($path) && ! is_link($path) && filesize($path) <= 4000000 && $r['seconds'] > 0 && $r['seconds'] <= config('processing.voice_seconds'), 422, 'voice_audio_limit');
            $wav = file_get_contents($path);
            abort_unless(is_string($wav) && hash_equals($r['wav_sha256'], hash('sha256', $wav)), 422, 'voice_validation_failed');

            return ['wav' => $wav, 'seconds' => (float) $r['seconds'], 'signal_present' => (bool) $r['signal_present']];
        } finally {
            foreach (['.audio.bin', '.audiotmp', '.audiojob', '.audioresult', '.audiowriting', '.wav'] as $suffix) {
                if (is_file($root.'/'.$id.$suffix)) {
                    unlink($root.'/'.$id.$suffix);
                }
            }
            $lock->release();
        }
    }
}
