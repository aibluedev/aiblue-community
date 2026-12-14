<?php

namespace App\Infrastructure\Processing;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class Embeddings
{
    /** @param list<string> $texts
     * @return array<string,mixed> */
    public function execute(\stdClass $cfg, ?string $key, array $texts): array
    {
        foreach ($texts as $t) {
            if ($t === '' || strlen($t) > 8192) {
                throw new RuntimeException('embedding_input_limit');
            }
        }
        $url = $cfg->backend === 'openai' ? 'https://api.openai.com/v1/embeddings' : config('processing.local_embeddings_url');
        if (! is_string($url) || ! preg_match('~\Ahttps?://~', $url)) {
            throw new RuntimeException('embedding_endpoint_unavailable');
        }
        $client = Http::timeout(90)->connectTimeout(10)->acceptJson();
        if ($cfg->backend === 'openai') {
            $client = $client->withToken($key);
        }
        $r = $client->post($url, ['model' => $cfg->model, 'input' => $texts, 'dimensions' => $cfg->dimensions, 'encoding_format' => 'float']);
        if (! $r->successful()) {
            return ['state' => in_array($r->status(), [400, 401, 403, 404, 413, 422, 429], true) ? 'failed' : 'reconciling', 'error' => 'embedding_http_'.$r->status()];
        }
        $b = $r->json();
        $vectors = [];
        foreach ($b['data'] ?? [] as $item) {
            $v = $item['embedding'] ?? null;
            if (! is_array($v) || count($v) !== $cfg->dimensions || array_filter($v, fn ($n) => ! is_numeric($n) || ! is_finite((float) $n))) {
                throw new RuntimeException('embedding_dimensions_or_payload_invalid');
            }$vectors[$item['index']] = $v;
        }
        ksort($vectors);
        if (count($vectors) !== count($texts) || array_keys($vectors) !== range(0, count($texts) - 1) || ! is_int($b['usage']['total_tokens'] ?? null)) {
            throw new RuntimeException('embedding_usage_or_count_unknown');
        }

        return ['state' => 'completed', 'result' => ['vectors' => array_values($vectors), 'model' => $b['model'] ?? $cfg->model], 'units' => $b['usage']['total_tokens'], 'usage' => [...$b['usage'], '_reported_model' => $b['model'] ?? null], 'basis' => 'provider_reported_tokens'];
    }
}
