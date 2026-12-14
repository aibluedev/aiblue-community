<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\AnthropicMessages;
use App\Infrastructure\AI\GeminiContent;
use App\Infrastructure\AI\OpenAIResponses;
use App\Infrastructure\AI\ProviderRouter;
use App\Infrastructure\AI\XAIResponses;
use App\Platform\AI\EvaluationWindow;
use App\Platform\AI\ProviderCatalog;
use App\Platform\AI\ProviderFailure;
use App\Platform\AI\Reasoning;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/** Protocol fixtures are original synthetic data, never evidence of a live provider call. */
class ProviderProtocolsTest extends TestCase
{
    public function test_native_web_terminal_diagnostics_distinguish_unconfirmed_actions_and_never_promote_consulted_sources_to_citations(): void
    {
        foreach ([false, true] as $cited) {
            Http::swap(new Factory);
            $source = ['type' => 'url', 'url' => 'https://example.test/PRIVATE_QUERY_VALUE'];
            $searches = array_map(fn ($i) => ['id' => 'ws-'.$i, 'type' => 'web_search_call',
                'status' => $cited || $i < 3 ? 'completed' : 'in_progress',
                'action' => ['type' => 'search', 'query' => 'PRIVATE_QUERY_VALUE', 'sources' => [$source]]], range(1, $cited ? 4 : 3));
            $annotations = $cited ? [['type' => 'url_citation', 'url' => 'https://example.test/cited', 'title' => 'Verified synthetic source']] : [];
            $output = [...$searches, ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Synthetic answer', 'annotations' => $annotations]]]];
            Http::fake(['api.openai.com/*' => Http::response($this->stream([
                ['type' => 'response.created', 'response' => ['id' => 'synthetic-web']],
                ['type' => 'response.output_text.delta', 'delta' => 'Synthetic answer'],
                ['type' => 'response.completed', 'response' => ['id' => 'synthetic-web', 'output' => $output,
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120]]],
            ]), 200, ['Content-Type' => 'text/event-stream'])]);
            $events = [];
            (new OpenAIResponses)->execute('PRIVATE_KEY_VALUE', $this->request(['web_search' => true,
                ...($cited ? ['native_search_max_calls' => 6] : [])]), function ($type, $data) use (&$events) {
                    $events[] = [$type, $data];
                }, fn () => false);
            $diagnostic = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
            $this->assertSame($cited ? 6 : 2, $diagnostic['native_search']['call_limit']);
            $this->assertSame($cited ? 4 : 2, $diagnostic['native_search']['completed_items']);
            $this->assertSame($cited ? 0 : 1, $diagnostic['native_search']['unconfirmed_items']);
            $this->assertSame($cited ? 1 : 0, $diagnostic['native_search']['url_citations']);
            $this->assertSame($cited ? 4 : 3, $diagnostic['native_search']['consulted_sources']);
            $this->assertCount($cited ? 1 : 0, array_filter($events, fn ($e) => $e[0] === 'citation.added'));
            $this->assertStringNotContainsString('PRIVATE_', json_encode($diagnostic));
            $this->assertStringNotContainsString('https://', json_encode($diagnostic));
            $types = array_column($events, 0);
            $this->assertLessThan(array_search('provider.diagnostic', $types), array_search('provider.receipt', $types));
            Http::assertSent(fn ($r) => $r['max_tool_calls'] === ($cited ? 6 : 2)
                && in_array('web_search_call.action.sources', $r['include'], true) === $cited && $r['store'] === false);
            Http::assertSentCount(1);
        }
    }

    private function request(array $override = []): array
    {
        return ['model' => 'synthetic-model', 'instructions' => 'Original synthetic instructions', 'messages' => [['role' => 'user', 'content' => 'Test']], 'turns' => [], 'web_search' => false, 'allowed_tools' => [], 'output_limit' => 100, ...$override];
    }

    private function stream(array $frames): string
    {
        return implode('', array_map(fn ($e) => 'data: '.json_encode($e)."\n\n", $frames));
    }

