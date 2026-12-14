<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\DispatchCancelled;
use App\Platform\AI\DispatchRefused;
use App\Platform\AI\EvaluationWindow;
use App\Platform\AI\NativeSearchLimit;
use App\Platform\AI\ProviderFailure;
use Closure;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ResponsesProtocol
{
    /** @param array<string,mixed> $request
     * @param Closure(string,array<string,mixed>):void $emit
     * @param Closure():bool $cancelled
     * @return array<string,mixed> */
    public function execute(string $provider, string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        DispatchCancelled::check($cancelled);
        $resources = new StreamBudget;
        if (! in_array($provider, ['openai', 'xai'], true)) {
            throw new RuntimeException('provider_not_supported');
        }
        $callStart = microtime(true);
        $body = $this->payload($provider, $request);
        $nativeLimit = $body['max_tool_calls'] ?? null;
        WireContext::attest($provider, $request, $body, $emit);
        $emit('provider.request.configured', ['provider' => $provider, 'endpoint' => 'Responses/v1', 'model' => $body['model'], 'parameter' => 'max_output_tokens', 'value' => $body['max_output_tokens'], 'reasoning_included' => $provider !== 'xai']);
        DispatchCancelled::check($cancelled);
        // Stay inside the gateway/worker deadline. Output policy is independent of transport time.
        $window = EvaluationWindow::restore($request['execution_window'] ?? null, $provider, $request['model']);
        $timeout = min($window['provider_seconds'], max(1, (int) ($request['transport_timeout_seconds'] ?? $window['provider_seconds'])));
        $readTimeout = min($window['read_seconds'], $timeout);
        $diagnostic = ['provider' => $provider, 'protocol' => 'Responses/v1', 'phase' => 'awaiting_headers', 'http_status' => null, 'frame_count' => 0, 'stream_bytes' => 0, 'last_event' => null, 'terminal_status' => null, 'usage_receipt' => false, 'idle_timeout_seconds' => $readTimeout, 'total_timeout_seconds' => $timeout];
        try {
            $response = app(GuardedRequest::class)->attach(Http::withToken($key), $provider, $request, $body)->accept('text/event-stream')->connectTimeout(min(5, $timeout))->timeout($timeout)
                ->withOptions(['stream' => true, 'read_timeout' => $readTimeout])->post($provider === 'openai' ? 'https://api.openai.com/v1/responses' : 'https://api.x.ai/v1/responses', $body);
        } catch (\Throwable $error) {
            if ($error instanceof DispatchRefused) {
                throw $error;
            }
            $diagnostic['failure_category'] = 'transport_before_headers';
            $emit('provider.diagnostic', $diagnostic);
            throw $error;
        }
        $diagnostic['http_status'] = $response->status();
        $diagnostic['headers_ms'] = round((microtime(true) - $callStart) * 1000, 2);
        $requestId = $response->header('x-request-id');
        $diagnostic['provider_request_id'] = preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $requestId) === 1 ? $requestId : null;
        if (! $response->successful()) {
            return ProviderFailure::fromResponse($provider, $response)->result();
        }
        if (! str_contains($response->header('Content-Type'), 'text/event-stream')) {
            throw new RuntimeException('invalid_provider_stream');
        }
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $bytes = 0;
        $frames = 0;
        $responseId = null;
        $pendingText = '';
        $delivery = $provider === 'openai' ? new ResponsesTextDelivery((bool) ($request['web_search'] ?? false)) : null;
        $lastFlush = microtime(true);
        $firstDelta = true;
        $deliver = $emit;
        $emit = function (string $type, array $data) use ($deliver, &$diagnostic): void {
            $previous = $diagnostic['phase'];
            $diagnostic['phase'] = 'local_event_delivery';
            $deliver($type, $data);
            $diagnostic['phase'] = $previous;
        };
        try {
            $diagnostic['phase'] = 'stream_read';
            while (! $body->eof()) {
                if ($cancelled()) {
                    return ['outcome' => 'uncertain', 'code' => 'cancelled_usage_unknown', 'response_id' => $responseId];
                }
                if (microtime(true) - $callStart > $timeout) {
                    throw new RuntimeException('provider_stream_time_limit');
                }
                $diagnostic['phase'] = 'stream_read';
                $part = $body->read(4096);
                $bytes += strlen($part);
                $resources->check($bytes, 0, $frames);
                $diagnostic['stream_bytes'] = $bytes;
                $buffer .= $part;
                $buffer = str_replace("\r\n", "\n", $buffer);
                while (($end = strpos($buffer, "\n\n")) !== false) {
                    $resources->check($bytes, $end, ++$frames);
                    $frame = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 2);
                    $data = [];
                    foreach (explode("\n", $frame) as $line) {
                        if (str_starts_with($line, 'data:')) {
                            $data[] = ltrim(substr($line, 5));
                        }
                    }
                    if (! $data || implode('', $data) === '[DONE]') {
                        continue;
                    }
                    $diagnostic['phase'] = 'event_decode';
                    $event = json_decode(implode("\n", $data), true, 64, JSON_THROW_ON_ERROR);
                    $type = $event['type'] ?? '';
                    $diagnostic['frame_count']++;
                    $diagnostic['first_event_ms'] ??= round((microtime(true) - $callStart) * 1000, 2);
                    $diagnostic['last_event'] = in_array($type, ['response.created', 'response.in_progress', 'response.output_item.added', 'response.web_search_call.in_progress', 'response.web_search_call.searching', 'response.web_search_call.completed', 'response.web_search_call.failed', 'response.output_text.delta', 'response.output_text.done', 'response.output_item.done', 'response.content_part.done', 'response.completed', 'response.incomplete', 'response.failed', 'error'], true) ? $type : 'other';
                    $diagnostic['phase'] = 'event_processing';
                    if (is_string($type)) {
                        $delivery?->observe($type, $event);
                    }
                    if ($type === 'response.created') {
                        $responseId = $event['response']['id'];
                        $emit('provider.accepted', ['response_id' => $responseId]);
                    }
                    if ($type === 'response.output_text.delta' && is_string($event['delta'] ?? null)) {
                        if ($firstDelta) {
                            $diagnostic['first_text_ms'] = round((microtime(true) - $callStart) * 1000, 2);
                            $emit('provider.timing', ['ttft_ms' => $diagnostic['first_text_ms']]);
                            $firstDelta = false;
                        }
                        $pendingText .= $event['delta'];
                        if (strlen($pendingText) >= 256 || microtime(true) - $lastFlush >= 0.1) {
                            $this->flush($pendingText, $lastFlush, $emit);
                        }
                    }
                    if (in_array($type, ['response.web_search_call.in_progress', 'response.web_search_call.searching', 'response.web_search_call.completed', 'response.web_search_call.failed'], true)) {
                        $emit('tool.activity', ['tool' => 'web_search', 'status' => substr($type, strrpos($type, '.') + 1)]);
                    }
                    if ($provider === 'xai' && in_array($type, ['response.output_item.added', 'response.output_item.done'], true) && ($event['item']['type'] ?? null) === 'web_search_call') {
                        $status = $event['item']['status'] ?? null;
                        $emit('tool.activity', ['tool' => 'web_search', 'status' => in_array($status, ['in_progress', 'completed', 'failed'], true) ? $status : 'observed']);
                    }
                    if ($type === 'response.output_text.annotation.added') {
                        $this->citation($event['annotation'] ?? [], $emit);
                    }
                    if (in_array($type, ['response.completed', 'response.incomplete', 'response.failed'])) {
                        $diagnostic['terminal_status'] = substr($type, strlen('response.'));
                        $diagnostic['usage_receipt'] = isset($event['response']['usage']);
                        $r = $event['response'];
                        $output = $r['output'] ?? [];
                        $calls = [];
                        $webCalls = count(array_filter($output, fn ($item) => ($item['type'] ?? '') === 'web_search_call'));
                        // An absent xAI native-search counter is unknown, never a fabricated zero.
                        $searchUsage = null;
                        if ($provider === 'xai' && ($request['web_search'] ?? false)) {
                            $reported = $r['usage']['server_side_tool_usage_details']['web_search_calls'] ?? null;
                            $searchUsage = ['unit' => 'provider_reported_web_search_calls', 'count' => is_int($reported) ? $reported : null, 'billable_calls' => null];
                        }
                        $usage = isset($r['usage']) ? [...$r['usage'], '_reported_model' => $r['model'] ?? null, '_service_tier' => $r['service_tier'] ?? null, 'web_search_calls' => $searchUsage !== null ? $searchUsage['count'] : $webCalls] : null;
                        if ($usage !== null && $searchUsage !== null) {
                            $usage['search_usage'] = $searchUsage;
                        }
                        // Persist the real terminal receipt before local text/citation delivery can fail.
                        // output_text.done alone is not a terminal response or a usage receipt.
                        if ($usage !== null) {
                            $emit('provider.receipt', ['protocol' => 'Responses/v1', 'response_id' => $r['id'] ?? $responseId, 'usage' => $usage]);
                        }
                        $this->flush($pendingText, $lastFlush, $emit);
                        foreach ($output as $item) {
                            if (($item['type'] ?? '') === 'function_call') {
                                $calls[] = ['id' => $item['call_id'], 'name' => $item['name'], 'arguments' => $item['arguments']];
                            }
                            if (($item['type'] ?? '') === 'web_search_call') {
                                $emit('tool.activity', ['tool' => 'web_search', 'status' => in_array($item['status'] ?? null, ['completed', 'failed', 'in_progress'], true) ? $item['status'] : 'observed']);
                            }
                            foreach ($item['content'] ?? [] as $content) {
                                foreach ($content['annotations'] ?? [] as $citation) {
                                    $this->citation($citation, $emit);
                                }
                            }
                        }
                        if ($provider === 'openai' && ($request['web_search'] ?? false)) {
                            $native = array_values(array_filter($output, fn ($item) => ($item['type'] ?? '') === 'web_search_call'));
                            $completed = count(array_filter($native, fn ($item) => ($item['status'] ?? null) === 'completed'));
                            $annotations = 0;
                            $sources = 0;
                            foreach ($output as $item) {
                                $sources += is_array($item['action']['sources'] ?? null) ? count($item['action']['sources']) : 0;
                                foreach ($item['content'] ?? [] as $content) {
                                    $annotations += count(array_filter($content['annotations'] ?? [], fn ($a) => ($a['type'] ?? null) === 'url_citation'));
                                }
                            }
                            // Counts only: never log search queries, raw results, source URLs or instructions.
                            $emit('provider.diagnostic', [...$diagnostic, 'phase' => 'terminal_received',
                                'elapsed_ms' => round((microtime(true) - $callStart) * 1000, 2),
                                'native_search' => ['call_limit' => $nativeLimit, 'output_items' => count($native),
                                    'completed_items' => $completed, 'unconfirmed_items' => count($native) - $completed,
                                    'url_citations' => $annotations, 'consulted_sources' => $sources]]);
                        }
                        if (($searchUsage['count'] ?? 0) > 0) {
                            $emit('tool.activity', ['tool' => 'web_search', 'status' => 'performed']);
                        }

                        if ($type === 'response.completed' && $usage === null && $calls === []
                            && $responseId !== null && ($r['id'] ?? null) === $responseId && ($digest = $delivery?->digest()) !== null) {
                            return ['outcome' => 'uncertain', 'response_id' => $responseId,
                                'code' => 'usage_unknown', 'delivered_text_sha256' => $digest];
                        }

                        return ['search_usage' => $searchUsage, 'outcome' => $type === 'response.completed' ? 'completed' : 'failed', 'response_id' => $r['id'] ?? $responseId, 'usage' => $usage, 'calls' => $calls, 'continuation' => base64_encode(json_encode($output, JSON_THROW_ON_ERROR)), 'web_calls' => $provider === 'xai' && ($request['web_search'] ?? false) ? ($searchUsage['count'] ?? null) : $webCalls, 'code' => $type === 'response.incomplete' ? 'provider_output_incomplete' : 'provider_failed'];
                    }
                    if ($type === 'error') {
                        return ['outcome' => 'uncertain', 'response_id' => $responseId, 'code' => 'provider_stream_error'];
                    }
                }
                $resources->check($bytes, strlen($buffer), $frames);
            }

            $this->flush($pendingText, $lastFlush, $emit);

            $result = ['outcome' => 'uncertain', 'response_id' => $responseId, 'code' => 'provider_stream_interrupted'];
            if ($responseId !== null && $buffer === '' && ($digest = $delivery?->digest()) !== null) {
                $result['delivered_text_sha256'] = $digest;
                $result['diagnostic'] = [...$diagnostic, 'failure_category' => 'stream_eof_before_receipt', 'elapsed_ms' => round((microtime(true) - $callStart) * 1000, 2)];
            }

            return $result;
        } catch (\Throwable $error) {
            // Never capture error messages, raw events, headers, IDs or private request content.
            $diagnostic['failure_category'] = $this->failureCategory($error, $diagnostic);
            $readFailure = $diagnostic['phase'] === 'stream_read' && $diagnostic['failure_category'] === 'stream_processing_interrupted' ? StreamFailure::describe($error, $body) : [];
            $diagnostic = [...$diagnostic, ...$readFailure];
            if (($code = $readFailure ? StreamFailure::code($readFailure) : null) !== null) {
                $diagnostic['failure_category'] = $code;
            }
            if ($pendingText !== '' && ($diagnostic['phase'] === 'stream_read' || $diagnostic['failure_category'] === 'stream_time_limit')) {
                try {
                    $this->flush($pendingText, $lastFlush, $emit);
                    $diagnostic['partial_text_delivery'] = 'delivered';
                } catch (\Throwable) {
                    $diagnostic['partial_text_delivery'] = 'local_delivery_failed';
                }
            }
            $diagnostic['elapsed_ms'] = round((microtime(true) - $callStart) * 1000, 2);
            try {
                $deliver('provider.diagnostic', $diagnostic);
            } catch (\Throwable) {
                // A revoked scope or failing persistence must not be bypassed for diagnostics.
            }
            if ($code === 'provider_stream_connection_closed' && $responseId !== null && $buffer === '' && $pendingText === '' && ($digest = $delivery?->digest()) !== null) {
                return ['outcome' => 'uncertain', 'response_id' => $responseId, 'code' => 'provider_connection_closed_before_receipt', 'delivered_text_sha256' => $digest];
            }
            throw $code !== null ? new RuntimeException($code, 0, $error) : $error;
        } finally {
            $body->close();
        }
    }

    /** @param array<string, mixed> $diagnostic */
    private function failureCategory(\Throwable $error, array $diagnostic): string
    {
        if ($diagnostic['phase'] === 'local_event_delivery') {
            return 'local_event_delivery';
        }
        if ($error instanceof \JsonException) {
            return 'invalid_stream_json';
        }

        return match ($error->getMessage()) {
            'provider_stream_time_limit' => 'stream_time_limit',
            'provider_stream_byte_limit' => 'stream_byte_limit',
            'provider_stream_frame_limit' => 'stream_frame_limit',
            'provider_stream_event_limit' => 'stream_event_limit',
            default => 'stream_processing_interrupted',
        };
    }

    /** @param Closure(string, array<string, mixed>): void $emit */
    private function flush(string &$text, float &$lastFlush, Closure $emit): void
    {
        if ($text !== '') {
            $emit('message.delta', ['text' => $text]);
            $text = '';
            $lastFlush = microtime(true);
        }
    }

    /** @param array<string, mixed> $citation @param Closure(string, array<string, mixed>): void $emit */
    private function citation(array $citation, Closure $emit): void
    {
        $url = $citation['url'] ?? '';
        if (($citation['type'] ?? '') === 'url_citation' && is_string($url) && preg_match('~\Ahttps?://[^\s]+\z~', $url)) {
            $emit('citation.added', ['kind' => 'web', 'url' => substr($url, 0, 2000), 'title' => mb_substr($citation['title'] ?? $url, 0, 200)]);
        }
    }

    /** Canonical wire payload shared by execution and admission counting.
     * @param array<string,mixed> $request
     * @return array<string,mixed> */
    public function payload(string $provider, array $request): array
    {
        $tools = [];
        if ($request['web_search'] ?? false) {
            $tools[] = $provider === 'openai' ? ['type' => 'web_search', 'search_context_size' => 'low'] : ['type' => 'web_search'];
        }
        if (in_array('project_context', $request['allowed_tools'] ?? [], true)) {
            $tools[] = ['type' => 'function', 'name' => 'project_context', 'description' => 'Return the currently authorized project name and profile version. No external effects.', 'strict' => true, 'parameters' => ['type' => 'object', 'properties' => (object) [], 'required' => [], 'additionalProperties' => false]];
        }
        $input = $request['messages'] ?? [];
        foreach ($request['turns'] ?? [] as $turn) {
            // Opaque adapter continuation: provider-specific objects never reach domain decisions.
            $decoded = base64_decode($turn['opaque'], true);
            if ($decoded === false) {
                throw new RuntimeException('invalid_adapter_continuation');
            }
            $native = json_decode($decoded, true, 64, JSON_THROW_ON_ERROR);
            $input = [...$input, ...$native];
            foreach ($turn['results'] as $result) {
                $input[] = ['type' => 'function_call_output', 'call_id' => $result['call_id'], 'output' => $result['output']];
            }
        }
        $body = ['model' => $request['model'], 'instructions' => $request['instructions'] ?? '', 'input' => $input, 'max_output_tokens' => $request['output_limit'] ?? 128, 'tools' => $tools, 'parallel_tool_calls' => false, 'max_tool_calls' => $provider === 'openai' ? NativeSearchLimit::read($request['native_search_max_calls'] ?? null) : 2, 'include' => ['reasoning.encrypted_content'], 'stream' => true, 'store' => false];
        // Older frozen requests must retain their exact original wire payload.
        if ($provider === 'openai' && ($request['web_search'] ?? false) && isset($request['native_search_max_calls'])) {
            $body['include'][] = 'web_search_call.action.sources';
        }
        if ($provider === 'xai') {
            // Responses compatibility, documented system-role input and no server response retention.
            unset($body['instructions'], $body['max_tool_calls']);
            $body['max_turns'] = 2;
            $body['truncation'] = 'disabled';
            array_unshift($body['input'], ['role' => 'system', 'content' => $request['instructions'] ?? '']);
        }
        $body = [...$body, ...($request['reasoning']['parameters'] ?? [])];

        return $body;
    }
}
