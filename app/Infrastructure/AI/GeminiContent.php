<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\DispatchCancelled;
use App\Platform\AI\EvaluationWindow;
use App\Platform\AI\Provider;
use App\Platform\AI\ProviderCatalog;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** GenerateContent text protocol; native thought signatures stay inside opaque adapter turns. */
final class GeminiContent implements Provider
{
    /** One serializer for counting and generation; native continuation state is preserved.
     * @param array<string,mixed> $request
     * @return array<string,mixed> */
    public function payload(array $request): array
    {
        $contents = [];
        $tools = [];
        foreach ($request['messages'] as $m) {
            $contents[] = ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]];
        }
        foreach ($request['turns'] as $turn) {
            $native = json_decode(base64_decode($turn['opaque'], true) ?: 'null', false, 64, JSON_THROW_ON_ERROR);
            if (! is_array($native)) {
                throw new RuntimeException('invalid_adapter_continuation');
            }
            $contents[] = ['role' => 'model', 'parts' => $native];
            $results = [];
            $nativeCalls = array_values(array_filter($native, fn ($part) => isset($part->functionCall)));
            foreach ($turn['results'] as $index => $r) {
                $call = $nativeCalls[$index]->functionCall ?? null;
                if (! $call || ($call->id ?? 'function-'.$index) !== $r['call_id'] || $call->name !== 'project_context') {
                    throw new RuntimeException('invalid_adapter_tool_result');
                }
                $responsePart = ['name' => $call->name, 'response' => json_decode($r['output'], false, 16, JSON_THROW_ON_ERROR)];
                if (isset($call->id)) {
                    $responsePart['id'] = $call->id;
                }
                $results[] = ['functionResponse' => $responsePart];
            }
            if ($results) {
                $contents[] = ['role' => 'user', 'parts' => $results];
            }
        }
        if ($request['web_search']) {
            $tools[] = ['google_search' => (object) []];
        }
        if (in_array('project_context', $request['allowed_tools'], true)) {
            $tools[] = ['functionDeclarations' => [['name' => 'project_context', 'description' => 'Read the authorized project name and profile version. No external effects.', 'parameters' => ['type' => 'OBJECT', 'properties' => (object) []]]]];
        }
        $body = ['systemInstruction' => ['parts' => [['text' => $request['instructions']]]], 'contents' => $contents, 'generationConfig' => ['maxOutputTokens' => $request['output_limit'], 'candidateCount' => 1]];
        $body['generationConfig'] = [...$body['generationConfig'], ...($request['reasoning']['parameters'] ?? [])];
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
        if ($request['web_search'] && $request['allowed_tools']) {
            return ['outcome' => 'rejected', 'code' => 'gemini_search_and_functions_combination_unavailable'];
        }
        $body = $this->payload($request);
        WireContext::attest('gemini', $request, $body, $emit);
        $emit('provider.request.configured', ['provider' => 'gemini', 'endpoint' => 'GenerateContent/v1beta', 'model' => $request['model'], 'parameter' => 'generationConfig.maxOutputTokens', 'value' => $body['generationConfig']['maxOutputTokens'], 'reasoning_included' => true]);
        $window = EvaluationWindow::restore($request['execution_window'] ?? null, 'gemini', $request['model']);
        $timeout = min($window['provider_seconds'], max(1, (int) ($request['transport_timeout_seconds'] ?? $window['provider_seconds'])));
        $readTimeout = min($window['read_seconds'], $timeout);
        $diagnostic = ['provider' => 'gemini', 'protocol' => 'GenerateContent/v1beta', 'endpoint' => 'models.streamGenerateContent', 'phase' => 'awaiting_headers', 'http_status' => null, 'frame_count' => 0, 'last_event' => null, 'response_id' => null, 'interaction_id' => null, 'terminal_status' => null, 'usage_receipt' => false, 'idle_timeout_seconds' => $readTimeout, 'total_timeout_seconds' => $timeout];
        DispatchCancelled::check($cancelled);
        try {
            $response = app(GuardedRequest::class)->attach(ProviderCatalog::client('gemini', $key), 'gemini', $request, $body)->accept('text/event-stream')->timeout($timeout)->withOptions(['stream' => true, 'read_timeout' => $readTimeout, 'on_headers' => function (ResponseInterface $r) use (&$diagnostic) {
                $diagnostic['http_status'] = $r->getStatusCode();
                $diagnostic['phase'] = 'receiving_stream';
            }])->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($request['model']).':streamGenerateContent?alt=sse', $body);
        } catch (ConnectionException) {
            $diagnostic['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
            $diagnostic['failure_category'] = 'connection_or_header_timeout';

            return ['outcome' => 'uncertain', 'code' => 'gemini_transport_failed', 'diagnostic' => $diagnostic];
        }
        $diagnostic['http_status'] = $response->status();
        if (! $response->successful()) {
            $failure = StreamFrames::failure($response, 'gemini');

            return [...$failure, 'diagnostic' => [...$diagnostic, ...$failure['diagnostic'], 'phase' => 'http_response_error', 'elapsed_ms' => round((microtime(true) - $started) * 1000, 2)]];
        }
        $emit('provider.diagnostic', $diagnostic);
        $parts = [];
        $usage = null;
        $reportedModel = null;
        $id = null;
        $finish = null;
        $first = true;
        $queries = [];
        $grounded = false;
        $calls = [];
        $buffer = new DeltaBuffer($emit);
        $processingFrame = false;
        try {
            foreach (StreamFrames::read($response, $cancelled, max(1, $timeout - (microtime(true) - $started)), function (string $phase, array $data) use (&$diagnostic): void {
                if ($phase === 'stream_fault') {
                    $diagnostic = [...$diagnostic, ...$data];
                }
            }) as $e) {
                $processingFrame = true;
                $diagnostic['frame_count']++;
                $diagnostic['phase'] = 'receiving_stream';
                $diagnostic['last_event'] = isset($e['error']) ? 'provider_error' : (isset($e['usageMetadata']) ? 'usage_metadata' : 'candidate_frame');
                if (isset($e['error'])) {
                    $status = (int) ($e['error']['code'] ?? 0);
                    $diagnostic['upstream_error_code'] = $status;
                    $rejected = $id === null && $first && ! $grounded && in_array($status, [400, 401, 403, 404, 422, 429], true);

                    return ['outcome' => $rejected ? 'rejected' : 'uncertain', 'code' => 'gemini_stream_error', 'response_id' => $id, 'diagnostic' => $diagnostic];
                }
                if ($id === null && isset($e['responseId'])) {
                    $id = $e['responseId'];
                    $diagnostic['response_id'] = $id;
                    $emit('provider.accepted', ['response_id' => $id]);
                }
                $reportedModel = $e['modelVersion'] ?? $reportedModel;
                $usage = $e['usageMetadata'] ?? $usage;
                if (is_array($usage)) {
                    $usage['_reported_model'] = $reportedModel;
                }
                // Persist the terminal receipt before optional presentation delivery or buffered text.
                $terminal = $e['candidates'][0]['finishReason'] ?? $finish;
                if (! $diagnostic['usage_receipt'] && $terminal !== null && self::usage($usage) !== null) {
                    $finish = $terminal;
                    $diagnostic['usage_receipt'] = true;
                    $diagnostic['terminal_status'] = $finish;
                    $diagnostic['last_event'] = 'terminal_receipt';
                    $g = $e['candidates'][0]['groundingMetadata'] ?? [];
                    $receiptQueries = array_values(array_unique([...$queries, ...($g['webSearchQueries'] ?? [])]));
                    $receiptUsage = [...self::usage($usage), 'web_search_calls' => $request['web_search'] ? null : 0, 'search_usage' => ['unit' => 'reported_search_queries', 'count' => count($receiptQueries), 'performed' => $grounded || (bool) ($g['webSearchQueries'] ?? $g['groundingChunks'] ?? []), 'billable_calls' => null]];
                    $emit('provider.receipt', ['protocol' => 'GenerateContent/v1beta', 'response_id' => $id, 'usage' => $receiptUsage]);
                }
                foreach ($e['candidates'] ?? [] as $candidate) {
                    $finish = $candidate['finishReason'] ?? $finish;
                    foreach ($candidate['content']['parts'] ?? [] as $part) {
                        if (isset($part['functionCall']) && ($part['functionCall']['args'] ?? null) === []) {
                            $part['functionCall']['args'] = (object) [];
                        }
                        $parts[] = $part;
                        if (isset($part['text']) && ! ($part['thought'] ?? false)) {
                            if ($first) {
                                $emit('provider.timing', ['ttft_ms' => round((microtime(true) - $started) * 1000, 2)]);
                                $first = false;
                            }
                            $buffer->push($part['text']);
                        }
                        if (isset($part['functionCall'])) {
                            $c = $part['functionCall'];
                            $calls[] = ['id' => $c['id'] ?? 'function-'.count($calls), 'name' => $c['name'], 'arguments' => json_encode($c['args'] ?: (object) [], JSON_THROW_ON_ERROR)];
                        }
                    }
                    $g = $candidate['groundingMetadata'] ?? [];
                    if (($g['webSearchQueries'] ?? []) || ($g['groundingChunks'] ?? [])) {
                        if (! $grounded) {
                            $emit('tool.activity', ['tool' => 'web_search', 'status' => 'performed']);
                            $grounded = true;
                        }
                        $queries = array_values(array_unique([...$queries, ...($g['webSearchQueries'] ?? [])]));
                    }
                    foreach ($g['groundingChunks'] ?? [] as $chunk) {
                        $url = $chunk['web']['uri'] ?? null;
                        if (is_string($url) && preg_match('~\Ahttps?://[^\s]+\z~', $url)) {
                            $emit('citation.added', ['kind' => 'web', 'url' => substr($url, 0, 2000), 'title' => mb_substr($chunk['web']['title'] ?? $url, 0, 200)]);
                        }
                    }
                    $diagnostic['grounding_chunk_count'] = ($diagnostic['grounding_chunk_count'] ?? 0) + count($g['groundingChunks'] ?? []);
                    if (isset($g['searchEntryPoint']['renderedContent'])) {
                        $html = $g['searchEntryPoint']['renderedContent'];
                        if (! is_string($html) || strlen($html) > 64000) {
                            throw new RuntimeException('search_presentation_limit');
                        }
                        $diagnostic['presentation_received'] = true;
                        $diagnostic['presentation_bytes'] = strlen($html);
                        $emit('search.presentation', ['provider' => 'gemini', 'html' => $html]);
                    }
                }
                $processingFrame = false; // Drain trailing grounding metadata after the terminal receipt.
            }
        } catch (\Throwable $error) {
            $diagnostic['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
            $diagnostic['failure_category'] = $error instanceof \JsonException ? 'invalid_stream_json' : ($error instanceof ConnectionException ? 'stream_transport_interrupted' : 'stream_or_local_delivery_interrupted');
            if (! $processingFrame && isset($diagnostic['read_failure']) && ($code = StreamFailure::code($diagnostic)) !== null) {
                $diagnostic['failure_category'] = $code;
            }
            if (! $processingFrame && ! $diagnostic['usage_receipt']) {
                try {
                    $buffer->flush();
                    $diagnostic['partial_text_delivery'] = 'delivered';
                } catch (\Throwable) {
                    $diagnostic['partial_text_delivery'] = 'local_delivery_failed';
                }
            }
            $emit('provider.diagnostic', $diagnostic);
            if (! $diagnostic['usage_receipt'] || $processingFrame) {
                throw $error;
            }
            // A late EOF/transport failure cannot invalidate a terminal usage receipt.
            $diagnostic['late_transport_after_receipt'] = true;
        }
        $diagnostic['phase'] = 'stream_terminal';
        $diagnostic['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
        $emit('provider.diagnostic', $diagnostic);
        $buffer->flush();
        if ($finish === null || self::usage($usage) === null) {
            return ['outcome' => 'uncertain', 'code' => 'gemini_usage_or_completion_unknown', 'response_id' => $id, 'diagnostic' => $diagnostic];
        }

        return ['outcome' => $finish === 'STOP' ? 'completed' : 'failed', 'code' => 'gemini_'.strtolower($finish), 'response_id' => $id, 'usage' => self::usage($usage), 'diagnostic' => $diagnostic, 'calls' => $calls, 'continuation' => base64_encode(json_encode($parts, JSON_THROW_ON_ERROR)), 'web_calls' => $request['web_search'] ? null : 0, 'search_usage' => ['unit' => 'reported_search_queries', 'count' => count($queries), 'performed' => $grounded, 'billable_calls' => null]];
    }

    /**
     * @param  array<string,mixed>|null  $usage
     * @return array<string,mixed>|null
     */
    private static function usage(?array $usage): ?array
    {
        if (! is_array($usage) || ! isset($usage['promptTokenCount'],$usage['totalTokenCount'])) {
            return null;
        }
        foreach (['promptTokenCount', 'totalTokenCount', 'candidatesTokenCount', 'thoughtsTokenCount'] as $field) {
            if (isset($usage[$field]) && (! is_int($usage[$field]) || $usage[$field] < 0)) {
                return null;
            }
        }
        $output = ($usage['candidatesTokenCount'] ?? 0) + ($usage['thoughtsTokenCount'] ?? 0);
        if ($usage['totalTokenCount'] < $usage['promptTokenCount'] + $output) {
            return null;
        }

        return ['input_tokens' => $usage['promptTokenCount'], 'output_tokens' => $output, 'total_tokens' => $usage['totalTokenCount'], 'provider_usage' => $usage, '_reported_model' => $usage['_reported_model'] ?? null];
    }
}