    public function test_output_text_done_followed_by_read_failure_is_not_a_receipt_and_diagnostics_are_sanitized(): void
    {
        $frame = $this->stream([
            ['type' => 'response.created', 'response' => ['id' => 'synthetic-private-id']],
            ['type' => 'response.output_text.delta', 'delta' => 'Synthetic partial'],
            ['type' => 'response.output_text.done', 'text' => 'Synthetic partial'],
        ]);
        $reads = 0;
        $body = FnStream::decorate(Utils::streamFor(''), ['eof' => fn () => false, 'getMetadata' => fn ($key = null) => ['timed_out' => true, 'eof' => false, 'uri' => 'SECRET_URI'][$key] ?? null, 'read' => function ($length) use (&$reads, $frame) {
            if (++$reads > 1) {
                throw new \RuntimeException('SECRET transport details must never be logged');
            }

            return $frame;
        }]);
        Http::fake(['api.openai.com/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        try {
            (new OpenAIResponses)->execute('SECRET_KEY', $this->request(), function ($type, $data) use (&$events) {
                $events[] = [$type, $data];
            }, fn () => false);
            $this->fail('Read interruption must not be reported as completion');
        } catch (\RuntimeException $error) {
            $this->assertSame('provider_stream_read_timeout', $error->getMessage());
            $this->assertStringContainsString('SECRET', $error->getPrevious()->getMessage());
        }
        $this->assertNotContains('provider.receipt', array_column($events, 0));
        $this->assertSame('Synthetic partial', array_values(array_filter($events, fn ($e) => $e[0] === 'message.delta'))[0][1]['text']);
        $d = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
        $this->assertSame('response.output_text.done', $d['last_event']);
        $this->assertSame('stream_read', $d['phase']);
        $this->assertSame(200, $d['http_status']);
        $this->assertFalse($d['usage_receipt']);
        $this->assertTrue($d['stream_state']['timed_out']);
        $this->assertStringNotContainsString('SECRET', json_encode($d));
        $this->assertStringNotContainsString('synthetic-private-id', json_encode($d));
        Http::assertSentCount(1);
    }

    public function test_responses_terminal_usage_is_delivered_before_local_citation_failure(): void
    {
        foreach (['openai' => new OpenAIResponses, 'xai' => new XAIResponses] as $provider => $adapter) {
            Http::swap(new Factory);
            $frame = $this->stream([['type' => 'response.completed', 'response' => ['id' => 'synthetic-terminal', 'model' => 'synthetic-model', 'output' => [['type' => 'message', 'content' => [['annotations' => [['type' => 'url_citation', 'url' => 'https://example.test', 'title' => 'Synthetic']]]]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 8, 'output_tokens_details' => ['reasoning_tokens' => 3], 'total_tokens' => 18]]]]);
            Http::fake(['*' => Http::response($frame, 200, ['Content-Type' => 'text/event-stream'])]);
            $events = [];
            try {
                $adapter->execute('synthetic-key', $this->request(), function ($type, $data) use (&$events) {
                    $events[] = [$type, $data];
                    if ($type === 'citation.added') {
                        throw new \RuntimeException('Synthetic local persistence failure');
                    }
                }, fn () => false);
                $this->fail('Local failure expected');
            } catch (\RuntimeException $error) {
                $this->assertSame('Synthetic local persistence failure', $error->getMessage());
            }
            $types = array_column($events, 0);
            $this->assertLessThan(array_search('citation.added', $types), array_search('provider.receipt', $types));
            $receipt = $events[array_search('provider.receipt', $types)][1];
            $this->assertSame('Responses/v1', $receipt['protocol']);
            $this->assertSame(18, $receipt['usage']['total_tokens']);
            Http::assertSentCount(1);
        }
    }

    public function test_responses_transport_uses_gateway_deadline_without_changing_saved_output_limit(): void
    {
        $options = [];
        $complete = $this->stream([['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => function ($request, $o) use (&$options, $complete) {
            $options[] = $o;

            return Http::response($complete, 200, ['Content-Type' => 'text/event-stream']);
        }]);
        foreach ([180, 42] as $deadline) {
            $result = (new OpenAIResponses)->execute('synthetic', $this->request(['output_limit' => 10000, 'transport_timeout_seconds' => $deadline]), fn () => null, fn () => false);
            $this->assertSame('completed', $result['outcome']);
        }
        $this->assertSame(180, $options[0]['timeout']);
        $this->assertSame(60, $options[0]['read_timeout']);
        $this->assertSame(42, $options[1]['timeout']);
        $this->assertSame(42, $options[1]['read_timeout']);
        $window = EvaluationWindow::freeze('openai', 'gpt-6.1-sol');
        $result = (new OpenAIResponses)->execute('synthetic', $this->request([
            'model' => 'gpt-6.1-sol', 'output_limit' => 10000, 'execution_window' => $window,
        ]), fn () => null, fn () => false);
        $this->assertSame('completed', $result['outcome']);
        $this->assertSame(900, $options[2]['timeout']);
        $this->assertSame(60, $options[2]['read_timeout']);
        Http::assertSent(fn ($r) => $r['max_output_tokens'] === 10000);
        Http::assertSentCount(3);
    }

    public function test_isolated_grok_window_maps_total_and_read_deadlines_without_changing_low_or_visible_cap(): void
    {
        config(['ai.installation_id' => 'aiblue-core-evaluation-synthetic', 'ai.xai_evaluation_transport_seconds' => 900]);
        putenv('AIBLUE_ISOLATED_GROK_WINDOW=prepared-no-automatic-retry');
        try {
            $options = [];
            $complete = $this->stream([['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'model' => 'grok-4.7', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1, 'total_tokens' => 3, 'output_tokens_details' => ['reasoning_tokens' => 0]]]]]);
            Http::preventStrayRequests();
            Http::fake(['api.x.ai/*' => function ($request, $o) use (&$options, $complete) {
                $options[] = $o;

                return Http::response($complete, 200, ['Content-Type' => 'text/event-stream']);
            }]);
            $r = (new XAIResponses)->execute('synthetic', $this->request(['model' => 'grok-4.7', 'output_limit' => 2048, 'reasoning' => Reasoning::resolve('xai', 'grok-4.7', 'low'), 'execution_window' => EvaluationWindow::freeze('xai', 'grok-4.7'), 'transport_timeout_seconds' => 900]), fn () => null, fn () => false);
            $this->assertSame('completed', $r['outcome']);
            $this->assertSame(900, $options[0]['timeout']);
            $this->assertSame(900, $options[0]['read_timeout']);
            $this->assertSame(5, $options[0]['connect_timeout']);
            Http::assertSent(fn ($q) => $q['max_output_tokens'] === 2048 && $q['reasoning']['effort'] === 'low' && ! array_key_exists('execution_window', $q->data()));
            Http::assertSentCount(1);
        } finally {
            putenv('AIBLUE_ISOLATED_GROK_WINDOW');
        }
    }

    public function test_responses_interruption_retains_partial_delivery_and_emits_only_safe_technical_diagnostics(): void
    {
        $reads = 0;
        $text = str_repeat('Synthetic partial. ', 20);
        $frame = $this->stream([['type' => 'response.created', 'response' => ['id' => 'synthetic-private-id']], ['type' => 'response.output_text.delta', 'delta' => $text]]);
        $stream = FnStream::decorate(Utils::streamFor(''), ['eof' => fn () => false, 'read' => function ($length) use (&$reads, $frame) {
            if (++$reads > 1) {
                throw new \RuntimeException('sensitive fixture transport message');
            }

            return $frame;
        }]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        try {
            (new OpenAIResponses)->execute('synthetic-secret', $this->request(), function ($type, $data) use (&$events) {
                $events[] = [$type, $data];
            }, fn () => false);
            $this->fail('Expected interruption');
        } catch (\RuntimeException $error) {
            $this->assertSame('sensitive fixture transport message', $error->getMessage());
        }
        $diagnostic = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
        $this->assertSame('stream_read', $diagnostic['phase']);
        $this->assertSame(2, $diagnostic['frame_count']);
        $this->assertSame('response.output_text.delta', $diagnostic['last_event']);
        $this->assertSame(false, $diagnostic['usage_receipt']);
        $this->assertSame(strlen($frame), $diagnostic['stream_bytes']);
        $this->assertSame([$text], array_column(array_column(array_filter($events, fn ($e) => $e[0] === 'message.delta'), 1), 'text'));
        $safe = json_encode($diagnostic);
        foreach (['sensitive fixture', 'synthetic-secret', 'synthetic-private-id', $text] as $private) {
            $this->assertStringNotContainsString($private, $safe);
        }
        Http::assertSentCount(1);
    }

    public function test_responses_local_terminal_delivery_failure_is_distinguished_from_transport(): void
    {
        $frame = $this->stream([['type' => 'response.output_text.delta', 'delta' => 'Short buffered synthetic text'], ['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response($frame, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        try {
            (new OpenAIResponses)->execute('synthetic', $this->request(), function ($type, $data) use (&$events) {
                if ($type === 'message.delta') {
                    throw new \RuntimeException('private local database fixture');
                }
                $events[] = [$type, $data];
            }, fn () => false);
            $this->fail('Expected local delivery failure');
        } catch (\RuntimeException) {
            $diagnostic = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
            $this->assertSame('local_event_delivery', $diagnostic['failure_category']);
            $this->assertSame('completed', $diagnostic['terminal_status']);
            $this->assertTrue($diagnostic['usage_receipt']);
            $this->assertStringNotContainsString('private local database fixture', json_encode($diagnostic));
        }
        Http::assertSentCount(1);
    }

    public function test_xai_responses_stream_usage_citations_and_opaque_continuation_exclude_implicit_tools(): void
    {
        $native = [['type' => 'reasoning', 'encrypted_content' => 'synthetic-private-ciphertext'], ['type' => 'web_search_call', 'status' => 'completed'], ['type' => 'function_call', 'call_id' => 'fixture-call', 'name' => 'project_context', 'arguments' => '{}']];
        $sse = $this->stream([['type' => 'response.created', 'response' => ['id' => 'synthetic-xai-response']], ['type' => 'response.reasoning_summary_text.delta', 'delta' => 'private summary never emitted'], ['type' => 'response.output_text.delta', 'delta' => 'Synthetic protocol answer'], ['type' => 'response.output_text.annotation.added', 'annotation' => ['type' => 'url_citation', 'url' => 'https://example.test/source', 'title' => 'Fixture']], ['type' => 'response.completed', 'response' => ['id' => 'synthetic-xai-response', 'model' => 'grok-4.7', 'service_tier' => 'standard', 'output' => $native, 'usage' => ['input_tokens' => 10, 'output_tokens' => 8, 'total_tokens' => 18, 'output_tokens_details' => ['reasoning_tokens' => 3], 'server_side_tool_usage_details' => ['web_search_calls' => 1]]]]]);
        Http::preventStrayRequests();
        Http::fake(['api.x.ai/*' => Http::sequence()->push($sse, 200, ['Content-Type' => 'text/event-stream'])->push($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $request = $this->request(['provider' => 'xai', 'model' => 'grok-4.7', 'web_search' => true, 'allowed_tools' => ['project_context'], 'reasoning' => Reasoning::resolve('xai', 'grok-4.7', 'low')]);
        $events = [];
        $adapter = new XAIResponses;
        $r = $adapter->execute('synthetic-key', $request, function ($t, $d) use (&$events) {
            $events[] = [$t, $d];
        }, fn () => false);
        $this->assertSame('completed', $r['outcome']);
        $this->assertSame(18, $r['usage']['total_tokens']);
        $this->assertSame('grok-4.7', $r['usage']['_reported_model']);
        $this->assertSame('standard', $r['usage']['_service_tier']);
        $this->assertSame(1, $r['web_calls']);
        $this->assertStringNotContainsString('synthetic-private-ciphertext', json_encode($events));
        $this->assertStringNotContainsString('private summary', json_encode($events));
        $this->assertStringContainsString('synthetic-private-ciphertext', base64_decode($r['continuation']));
        $adapter->execute('synthetic-key', [...$request, 'turns' => [['provider' => 'xai', 'opaque' => $r['continuation'], 'results' => [['call_id' => 'fixture-call', 'output' => '{"name":"Fixture"}']]]]], fn () => null, fn () => false);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.x.ai/v1/responses' && $r['reasoning']['effort'] === 'low' && $r['input'][0]['role'] === 'system' && $r['store'] === false && ! str_contains(json_encode($r->data()), 'x_search') && ! str_contains(json_encode($r->data()), 'code_interpreter'));
        Http::assertSent(fn ($r) => ($r['input'][2]['encrypted_content'] ?? null) === 'synthetic-private-ciphertext' && ($r['input'][5]['type'] ?? null) === 'function_call_output');
        Http::assertSentCount(2);
    }

    public function test_grok_search_item_is_observed_before_an_interrupted_terminal_receipt(): void
    {
        $stream = $this->stream([
            ['type' => 'response.created', 'response' => ['id' => 'synthetic-search-response']],
            ['type' => 'response.output_item.added', 'item' => ['type' => 'web_search_call', 'status' => 'in_progress', 'action' => ['query' => 'private fixture search']]],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'web_search_call', 'status' => 'failed']],
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.x.ai/*' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
        $activity = [];
        $r = (new XAIResponses)->execute('synthetic', $this->request(['model' => 'grok-4.7', 'web_search' => true]), function ($type, $data) use (&$activity) {
            if ($type === 'tool.activity') {
                $activity[] = $data;
            }
        }, fn () => false);
        $this->assertSame([['tool' => 'web_search', 'status' => 'in_progress'], ['tool' => 'web_search', 'status' => 'failed']], $activity);
        $this->assertSame('uncertain', $r['outcome']);
        $this->assertArrayNotHasKey('usage', $r);
        Http::assertSent(fn ($request) => $request['tools'] === [['type' => 'web_search']] && $request['store'] === false);
        Http::assertSentCount(1);
    }

    public function test_xai_cancelled_and_interrupted_streams_keep_usage_uncertain_without_retry(): void
    {
        $partial = $this->stream([['type' => 'response.created', 'response' => ['id' => 'synthetic-uncertain']], ['type' => 'response.output_text.delta', 'delta' => 'Partial synthetic answer']]);
        Http::preventStrayRequests();
        $sent = 0;
        $stopAfterDispatch = false;
        Http::fake(['api.x.ai/*' => function () use ($partial, &$sent, &$stopAfterDispatch) {
            $stopAfterDispatch = ++$sent === 2;

            return Http::response($partial, 200, ['Content-Type' => 'text/event-stream']);
        }]);
        $adapter = new XAIResponses;
        $first = $adapter->execute('synthetic', $this->request(), fn () => null, fn () => false);
        $this->assertSame('uncertain', $first['outcome']);
        $this->assertArrayNotHasKey('usage', $first);
        $second = $adapter->execute('synthetic', $this->request(), fn () => null, function () use (&$stopAfterDispatch) {
            return $stopAfterDispatch;
        });
        $this->assertSame('uncertain', $second['outcome']);
        $this->assertSame('cancelled_usage_unknown', $second['code']);
        Http::assertSentCount(2);
    }

    public function test_reasoning_parameters_map_to_each_protocol_and_default_is_absent(): void
    {
        $complete = $this->stream([['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]]]]);
        $claude = $this->stream([['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
        $gemini = $this->stream([['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Synthetic']]]]], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::sequence()->push($complete, 200, ['Content-Type' => 'text/event-stream'])->push($complete, 200, ['Content-Type' => 'text/event-stream']), 'api.anthropic.com/*' => Http::response($claude, 200, ['Content-Type' => 'text/event-stream']), 'generativelanguage.googleapis.com/*' => Http::response($gemini, 200, ['Content-Type' => 'text/event-stream'])]);
        foreach ([[new OpenAIResponses, 'openai', 'gpt-6.1-sol', 'low'], [new AnthropicMessages, 'anthropic', 'claude-haiku-5-5', 'disabled_low'], [new GeminiContent, 'gemini', 'gemini-3.8-flash', 'low']] as [$adapter,$provider,$model,$selection]) {
            $result = $adapter->execute('synthetic', $this->request(['model' => $model, 'reasoning' => Reasoning::resolve($provider, $model, $selection)]), fn () => null, fn () => false);
            $this->assertSame(0, $result['web_calls']);
        }
        (new OpenAIResponses)->execute('synthetic', $this->request(['reasoning' => Reasoning::resolve('openai', 'gpt-6.1-sol')]), fn () => null, fn () => false);
        Http::assertSent(fn ($r) => ($r['reasoning']['effort'] ?? null) === 'low');
        Http::assertSent(fn ($r) => ($r['thinking']['type'] ?? null) === 'disabled' && ($r['output_config']['effort'] ?? null) === 'low');
        Http::assertSent(fn ($r) => ($r['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'low');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com') && ! array_key_exists('reasoning', $r->data()));
        Http::assertSentCount(4);
    }

    public function test_provider_error_categories_do_not_return_untrusted_error_bodies(): void
    {
        $sequence = Http::sequence();
        $cases = [[401, null, 'authentication'], [403, 'SERVICE_DISABLED', 'permission'], [429, null, 'quota'], [400, 'BILLING_DISABLED', 'billing'], [404, null, 'model_or_endpoint'], [400, null, 'parameters'], [503, null, 'upstream_unavailable']];
        foreach ($cases as [$http, $reason, $category]) {
            $sequence->push(['error' => ['message' => 'sensitive fixture must never escape', 'details' => [['reason' => $reason, 'metadata' => ['secret' => 'sensitive fixture']]]]], $http);
        }
        Http::fake(['diagnostic.test/*' => $sequence]);
        foreach ($cases as [$http, $reason, $category]) {
            $response = Http::get('https://diagnostic.test/error');
            $failure = ProviderFailure::fromResponse('gemini', $response)->result();
            $this->assertSame($category, $failure['diagnostic']['category']);
            $this->assertStringNotContainsString('sensitive fixture', json_encode($failure));
        }
    }

    #[RunInSeparateProcess]
    public function test_incremental_streams_for_all_reviewed_models_finish_after_the_historical_three_minute_deadline(): void
    {
        require __DIR__.'/../../Fixtures/provider-stream-clock.php';

        $claude = [
            ['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]],
            ...array_fill(0, 4, ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'part ']]),
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 4]],
            ['type' => 'message_stop'],
        ];
        $responses = [
            ['type' => 'response.created', 'response' => ['id' => 'synthetic']],
            ...array_fill(0, 4, ['type' => 'response.output_text.delta', 'delta' => 'part ']),
            ['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 4, 'output_tokens_details' => ['reasoning_tokens' => 0]]]],
        ];
        $gemini = [
            ['responseId' => 'synthetic'],
            ...array_fill(0, 4, ['candidates' => [['content' => ['parts' => [['text' => 'part ']]]]]]),
            ['candidates' => [['finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 4, 'totalTokenCount' => 6]],
        ];
        $models = [];
        foreach ([
            'anthropic' => [new AnthropicMessages, $claude, 'provider_stream_limit'],
            'openai' => [new OpenAIResponses, $responses, 'provider_stream_time_limit'],
            'xai' => [new XAIResponses, $responses, 'provider_stream_time_limit'],
            'gemini' => [new GeminiContent, $gemini, 'provider_stream_limit'],
        ] as $provider => [$adapter, $frames, $timeoutCode]) {
            foreach (array_keys(ProviderCatalog::reviewed($provider)) as $model) {
                $models[] = [$provider, $model, $adapter, $frames, $timeoutCode];
            }
        }
        $this->assertCount(22, $models);

        foreach ($models as [$provider, $model, $adapter, $frames, $timeoutCode]) {
            foreach ([false, true] as $extended) {
                $GLOBALS['aiblue_test_stream_clock'] = 0.0;
                $index = 0;
                $body = FnStream::decorate(Utils::streamFor(''), [
                    'eof' => function () use (&$index, $frames): bool {
                        return $index >= count($frames);
                    },
                    'read' => function ($length) use (&$index, $frames): string {
                        $GLOBALS['aiblue_test_stream_clock'] += 50.0;

                        return $this->stream([$frames[$index++]]);
                    },
                ]);
                Http::swap(new Factory);
                Http::preventStrayRequests();
                Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
                $text = '';
                $receipts = 0;
                $result = null;
                try {
                    $result = $adapter->execute('synthetic', $this->request([
                        'model' => $model,
                        'execution_window' => $extended ? EvaluationWindow::freeze($provider, $model) : null,
                    ]), function (string $type, array $data) use (&$text, &$receipts): void {
                        if ($type === 'message.delta') {
                            $text .= $data['text'];
                        }
                        if ($type === 'provider.receipt') {
                            $receipts++;
                        }
                    }, fn () => false);
                } catch (\RuntimeException $error) {
                    $this->assertFalse($extended);
                    $this->assertSame($timeoutCode, $error->getMessage());
                }

                $this->assertGreaterThan(180.0, $GLOBALS['aiblue_test_stream_clock']);
                $this->assertSame($extended ? 1 : 0, $receipts);
                $this->assertSame($extended ? 'completed' : null, $result['outcome'] ?? null);
                $this->assertSame(str_repeat('part ', $extended ? 4 : 3), $text);
                Http::assertSentCount(1);
                Http::assertSent(fn ($request) => $provider === 'gemini'
                    ? str_contains($request->url(), '/models/'.rawurlencode($model).':streamGenerateContent')
                    : $request['model'] === $model);
            }
        }
    }

    public function test_anthropic_transport_honors_gateway_deadline_and_keeps_requested_output(): void
    {
        $options = [];
        $sse = $this->stream([['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => function ($r, $o) use (&$options, $sse) {
            $options[] = $o;

            return Http::response($sse, 200, ['Content-Type' => 'text/event-stream']);
        }]);
        foreach ([180, 42] as $deadline) {
            $result = (new AnthropicMessages)->execute('synthetic-secret', $this->request(['output_limit' => 19988, 'transport_timeout_seconds' => $deadline]), fn () => null, fn () => false);
            $this->assertSame('completed', $result['outcome']);
        }
        $this->assertSame(180, $options[0]['timeout']);
        $this->assertSame(60, $options[0]['read_timeout']);
        $this->assertSame(42, $options[1]['timeout']);
        $this->assertSame(42, $options[1]['read_timeout']);
        $window = EvaluationWindow::freeze('anthropic', 'claude-opus-5-5');
        $result = (new AnthropicMessages)->execute('synthetic', $this->request([
            'model' => 'claude-opus-5-5', 'output_limit' => 19988, 'execution_window' => $window,
        ]), fn () => null, fn () => false);
        $this->assertSame('completed', $result['outcome']);
        $this->assertSame(900, $options[2]['timeout']);
        $this->assertSame(60, $options[2]['read_timeout']);
        Http::assertSent(fn ($r) => $r['max_tokens'] === 19988);
        Http::assertSentCount(3);
    }

    public function test_anthropic_accepted_read_interruption_preserves_small_partial_and_safe_diagnostics_without_retry(): void
    {
        $frame = $this->stream([['type' => 'message_start', 'message' => ['id' => 'private-message-id', 'usage' => ['input_tokens' => 45]]], ['type' => 'ping'], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Small partial.']]]);
        $reads = 0;
        $stream = FnStream::decorate(Utils::streamFor(''), ['eof' => fn () => false, 'read' => function ($length) use (&$reads, $frame) {
            if (++$reads === 1) {
                return $frame;
            }
            throw new \RuntimeException('private transport error with credential and prompt');
        }]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        try {
            (new AnthropicMessages)->execute('synthetic-secret', $this->request(), function ($t, $d) use (&$events) {
                $events[] = [$t, $d];
            }, fn () => false);
            $this->fail('Expected read interruption');
        } catch (\RuntimeException $error) {
            $this->assertSame('private transport error with credential and prompt', $error->getMessage());
        }
        $diagnostic = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
        $this->assertSame('stream_read_interrupted', $diagnostic['failure_category']);
        $this->assertSame(200, $diagnostic['http_status']);
        $this->assertSame('content_block_delta', $diagnostic['last_event']);
        $this->assertSame(4, $diagnostic['frame_count']);
        $this->assertFalse($diagnostic['usage_receipt']);
        $this->assertContains(['message.delta', ['text' => 'Small partial.']], $events);
        foreach (['private-message-id', 'credential', 'synthetic-secret', 'Small partial.'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($diagnostic));
        }
        Http::assertSentCount(1);
    }

    public function test_anthropic_terminal_local_write_failure_has_distinct_diagnostic_and_no_delivery_retry(): void
    {
        $sse = $this->stream([['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Small synthetic response.']], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        $writes = 0;
        try {
            (new AnthropicMessages)->execute('synthetic', $this->request(), function ($t, $d) use (&$events, &$writes) {
                if ($t === 'message.delta') {
                    $writes++;
                    throw new \RuntimeException('private local failure');
                }
                $events[] = [$t, $d];
            }, fn () => false);
            $this->fail('Expected local delivery failure');
        } catch (\RuntimeException) {
            $d = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
            $this->assertSame('local_event_delivery', $d['failure_category']);
            $this->assertTrue($d['usage_receipt']);
            $this->assertSame('end_turn', $d['terminal_status']);
            $this->assertSame(1, $writes);
        }
        Http::assertSentCount(1);
    }

    public function test_anthropic_stream_error_retains_partial_and_safe_upstream_error_type(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response($this->stream([['type' => 'message_start', 'message' => ['id' => 'synthetic']], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Partial']], ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'private provider message']]]), 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        $result = (new AnthropicMessages)->execute('synthetic', $this->request(), function ($t, $d) use (&$events) {
            $events[] = [$t, $d];
        }, fn () => false);
        $this->assertSame('uncertain', $result['outcome']);
        $this->assertSame('anthropic_stream_error', $result['code']);
        $this->assertContains(['message.delta', ['text' => 'Partial']], $events);
        $d = array_values(array_filter($events, fn ($e) => $e[0] === 'provider.diagnostic'))[0][1];
        $this->assertSame('overloaded_error', $d['upstream_error_type']);
        $this->assertStringNotContainsString('private provider message', json_encode($d));
        Http::assertSentCount(1);
    }

    public function test_anthropic_stream_search_usage_private_thinking_and_continuation(): void
    {
        $sse = $this->stream([
            ['type' => 'message_start', 'message' => ['id' => 'private-response-id', 'model' => 'synthetic-claude-exact', 'usage' => ['input_tokens' => 7, 'cache_read_input_tokens' => 3, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'private thinking']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'private signature']],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'server_tool_use', 'name' => 'web_search', 'id' => 'search-1', 'input' => (object) []]],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'search-1', 'content' => [['type' => 'web_search_result', 'url' => 'https://example.test/source', 'title' => 'Fixture source', 'encrypted_content' => 'private fixture']]]],
            ['type' => 'content_block_start', 'index' => 3, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'text_delta', 'text' => 'Olá, fixture.']],
            ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'citations_delta', 'citation' => ['url' => 'https://example.test/source', 'title' => 'Fixture source']]],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'pause_turn'], 'usage' => ['output_tokens' => 4, 'server_tool_use' => ['web_search_requests' => 1]]],
            ['type' => 'message_stop'],
        ]);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($sse, 200, ['Content-Type' => 'text/event-stream'])->push($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        $adapter = new AnthropicMessages;
        $result = $adapter->execute('test-only-secret', $this->request(['web_search' => true]), function ($t, $d) use (&$events) {
            if (! str_starts_with($t, 'provider.')) {
                $events[] = [$t, $d];
            }
        }, fn () => false);
        $this->assertContains(['tool.activity', ['tool' => 'web_search', 'status' => 'completed']], $events);
        $this->assertSame('completed', $result['outcome']);
        $this->assertTrue($result['continue']);
        $this->assertSame(14, $result['usage']['total_tokens']);
        $this->assertSame('synthetic-claude-exact', $result['usage']['_reported_model']);
        $this->assertSame(1, $result['web_calls']);
        $this->assertStringNotContainsString('private thinking', json_encode($events));
        $this->assertStringNotContainsString('private signature', json_encode($events));
        $this->assertStringContainsString('private signature', base64_decode($result['continuation']));
        $adapter->execute('test-only-secret', $this->request(['turns' => [['opaque' => $result['continuation'], 'results' => []]]]), fn () => null, fn () => false);
        Http::assertSent(fn ($r) => $r->hasHeader('anthropic-version', '2026-10-21') && (json_decode($r->body())->messages[1]->content[0]->signature ?? null) === 'private signature');
        Http::assertSent(fn ($r) => ($r['tools'][0]['type'] ?? null) === 'web_search_20250305' && ! str_contains(json_encode($r->data()), 'code_execution'));
    }

    public function test_anthropic_empty_argument_deltas_preserve_a_no_argument_tool_object(): void
    {
        $sse = $this->stream([
            ['type' => 'message_start', 'message' => ['id' => 'synthetic-tool', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'call-fixture', 'name' => 'project_context', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 5]],
            ['type' => 'message_stop'],
        ]);
        Http::fake(['api.anthropic.com/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $result = (new AnthropicMessages)->execute('synthetic-key', $this->request(['allowed_tools' => ['project_context']]), fn () => null, fn () => false);
        $this->assertSame('completed', $result['outcome']);
        $this->assertSame('{}', $result['calls'][0]['arguments']);
        $this->assertSame(15, $result['usage']['total_tokens']);
        Http::assertSentCount(1);
    }

    public function test_gemini_normalizes_grounding_and_keeps_signatures_private(): void
    {
        $sse = $this->stream([
            ['responseId' => 'private-gemini-id', 'modelVersion' => 'synthetic-gemini-exact', 'candidates' => [['content' => ['parts' => [['thought' => true, 'text' => 'hidden reasoning', 'thoughtSignature' => 'opaque-sig'], ['text' => 'A fixture answer.']]]]]],
            ['candidates' => [['finishReason' => 'STOP', 'groundingMetadata' => ['webSearchQueries' => ['synthetic query'], 'groundingChunks' => [['web' => ['uri' => 'https://example.test', 'title' => 'Test']]], 'searchEntryPoint' => ['renderedContent' => '<div>Google fixture suggestions</div>']]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 2, 'totalTokenCount' => 18]],
        ]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        $result = (new GeminiContent)->execute('test-only-key', $this->request(['web_search' => true]), function ($t, $d) use (&$events) {
            if (! str_starts_with($t, 'provider.')) {
                $events[] = [$t, $d];
            }
        }, fn () => false);
        $this->assertSame('synthetic-gemini-exact', $result['usage']['_reported_model']);
        $this->assertSame('completed', $result['outcome']);
        $this->assertSame(18, $result['usage']['total_tokens']);
        $this->assertNull($result['web_calls']);
        $this->assertTrue($result['search_usage']['performed']);
        $this->assertStringNotContainsString('hidden reasoning', json_encode($events));
        $this->assertStringNotContainsString('opaque-sig', json_encode($events));
        $this->assertStringContainsString('opaque-sig', base64_decode($result['continuation']));
        Http::assertSent(fn ($r) => $r->hasHeader('x-goog-api-key', 'test-only-key') && ! str_contains($r->url(), 'test-only-key') && isset($r['tools'][0]['google_search']));
    }

    public function test_higher_output_limits_map_to_each_actual_wire_parameter_without_default_replacement(): void
    {
        $open = $this->stream([['type' => 'response.completed', 'response' => ['id' => 'synthetic-open', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]]);
        $claude = $this->stream([['type' => 'message_start', 'message' => ['id' => 'synthetic-claude', 'usage' => ['input_tokens' => 2]]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
        $gemini = $this->stream([['responseId' => 'synthetic-gemini', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Synthetic']]]]], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]]);
        Http::fake(['api.openai.com/*' => Http::response($open, 200, ['Content-Type' => 'text/event-stream']), 'api.x.ai/*' => Http::response($open, 200, ['Content-Type' => 'text/event-stream']), 'api.anthropic.com/*' => Http::response($claude, 200, ['Content-Type' => 'text/event-stream']), 'generativelanguage.googleapis.com/*' => Http::response($gemini, 200, ['Content-Type' => 'text/event-stream'])]);
        foreach (['openai' => new OpenAIResponses, 'xai' => new XAIResponses, 'anthropic' => new AnthropicMessages, 'gemini' => new GeminiContent] as $provider => $adapter) {
            $adapter->execute('synthetic-key', $this->request(['provider' => $provider, 'output_limit' => 4096]), fn () => null, fn () => false);
        }
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com') && $r['max_output_tokens'] === 4096);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.x.ai') && $r['max_output_tokens'] === 4096);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.anthropic.com') && $r['max_tokens'] === 4096);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'generativelanguage.googleapis.com') && $r['generationConfig']['maxOutputTokens'] === 4096);
    }

    public function test_gemini_uses_bounded_grounding_timeouts_and_rejects_malformed_http_errors_without_uncertain_usage(): void
    {
        $options = [];
        Http::fake(['generativelanguage.googleapis.com/*' => function ($request, $o) use (&$options) {
            $options = $o;

            return Http::response(['error' => ['details' => 'malformed confidential body']], 400);
        }]);
        $r = (new GeminiContent)->execute('synthetic-key', $this->request(['web_search' => true]), fn () => null, fn () => false);
        $this->assertSame(60, $options['read_timeout']);
        $this->assertSame(180, $options['timeout']);
        $this->assertSame('rejected', $r['outcome']);
        $this->assertSame(400, $r['diagnostic']['http_status']);
        $this->assertStringNotContainsString('confidential', json_encode($r));
    }

    public function test_gemini_terminal_receipt_survives_late_transport_and_drains_trailing_grounding(): void
    {
        $frame = $this->stream([['responseId' => 'synthetic-receipt', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Synthetic completed answer.']]], 'groundingMetadata' => ['webSearchQueries' => ['synthetic'], 'groundingChunks' => [['web' => ['uri' => 'https://example.test', 'title' => 'Synthetic source']]], 'searchEntryPoint' => ['renderedContent' => '<div>Synthetic suggestions</div>']]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 4, 'totalTokenCount' => 14]]]);
        $reads = 0;
        $body = FnStream::decorate(Utils::streamFor(''), ['eof' => fn () => false, 'read' => function ($length) use (&$reads, $frame) {
            $reads++;
            if ($reads > 1) {
                throw new \RuntimeException('synthetic late read timeout');
            }

            return $frame;
        }]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
        $events = [];
        $r = (new GeminiContent)->execute('synthetic-key', $this->request(['web_search' => true]), function ($t, $d) use (&$events) {
            $events[] = [$t, $d];
        }, fn () => false);
        $this->assertSame('completed', $r['outcome']);
        $this->assertSame(2, $reads);
        $this->assertTrue($r['diagnostic']['late_transport_after_receipt']);
        $this->assertSame(14, $r['usage']['total_tokens']);
        $this->assertTrue($r['search_usage']['performed']);
        $types = array_column($events, 0);
        $this->assertLessThan(array_search('message.delta', $types), array_search('provider.receipt', $types));
        $this->assertTrue($r['diagnostic']['usage_receipt']);
        $this->assertSame('STOP', $r['diagnostic']['terminal_status']);
        $this->assertStringNotContainsString('synthetic-key', json_encode($r['diagnostic']));
        Http::swap(new Factory);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($frame.$this->stream([['candidates' => [['groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://example.test/late', 'title' => 'Late source']]], 'searchEntryPoint' => ['renderedContent' => '<div>Late suggestions</div>']]]]]]), 200, ['Content-Type' => 'text/event-stream'])]);
        $late = [];
        $r = (new GeminiContent)->execute('synthetic-key', $this->request(['web_search' => true]), function ($t, $d) use (&$late) {
            $late[] = [$t, $d];
        }, fn () => false);
        $this->assertSame('completed', $r['outcome']);
        $this->assertSame(2, $r['diagnostic']['frame_count']);
        $this->assertSame(1, count(array_filter($late, fn ($e) => $e[0] === 'provider.receipt')));
        $this->assertTrue((bool) array_filter($late, fn ($e) => $e[0] === 'citation.added' && $e[1]['url'] === 'https://example.test/late'));
    }

    public function test_gemini_explicit_rejection_and_missing_headers_have_different_sanitized_outcomes(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push(['error' => ['message' => 'SECRET BODY synthetic-key', 'status' => 'INVALID_ARGUMENT']], 400)]);
        $r = (new GeminiContent)->execute('synthetic-key', $this->request(), fn () => null, fn () => false);
        $this->assertSame('rejected', $r['outcome']);
        $this->assertSame(400, $r['diagnostic']['http_status']);
        $this->assertStringNotContainsString('SECRET', json_encode($r));
        Http::swap(new Factory);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::failedConnection('SECRET URL synthetic-key')]);
        $r = (new GeminiContent)->execute('synthetic-key', $this->request(), fn () => null, fn () => false);
        $this->assertSame('uncertain', $r['outcome']);
        $this->assertSame('awaiting_headers', $r['diagnostic']['phase']);
        $this->assertNull($r['diagnostic']['http_status']);
        $this->assertFalse($r['diagnostic']['usage_receipt']);
        $this->assertStringNotContainsString('SECRET', json_encode($r));
    }

    public function test_interrupted_stream_never_reports_success_or_retries(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->stream([['type' => 'message_start', 'message' => ['id' => 'accepted']]]), 200, ['Content-Type' => 'text/event-stream'])]);
        $r = (new AnthropicMessages)->execute('test-only-key', $this->request(), fn () => null, fn () => false);
        $this->assertSame('uncertain', $r['outcome']);
        Http::assertSentCount(1);
    }

    public function test_router_rejects_cross_provider_opaque_turn_before_http(): void
    {
        Http::preventStrayRequests();
        $this->expectExceptionMessage('cross_provider_continuation_denied');
        (new ProviderRouter)->execute('test-only', $this->request(['provider' => 'gemini', 'turns' => [['provider' => 'anthropic', 'opaque' => 'anything']]]), fn () => null, fn () => false);
    }

    public function test_paginated_discovery_intersects_generation_methods_and_uses_no_secret_in_url(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push(['models' => [['name' => 'models/gemini-3.8-flash', 'supportedGenerationMethods' => ['generateContent'], 'inputTokenLimit' => 1000000]], 'nextPageToken' => 'page2'])->push(['models' => [['name' => 'models/embedding-only', 'supportedGenerationMethods' => ['embedContent']]]])]);
        $d = ProviderCatalog::discover('gemini', 'test-secret');
        $this->assertSame(['gemini-3.8-flash'], $d['ids']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'pageToken=page2') && ! str_contains($r->url(), 'test-secret'));
    }

    public function test_gemini_function_turn_preserves_empty_objects_exact_signatures_and_optional_native_ids(): void
    {
        foreach (['private-call', null] as $nativeId) {
            $call = ['name' => 'project_context', 'args' => (object) []];
            if ($nativeId !== null) {
                $call['id'] = $nativeId;
            }
            $first = $this->stream([['candidates' => [['content' => ['parts' => [['functionCall' => $call, 'thoughtSignature' => 'private-function-signature']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 1, 'totalTokenCount' => 11]]]);
            $second = $this->stream([['candidates' => [['content' => ['parts' => [['text' => 'Fixture final.']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 2, 'totalTokenCount' => 22]]]);
            Http::swap(new Factory);
            Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push($first, 200, ['Content-Type' => 'text/event-stream'])->push($second, 200, ['Content-Type' => 'text/event-stream'])]);
            $a = new GeminiContent;
            $request = $this->request(['allowed_tools' => ['project_context']]);
            $r = $a->execute('test-only', $request, fn () => null, fn () => false);
            $this->assertSame('{}', $r['calls'][0]['arguments']);
            $a->execute('test-only', [...$request, 'turns' => [['opaque' => $r['continuation'], 'results' => [['call_id' => $nativeId ?? 'function-0', 'output' => '{"name":"Fixture","profile_version":1}']]]]], fn () => null, fn () => false);
            Http::assertSent(function ($r) use ($nativeId) {
                $body = json_decode($r->body());

                return isset($body->contents[1]->parts[0]->functionCall) && $body->contents[1]->parts[0]->functionCall->args instanceof \stdClass && $body->contents[1]->parts[0]->thoughtSignature === 'private-function-signature' && ($body->contents[2]->parts[0]->functionResponse->id ?? null) === $nativeId;
            });
            Http::assertSentCount(2);
        }
    }

    public function test_anthropic_function_turn_preserves_empty_input_objects(): void
    {
        $first = $this->stream([['type' => 'message_start', 'message' => ['id' => 'private-message', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'private-tool', 'name' => 'project_context', 'input' => (object) []]], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']], ['type' => 'content_block_stop', 'index' => 0], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 2]], ['type' => 'message_stop']]);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($first, 200, ['Content-Type' => 'text/event-stream'])->push($first, 200, ['Content-Type' => 'text/event-stream'])]);
        $a = new AnthropicMessages;
        $request = $this->request(['allowed_tools' => ['project_context']]);
        $r = $a->execute('test-only', $request, fn () => null, fn () => false);
        $this->assertSame('{}', $r['calls'][0]['arguments']);
        $a->execute('test-only', [...$request, 'turns' => [['opaque' => $r['continuation'], 'results' => [['call_id' => 'private-tool', 'output' => '{"name":"Fixture","profile_version":1}']]]]], fn () => null, fn () => false);
        Http::assertSent(function ($r) {
            $body = json_decode($r->body());

            return isset($body->messages[1]->content[0]->input) && $body->messages[1]->content[0]->input instanceof \stdClass && $body->messages[2]->content[0]->tool_use_id === 'private-tool';
        });
        Http::assertSentCount(2);
    }
}
