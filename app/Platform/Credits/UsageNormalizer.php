<?php

namespace App\Platform\Credits;

/** Metadata only. Subsets are reported separately, never added twice to priced totals. */
final class UsageNormalizer
{
    public const APIS = ['openai' => ['responses/v1', 'audio-transcriptions/v1', 'embeddings/v1'], 'anthropic' => ['messages/v1'], 'gemini' => ['generate-content/v1beta'], 'xai' => ['responses/v1']];

    public static function api(string $provider): string
    {
        return self::APIS[$provider][0];
    }

    private function count(mixed $n): ?int
    {
        return is_int($n) && $n >= 0 && $n <= 1000000000 ? $n : null;
    }

    /**
     * @param array<string,mixed> $usage
     * @param array<string,mixed> $context
     * @return array<string,mixed> */
    public function normalize(string $provider, string $api, string $model, array $usage, array $context = []): array
    {
        $input = $output = $total = $cached = $reasoning = null;
        $parts = [];
        $issues = [];
        $modalities = [];
        $raw = is_array($usage['provider_usage'] ?? null) ? $usage['provider_usage'] : $usage;
        $web = (bool) ($context['web_search'] ?? false);
        $tools = ['web_search_call' => $web ? null : 0, 'x_posts_fetched' => 0, 'x_users_fetched' => 0];
        if (($context['basis'] ?? '') === 'provider_rejected') {
            return ['schema_version' => 1, 'provider' => $provider, 'api' => $api, 'model' => $model, 'reported_model' => null, 'service_tier' => null, 'input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0, 'reasoning_tokens' => null, 'cached_tokens' => null, 'components' => ['input' => 0, 'output' => 0], 'modalities' => [], 'tools' => [], 'issues' => [], 'basis' => 'explicit_rejection_before_generation'];
        }
        if ($api === 'audio-transcriptions/v1') {
            $seconds = $raw['seconds'] ?? null;
            $seconds = is_int($seconds) || is_float($seconds) ? json_encode($seconds, JSON_THROW_ON_ERROR) : $seconds;
            $parts['audio_second'] = is_string($seconds) && preg_match('/\A\d{1,4}(?:\.\d{1,9})?\z/', $seconds) ? $seconds : null;
            if ($parts['audio_second'] === null) {
                $issues[] = 'audio_usage_unknown';
            }
            $modalities = ['audio_seconds' => $parts['audio_second'], 'duration_basis' => 'provider_receipt_not_local_duration'];
        } elseif ($api === 'embeddings/v1') {
            $input = $this->count($raw['prompt_tokens'] ?? null);
            $total = $this->count($raw['total_tokens'] ?? null);
            $parts = ['input' => $input, 'output' => 0];
            $output = 0;
            if ($input === null || $total === null || $total !== $input) {
                $issues[] = 'embedding_usage_unknown';
            }
        } elseif ($provider === 'anthropic') {
            $new = $this->count($raw['input_tokens'] ?? null);
            $cached = $this->count($raw['cache_read_input_tokens'] ?? null);
            $write = $this->count($raw['cache_creation_input_tokens'] ?? null);
            $five = $this->count($raw['cache_creation']['ephemeral_5m_input_tokens'] ?? null);
            $hour = $this->count($raw['cache_creation']['ephemeral_1h_input_tokens'] ?? null);
            $output = $this->count($raw['output_tokens'] ?? null);
            // A reported aggregate write count with no TTL is not silently priced as a 5-minute write.
            if ($five !== null && $hour !== null && $write !== null && $five + $hour !== $write) {
                $issues[] = 'cache_creation_breakdown_mismatch';
            }
            $unknownWrite = $write === 0 ? 0 : ($write !== null && $five !== null && $hour !== null ? 0 : $write);
            $parts = ['input' => $new, 'cached_input' => $cached, 'cache_write_5m' => $five !== null && $hour !== null ? $five : ($write !== null ? 0 : null), 'cache_write_1h' => $five !== null && $hour !== null ? $hour : ($write !== null ? 0 : null), 'cache_write_unknown' => $unknownWrite, 'output' => $output];
            $input = $new !== null && $cached !== null && $write !== null ? $new + $cached + $write : null;
            $total = $input !== null && $output !== null ? $input + $output : null;
            $reasoning = $this->count($raw['output_tokens_details']['reasoning_tokens'] ?? null);
            $tools['web_search_call'] = $this->count($raw['server_tool_use']['web_search_requests'] ?? ($web ? ($usage['web_search_calls'] ?? null) : 0));
        } elseif ($provider === 'gemini') {
            $prompt = $this->count($raw['promptTokenCount'] ?? null);
            $toolPrompt = $this->count($raw['toolUsePromptTokenCount'] ?? null);
            $visible = $this->count($raw['candidatesTokenCount'] ?? null);
            $reasoning = $this->count($raw['thoughtsTokenCount'] ?? null);
            $total = $this->count($raw['totalTokenCount'] ?? null);
            // Protobuf zero omission is only resolved from an exact terminal total, not guessed.
            $known = ($prompt ?? 0) + ($toolPrompt ?? 0) + ($visible ?? 0) + ($reasoning ?? 0);
            if ($total !== null && $prompt !== null && $known === $total) {
                $toolPrompt ??= 0;
                $visible ??= 0;
                $reasoning ??= 0;
            }
            $input = $prompt !== null && $toolPrompt !== null ? $prompt + $toolPrompt : null;
            $output = $visible !== null && $reasoning !== null ? $visible + $reasoning : null;
            $cached = $this->count($raw['cachedContentTokenCount'] ?? null);
            $parts = ['input' => $input !== null && $cached !== null && $cached <= $prompt ? $input - $cached : null, 'cached_input' => $cached, 'output' => $output];
            // Reported query strings are evidence of activity, not proof of billable invocations.
            $tools['web_search_call'] = $web ? $this->count($usage['search_usage']['billable_calls'] ?? null) : 0;
            $modalities = $this->modalities($raw, ['promptTokensDetails', 'cacheTokensDetails', 'candidatesTokensDetails', 'toolUsePromptTokensDetails']);
        } else {
            $input = $this->count($raw['input_tokens'] ?? null);
            $output = $this->count($raw['output_tokens'] ?? null);
            $total = $this->count($raw['total_tokens'] ?? null);
            $cached = $this->count($raw['input_tokens_details']['cached_tokens'] ?? null);
            $reasoning = $this->count($raw['output_tokens_details']['reasoning_tokens'] ?? null);
            $parts = ['input' => $input !== null && $cached !== null && $cached <= $input ? $input - $cached : null, 'cached_input' => $cached, 'output' => $output];
            $tools['web_search_call'] = $provider === 'xai' ? $this->count($raw['server_side_tool_usage_details']['web_search_calls'] ?? ($web ? null : 0)) : $this->count($usage['web_search_calls'] ?? ($web ? null : 0));
            if ($provider === 'xai') {
                foreach (['x_posts_fetched', 'x_users_fetched'] as $key) {
                    $tools[$key] = $this->count($raw['server_side_tool_usage_details'][$key] ?? 0);
                }
                foreach (['x_search_calls', 'code_interpreter_calls', 'file_search_calls', 'mcp_calls', 'document_search_calls', 'image_generation_calls'] as $key) {
                    if (($this->count($raw['server_side_tool_usage_details'][$key] ?? null) ?? 0) > 0) {
                        $issues[] = 'unexpected_native_tool_usage';
                    }
                }
            }
            foreach (['input_tokens_details', 'output_tokens_details'] as $key) {
                foreach (['audio_tokens', 'image_tokens', 'text_tokens'] as $field) {
                    $modalities[$key][$field] = $this->count($raw[$key][$field] ?? null);
                }
            }
        }
        if (! in_array($api, ['audio-transcriptions/v1', 'embeddings/v1'], true)) {
            if ($input === null || $output === null || $total === null) {
                $issues[] = 'token_usage_incomplete';
            }
            if ($total !== null && $input !== null && $output !== null && $total !== $input + $output) {
                $issues[] = 'total_usage_mismatch';
            }
            if ($cached !== null && $input !== null && $cached > $input) {
                $issues[] = 'cached_input_exceeds_input';
            }
            if ($reasoning !== null && $output !== null && $reasoning > $output) {
                $issues[] = 'reasoning_exceeds_output';
            }
        }

        return ['schema_version' => 1, 'provider' => $provider, 'api' => $api, 'model' => $model, 'reported_model' => is_string($usage['_reported_model'] ?? null) ? mb_substr($usage['_reported_model'], 0, 160) : null, 'service_tier' => is_string($usage['_service_tier'] ?? $raw['service_tier'] ?? null) ? mb_substr($usage['_service_tier'] ?? $raw['service_tier'], 0, 80) : null, 'input_tokens' => $input, 'output_tokens' => $output, 'total_tokens' => $total, 'reasoning_tokens' => $reasoning, 'cached_tokens' => $cached, 'components' => $parts, 'modalities' => $modalities, 'tools' => $tools, 'issues' => array_values(array_unique($issues)), 'basis' => 'provider_usage_metadata'];
    }

    /**
     * @param array<string,mixed> $raw
     * @param list<string> $keys
     * @return array<string,mixed> */
    private function modalities(array $raw, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = null;
            if (is_array($raw[$key] ?? null) && count($raw[$key]) <= 8) {
                $out[$key] = array_map(fn ($d) => ['modality' => in_array($d['modality'] ?? null, ['TEXT', 'IMAGE', 'AUDIO', 'VIDEO'], true) ? $d['modality'] : 'UNKNOWN', 'tokenCount' => $this->count($d['tokenCount'] ?? null)], $raw[$key]);
            }
        }

        return $out;
    }
}
