<?php

namespace App\Platform\Processing;

use App\Platform\AI\Scope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Streamed exchange with the existing network-isolated FFmpeg audio processor. */
class RecordingProbe
{
    public function available(): bool
    {
        $path = storage_path('app/parser/audio-heartbeat');
        clearstatcache(true, $path);

        return is_file($path) && filemtime($path) >= time() - 180;
    }

    /** @param \Closure(resource,int):string $store
     * @return array<string,mixed> */
    public function inspect(string $object, string $sha, \Closure $store): array
    {
        $lock = Cache::lock('audio-probe-capacity', 200);
        abort_unless($lock->get(), 503, 'voice_validator_busy');
        $root = storage_path('app/parser');
        $id = (string) Str::uuid();
        try {
            abort_unless($this->available(), 503, 'voice_validator_unavailable');
            $input = Storage::disk('local')->readStream($object);
            $output = fopen($root.'/'.$id.'.audio.bin', 'xb');
            try {
                abort_unless(is_resource($input) && is_resource($output), 503, 'private_storage_unavailable');
                $bytes = stream_copy_to_stream($input, $output, config('processing.recording_bytes') + 1);
                abort_unless($bytes >= 64 && $bytes <= config('processing.recording_bytes'), 422, 'transcription_file_limit');
            } finally {
                if (is_resource($input)) {
                    fclose($input);
                }
                if (is_resource($output)) {
                    fclose($output);
                }
            }
            $actual = hash_file('sha256', $root.'/'.$id.'.audio.bin');
            abort_unless(is_string($actual) && hash_equals($sha, $actual), 422, 'transcription_source_integrity');
            file_put_contents($root.'/'.$id.'.audiotmp', Scope::json(['id' => $id, 'sha256' => $sha, 'profile' => 'recording']), LOCK_EX);
            rename($root.'/'.$id.'.audiotmp', $root.'/'.$id.'.audiojob');
            $deadline = microtime(true) + 160;
            while (! is_file($root.'/'.$id.'.audioresult') && microtime(true) < $deadline) {
                usleep(100000);
            }
            $resultPath = $root.'/'.$id.'.audioresult';
            abort_unless(is_file($resultPath) && ! is_link($resultPath) && filesize($resultPath) < 16000, 422, 'transcription_preparation_failed');
            $r = Scope::decode((string) file_get_contents($resultPath));
            abort_unless(($r['status'] ?? '') === 'ready', 422, 'transcription_audio_format_or_duration');
            abort_unless(is_numeric($r['seconds'] ?? null) && $r['seconds'] >= 0.2 && $r['seconds'] <= config('processing.recording_seconds') && count($r['segments'] ?? []) === (int) ceil($r['seconds'] / 600) && count($r['segments']) <= 6, 422, 'transcription_coverage_invalid');
            $segments = [];
            foreach ($r['segments'] as $i => $segment) {
                $ordinal = $i + 1;
                $name = $id.'.segment-'.str_pad((string) $ordinal, 4, '0', STR_PAD_LEFT).'.wav';
                $path = $root.'/'.$name;
                $coreStart = $i * 600;
                $coreEnd = min($r['seconds'], $ordinal * 600);
                abort_unless($segment['ordinal'] === $ordinal && $segment['file'] === $name && $segment['core_start_seconds'] == $coreStart && $segment['core_end_seconds'] == $coreEnd && $segment['start_seconds'] == max(0, $coreStart - 2.5) && $segment['end_seconds'] == min($r['seconds'], $coreEnd + 2.5), 422, 'transcription_coverage_invalid');
                $actual = is_file($path) ? hash_file('sha256', $path) : false;
                abort_unless(is_file($path) && ! is_link($path) && filesize($path) === $segment['bytes'] && $segment['bytes'] <= 19400000 && is_string($actual) && hash_equals($segment['sha256'], $actual), 422, 'transcription_source_integrity');
                $stream = fopen($path, 'rb');
                abort_unless(is_resource($stream), 503, 'private_storage_unavailable');
                try {
                    $stored = $store($stream, $ordinal);
                } finally {
                    fclose($stream);
                }
                unset($segment['file']);
                $segments[] = [...$segment, 'object' => $stored];
            }

            return ['seconds' => (float) $r['seconds'], 'signal_present' => (bool) ($r['signal_present'] ?? false), 'segments' => $segments];
        } finally {
            foreach (array_merge(['.audio.bin', '.audiotmp', '.audiojob', '.audioresult', '.audiowriting', '.recording.wav'], array_map(fn ($i) => '.segment-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT).'.wav', range(1, 6))) as $suffix) {
                $path = $root.'/'.$id.$suffix;
                if (is_file($path) && ! is_link($path)) {
                    unlink($path);
                }
            }
            $lock->release();
        }
    }
}
