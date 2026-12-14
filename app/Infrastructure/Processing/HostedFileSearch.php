<?php

namespace App\Infrastructure\Processing;

use Illuminate\Support\Facades\Http;

/** Optional explicit upload. One store per immutable source; callers recheck canonical ACLs on every search. */
final class HostedFileSearch
{
    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    public function execute(string $key, array $payload): array
    {
        $client = Http::withToken($key)->acceptJson()->timeout(60)->connectTimeout(10);
        $calls = 0;
        if ($payload['kind'] === 'hosted_index') {
            abort_if(strlen($payload['text']) > 4000000, 422, 'hosted_canonical_input_limit');
            $file = $client->attach('file', $payload['text'], 'authorized-source.txt')->post('https://api.openai.com/v1/files', ['purpose' => 'assistants']);
            $calls++;
            $file->throw();
            $fileId = $file->json('id');
            $store = $client->post('https://api.openai.com/v1/vector_stores', ['name' => 'aiBlue private source', 'expires_after' => ['anchor' => 'last_active_at', 'days' => 1]]);
            $calls++;
            $store->throw();
            $storeId = $store->json('id');
            abort_unless(is_string($fileId) && preg_match('/\Afile-[a-zA-Z0-9_-]+\z/', $fileId) && is_string($storeId) && preg_match('/\Avs_[a-zA-Z0-9_-]+\z/', $storeId), 502, 'hosted_ids_invalid');
            $attach = $client->post('https://api.openai.com/v1/vector_stores/'.$storeId.'/files', ['file_id' => $fileId, 'attributes' => $payload['attributes']]);
            $calls++;
            $attach->throw();
            for ($i = 0; $i < 12; $i++) {
                $state = $client->get('https://api.openai.com/v1/vector_stores/'.$storeId.'/files/'.$fileId);
                $calls++;
                $state->throw();
                if ($state->json('status') === 'completed') {
                    return ['state' => 'completed', 'units' => $calls, 'usage' => ['requests' => $calls, 'storage_bytes' => $state->json('usage_bytes'), 'expires_after_days' => 1], 'basis' => 'hosted_requests_storage_separate', 'result' => ['store_id' => $storeId, 'file_id' => $fileId]];
                }
                if (in_array($state->json('status'), ['failed', 'cancelled'], true)) {
                    return ['state' => 'failed', 'units' => $calls, 'usage' => ['requests' => $calls], 'basis' => 'hosted_requests_storage_separate', 'error' => 'hosted_index_failed', 'result' => ['store_id' => $storeId, 'file_id' => $fileId]];
                }
                sleep(2);
            }

            return ['state' => 'reconciling', 'error' => 'hosted_index_pending_no_retry', 'result' => ['store_id' => $storeId, 'file_id' => $fileId]];
        }
        $matches = [];
        foreach ($payload['stores'] as $store) {
            abort_unless(preg_match('/\Avs_[a-zA-Z0-9_-]+\z/', $store['store_id']) === 1, 422);
            $r = $client->post('https://api.openai.com/v1/vector_stores/'.$store['store_id'].'/search', ['query' => $payload['query'], 'max_num_results' => 16, 'filters' => ['type' => 'eq', 'key' => 'source_version', 'value' => $store['source_id']]]);
            $calls++;
            $r->throw();
            foreach ($r->json('data') ?? [] as $hit) {
                foreach ($hit['content'] ?? [] as $part) {
                    preg_match_all('/\[AIBLUE_CHUNK:([a-f0-9-]{36})\]/', $part['text'] ?? '', $ids);
                    foreach ($ids[1] as $id) {
                        $matches[] = ['source_id' => $store['source_id'], 'chunk_id' => $id, 'score' => $hit['score'] ?? 0];
                    }
                }
            }
        }

        return ['state' => 'completed', 'units' => $calls, 'usage' => ['requests' => $calls], 'basis' => 'hosted_requests_storage_separate', 'result' => ['matches' => $matches]];
    }
}
