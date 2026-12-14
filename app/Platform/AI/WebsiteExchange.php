<?php

namespace App\Platform\AI;

use Illuminate\Support\Str;

/** File-only broker to the credential-free outbound worker. No HTTP in the app process. */
class WebsiteExchange
{
    /** @param array<string,mixed> $configuration
     * @return array<string,mixed> */
    public function crawl(array $configuration): array
    {
        $root = storage_path('app/website-exchange');
        $id = (string) Str::uuid();
        $input = Scope::json($configuration);
        abort_unless(strlen($input) <= 8192, 422, 'website_job_size');
        if (! is_dir($root)) {
            mkdir($root, 0770, true);
        }
        try {
            abort_unless(file_put_contents($root.'/'.$id.'.tmp', $input, LOCK_EX) === strlen($input), 503, 'website_worker_unavailable');
            abort_unless(rename($root.'/'.$id.'.tmp', $root.'/'.$id.'.job'), 503, 'website_worker_unavailable');
            $deadline = microtime(true) + (int) config('website_knowledge.worker_seconds', 110);
            while (! is_file($root.'/'.$id.'.result') && microtime(true) < $deadline) {
                usleep(250000);
            }
            $path = $root.'/'.$id.'.result';
            abort_unless(is_file($path) && ! is_link($path) && filesize($path) <= 8000000, 503, 'website_worker_unavailable');
            $raw = file_get_contents($path);
            abort_unless(is_string($raw), 503, 'website_worker_unavailable');
            $result = Scope::decode($raw);
            abort_unless(is_string($result['request_sha256'] ?? null) && hash_equals(hash('sha256', $input), $result['request_sha256']), 422, 'website_worker_receipt_invalid');

            return $result;
        } finally {
            // Only this request's temporary exchange files, never durable sources or other jobs.
            foreach (['.tmp', '.job', '.result'] as $suffix) {
                $file = $root.'/'.$id.$suffix;
                if (is_file($file) && ! is_link($file)) {
                    unlink($file);
                }
            }
        }
    }
}
