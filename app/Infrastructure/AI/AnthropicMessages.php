<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\DispatchCancelled;
use App\Platform\AI\DispatchRefused;
use App\Platform\AI\EvaluationWindow;
use App\Platform\AI\Provider;
use App\Platform\AI\ProviderCatalog;
use Closure;
use RuntimeException;

final class AnthropicMessages implements Provider
{
    /** One serializer for counting and generation; native continuation state is preserved.
     * @param array<string,mixed> $request
     * @return array<string,mixed> */
    public function payload(array $request): array
    {
        $messages = $request['messages'];
        $tools = [];
        if ($request['web_search']) {
            $tools[] = ['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 2];
        }
        if (in_array('project_context', $request['allowed_tools'], true)) {
            $tools[] = ['name' => 'project_context', 'description' => 'Return the authorized project name and profile version. No external effects.', 'input_schema' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false]];
        }
        foreach ($request['turns'] as $turn) {
            $native = json_decode(base64_decode($turn['opaque'], true) ?: 'null', false, 64, JSON_THROW_ON_ERROR);
            if (! is_array($native)) {
                throw new RuntimeException('invalid_adapter_continuation');
            }
            $messages[] = ['role' => 'assistant', 'content' => $native];
            if ($turn['results']) {
                $messages[] = ['role' => 'user', 'content' => array_map(fn ($r) => ['type' => 'tool_result', 'tool_use_id' => $r['call_id'], 'content' => $r['output']], $turn['results'])];
            }
        }
        $body = ['model' => $request['model'], 'system' => $request['instructions'], 'messages' => $messages, 'max_tokens' => $request['output_limit'], 'stream' => true];
        $body = [...$body, ...($request['reasoning']['parameters'] ?? [])];
        if ($tools) {
            $body['tools'] = $tools;
        }

        return $body;
    }

    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        DispatchCancelled::check($cancelled);
        new StreamBudget;
        $started = microtime(true);
        $body = $this->payload($request);
        WireContext::attest('anthropic', $request, $body, $emit);
        $emit('provider.request.configured', ['provider' => 'anthropic', 'endpoint' => 'Messages/2026-10-21', 'model' => $request['model'], 'parameter' => 'max_tokens', 'value' => $body['max_tokens'], 'reasoning_included' => true]);
        DispatchCancelled::check($cancelled);
        // Long input/thinking/tool intervals are not a ten-second generation failure.
        // Remain bounded by the gateway/worker; never retry a possibly accepted request.
        $window = EvaluationWindow::restore($request['execution_window'] ?? null, 'anthropic', $request['model']);
        $timeout = min($window['provider_seconds'], max(1, (int) ($request['transport_timeout_seconds'] ?? $window['provider_seconds'])));
        $readTimeout = min($window['read_seconds'], $timeout);
        $diagnostic = ['provider' => 'anthropic', 'protocol' => 'Messages/2026-10-21', 'phase' => 'awaiting_headers', 'http_status' => null, 'frame_count' => 0, 'stream_bytes' => 0, 'last_event' => null, 'terminal_status' => null, 'usage_receipt' => false, 'idle_timeout_seconds' => $readTimeout, 'total_timeout_seconds' => $timeout];
        try {
            $response = app(GuardedRequest::class)->attach(ProviderCatalog::client('anthropic', $key), 'anthropic', $request, $body)->accept('text/event-stream')->connectTimeout(min(5, $timeout))->timeout($timeout)->withOptions(['stream' => true, 'read_timeout' => $readTimeout])->post('https://api.anthropic.com/v1/messages', $body);
        } catch (\Throwable $error) {
            if ($error instanceof DispatchRefused) {
                throw $error;
            }
            $diagnostic['failure_category'] = 'transport_before_headers';
            $emit('provider.diagnostic', $diagnostic);
            throw $error;
        }
        $diagnostic['http_status'] = $response->status();
        if (! $response->successful()) {
            return StreamFrames::failure($response, 'anthropic');
        }
        $blocks = [];
        $json = [];
        $usage = [];
        $streamOutput = null;
        $id = null;
        $reportedModel = null;
        $stop = null;
        $first = true;
        $webCalls = 0;
        $searchFailed = false;
        $deliver = $emit;
        $emit = function (string $type, array $data) use ($deliver, &$diagnostic): void {
            $previous = $diagnostic['phase'];
            $diagnostic['phase'] = 'local_event_delivery';
            $deliver($type, $data);
            $diagnostic['phase'] = $previous;
        };
        $buffer = new DeltaBuffer($emit);
        try {
            foreach (StreamFrames::read($response, $cancelled, max(0.001, $timeout - (microtime(true) - $started)), function (string $phase, array $data) use (&$diagnostic): void {
                if ($phase === 'stream_fault') {
                    $diagnostic = [...$diagnostic, ...$data];

                    return;
                }
                $diagnostic['phase'] = $phase;
                $diagnostic['stream_bytes'] = $data['stream_bytes'];
                if ($phase === 'event_processing') {
                    $diagnostic['frame_count']++;
                    $diagnostic['last_event'] = in_array($data['type'], ['message_start', 'content_block_start', 'content_block_delta', 'content_block_stop', 'message_delta', 'message_stop', 'ping', 'error'], true) ? $data['type'] : 'other';
                }
            }) as $e) {
                $type = $e['type'] ?? '';
                $i = $e['index'] ?? 0;
                if ($type === 'message_start') {
                    $id = $e['message']['id'] ?? null;
                    $reportedModel = $e['message']['model'] ?? null;
                    $usage = $e['message']['usage'] ?? [];
                    $emit('provider.accepted', ['response_id' => $id]);
                }
                if ($type === 'content_block_start') {
                    $blocks[$i] = $e['content_block'];
                    if (($blocks[$i]['type'] ?? '') === 'tool_use' && ($blocks[$i]['input'] ?? null) === []) {
                        $blocks[$i]['input'] = (object) [];
                    }
                    if (($blocks[$i]['type'] ?? '') === 'server_tool_use' && ($blocks[$i]['name'] ?? '') === 'web_search') {
                        $webCalls++;
                        $emit('tool.activity', ['tool' => 'web_search', 'status' => 'started']);
                    }
                    if (($blocks[$i]['type'] ?? '') === 'web_search_tool_result') {
                        $resultFailed = false;
                        foreach (isset($blocks[$i]['content']['type']) ? [$blocks[$i]['content']] : ($blocks[$i]['content'] ?? []) as $r) {
                            if (is_array($r) && ($r['type'] ?? '') === 'web_search_tool_result_error') {
                                $searchFailed = true;
                                $resultFailed = true;
                                $emit('tool.activity', ['tool' => 'web_search', 'status' => 'failed']);
                            }
                        }
                        if (! $resultFailed) {
                            $emit('tool.activity', ['tool' => 'web_search', 'status' => 'completed']);
                        }
                    }
                }
                if ($type === 'content_block_delta') {
                    $d = $e['delta'];
                    if (($d['type'] ?? '') === 'text_delta') {
                        if ($first) {
                            $emit('provider.timing', ['ttft_ms' => round((microtime(true) - $started) * 1000, 2)]);
                            $first = false;
                        }
                        $blocks[$i]['text'] = ($blocks[$i]['text'] ?? '').$d['text'];
                        $buffer->push($d['text']);
                    }
                    if (($d['type'] ?? '') === 'input_json_delta') {
                        $json[$i] = ($json[$i] ?? '').$d['partial_json'];
                    }
                    if (($d['type'] ?? '') === 'thinking_delta') {
                        $blocks[$i]['thinking'] = ($blocks[$i]['thinking'] ?? '').$d['thinking'];
                    }
                    if (($d['type'] ?? '') === 'signature_delta') {
                        $blocks[$i]['signature'] = ($blocks[$i]['signature'] ?? '').$d['signature'];
                    }
                    if (($d['type'] ?? '') === 'citations_delta') {
                        $this->citation($d['citation'], $emit);
                        $blocks[$i]['citations'][] = $d['citation'];
                    }
                }
                if ($type === 'content_block_stop' && isset($json[$i])) {
                    $blocks[$i]['input'] = trim($json[$i]) === '' ? ($blocks[$i]['input'] ?? (object) []) : json_decode($json[$i], false, 32, JSON_THROW_ON_ERROR);
                }
                if ($type === 'message_delta') {
                    $deltaUsage = $e['usage'] ?? [];
                    $usage = [...$usage, ...$deltaUsage];
                    if (array_key_exists('output_tokens', $deltaUsage)) {
                        $streamOutput = $deltaUsage['output_tokens'];
                    }
                    $stop = $e['delta']['stop_reason'] ?? $stop;
                }
                if ($type === 'error') {
                    $diagnostic['terminal_status'] = 'stream_error';
                    $diagnostic['upstream_error_type'] = in_array($e['error']['type'] ?? null, ['overloaded_error', 'api_error', 'rate_limit_error', 'invalid_request_error', 'authentication_error', 'permission_error', 'not_found_error', 'request_too_large'], true) ? $e['error']['type'] : 'other';
                    $buffer->flush();
                    $deliver('provider.diagnostic', $diagnostic);

                    return ['outcome' => 'uncertain', 'code' => 'anthropic_stream_error', 'response_id' => $id];
                }
                if ($type === 'message_stop') {
                    $diagnostic['terminal_status'] = in_array($stop, ['end_turn', 'tool_use', 'pause_turn', 'max_tokens', 'stop_sequence', 'refusal'], true) ? $stop : 'other';
                    // message_start may contain provisional output usage.
                    $diagnostic['usage_receipt'] = is_string($stop) && $stop !== ''
                        && is_int($usage['input_tokens'] ?? null) && $usage['input_tokens'] >= 0
                        && is_int($streamOutput) && $streamOutput >= 0;
                    $normalized = null;
                    if ($diagnostic['usage_receipt']) {
                        $input = $usage['input_tokens'] + ($usage['cache_read_input_tokens'] ?? 0) + ($usage['cache_creation_input_tokens'] ?? 0);
                        $normalized = ['_reported_model' => $reportedModel, 'input_tokens' => $input, 'output_tokens' => $usage['output_tokens'], 'total_tokens' => $input + $usage['output_tokens'], 'provider_usage' => $usage];
                        $emit('provider.receipt', ['protocol' => 'Messages/2026-10-21', 'response_id' => $id, 'usage' => $normalized]);
                    }
                    $buffer->flush();
                    $calls = [];
                    foreach ($blocks as $block) {
                        if (($block['type'] ?? '') === 'tool_use') {
                            $calls[] = ['id' => $block['id'], 'name' => $block['name'], 'arguments' => json_encode($block['input'] ?: (object) [], JSON_THROW_ON_ERROR)];
                        }
                        foreach ($block['citations'] ?? [] as $c) {
                            $this->citation($c, $emit);
                        }
                    }
                    if (! $diagnostic['usage_receipt']) {
                        $diagnostic['failure_category'] = 'anthropic_usage_unknown';
                        $deliver('provider.diagnostic', $diagnostic);

                        return ['outcome' => 'uncertain', 'code' => 'anthropic_usage_unknown', 'response_id' => $id];
                    }
                    $web = $request['web_search'] ? ($usage['server_tool_use']['web_search_requests'] ?? null) : 0;

                    return ['outcome' => in_array($stop, ['end_turn', 'tool_use', 'pause_turn'], true) ? 'completed' : 'failed', 'code' => $stop === 'max_tokens' ? 'provider_output_limit_reached' : 'anthropic_'.$stop, 'response_id' => $id, 'usage' => $normalized, 'calls' => $calls, 'continue' => $stop === 'pause_turn', 'continuation' => base64_encode(json_encode(array_values($blocks), JSON_THROW_ON_ERROR)), 'web_calls' => $web, 'search_usage' => ['unit' => 'web_search_requests', 'count' => $web, 'observed_invocations' => $webCalls, 'failure_observed' => $searchFailed]];
                }
            }
            $buffer->flush();

            $diagnostic['failure_category'] = 'provider_connection_closed_before_receipt';
            $diagnostic['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
            $deliver('provider.diagnostic', $diagnostic);

            return ['outcome' => 'uncertain', 'code' => 'provider_connection_closed_before_receipt', 'response_id' => $id];
        } catch (\Throwable $error) {
            $phase = $diagnostic['phase'];
            $diagnostic['failure_category'] = $phase === 'local_event_delivery' ? 'local_event_delivery' : ($error instanceof \JsonException ? 'invalid_stream_json' : ($phase === 'stream_read' ? 'stream_read_interrupted' : 'stream_processing_interrupted'));
            if ($phase === 'stream_read' && isset($diagnostic['read_failure']) && ($code = StreamFailure::code($diagnostic)) !== null) {
                $diagnostic['failure_category'] = $code;
            }
            if ($phase !== 'local_event_delivery' && in_array($error->getMessage(), ['provider_stream_limit', 'provider_stream_byte_limit', 'provider_stream_frame_limit', 'provider_stream_event_limit'], true)) {
                $diagnostic['failure_category'] = $error->getMessage();
            }
            $diagnostic['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
            // Preserve a small final text fragment on transport failure. Never repeat a failing local write.
            if ($phase !== 'local_event_delivery') {
                try {
                    $buffer->flush();
                } catch (\Throwable) { /* Preserve the original failure classification. */
                }
            }
            try {
                $deliver('provider.diagnostic', $diagnostic);
            } catch (\Throwable) { /* Do not bypass revoked authorization/persistence. */
            }
            throw $error;
        } finally { /* StreamFrames closes the transport, including cancellation and parse failures. */
        }
    }

    /** @param array<string, mixed> $c @param Closure(string, array<string, mixed>): void $emit */
    private function citation(array $c, Closure $emit): void
    {
        if (is_string($c['url'] ?? null) && preg_match('~\Ahttps?://[^\s]+\z~', $c['url'])) {
            $emit('citation.added', ['kind' => 'web', 'url' => substr($c['url'], 0, 2000), 'title' => mb_substr($c['title'] ?? $c['url'], 0, 200)]);
        }
    }
}
