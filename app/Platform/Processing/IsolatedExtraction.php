<?php

namespace App\Platform\Processing;

use App\Platform\AI\Scope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class IsolatedExtraction
{
    /** @return array<string,mixed> */
    public function run(string $bytes, string $mime): array
    {
        $lock = Cache::lock('parser-capacity:global', 310);
        abort_unless($lock->get(), 503, 'parser_busy');
        $id = (string) Str::uuid();
        $root = storage_path('app/parser');
        try {
            if (! is_dir($root)) {
                mkdir($root, 0770, true);
            }file_put_contents($root.'/'.$id.'.bin', $bytes, LOCK_EX);
            file_put_contents($root.'/'.$id.'.tmp', Scope::json(['id' => $id, 'mime' => $mime, 'sha256' => hash('sha256', $bytes)]), LOCK_EX);
            rename($root.'/'.$id.'.tmp', $root.'/'.$id.'.job');
            $end = microtime(true) + 240;
            while (! is_file($root.'/'.$id.'.result') && microtime(true) < $end) {
                usleep(250000);
            }abort_unless(is_file($root.'/'.$id.'.result') && filesize($root.'/'.$id.'.result') < 1000000, 422, 'audio_parser_unavailable');

            $raw = file_get_contents($root.'/'.$id.'.result');
            abort_unless(is_string($raw), 422);

            return Scope::decode($raw);
        } finally {
            $lock->release();
            foreach (['.bin', '.job', '.tmp', '.result'] as $s) {
                if (is_file($root.'/'.$id.$s)) {
                    unlink($root.'/'.$id.$s);
                }
            }
        }
    }
}
