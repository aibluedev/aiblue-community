<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\AnthropicMessages;
use App\Infrastructure\AI\ResponsesProtocol;
use App\Infrastructure\AI\StreamFrames;
use App\Platform\AI\Scope;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StreamingResourceTest extends TestCase
{
    private function stream(bool $terminal = true): string
    {
        $frame = 'data: '.Scope::json(['type' => 'response.output_text.delta', 'delta' => 'text ', 'overhead' => str_repeat('x', 300)])."\n\n";
        $sse = str_repeat($frame, 7000);
        $this->assertGreaterThan(2000000, strlen($sse), 'Reproduces the previously enforced raw SSE ceiling');
        if ($terminal) {
            $sse .= 'data: '.Scope::json(['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 3]]])."\n\n";
        }

        return $sse;
    }

    private function execute(string $sse, \Closure $emit, ?\Closure $stop = null): array
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

        try {
            return (new ResponsesProtocol)->execute('openai', 'synthetic-no-credential', ['model' => 'synthetic', 'instructions' => 'synthetic', 'messages' => [['role' => 'user', 'content' => 'synthetic']], 'turns' => [], 'allowed_tools' => [], 'web_search' => false, 'output_limit' => 100], $emit, $stop ?? fn () => false);
        } catch (\Throwable $error) {
            return ['outcome' => 'uncertain', 'adapter_threw' => get_class($error)];
        }
    }

    public function test_multi_megabyte_overhead_completes_and_preserves_terminal_receipt(): void
    {
        $text = '';
        $receipts = 0;
        $r = $this->execute($this->stream(), function ($type, $data) use (&$text, &$receipts) {
            if ($type === 'message.delta') {
                $text .= $data['text'];
            }
            if ($type === 'provider.receipt') {
                $receipts++;
            }
        });
        $this->assertSame('completed', $r['outcome']);
        $this->assertSame(str_repeat('text ', 7000), $text);
        $this->assertSame(1, $receipts);
        $this->assertSame(3, $r['usage']['output_tokens']);
    }

    public function test_shared_anthropic_gemini_decoder_accepts_bounded_stream_over_old_ceiling(): void
    {
        $response = Http::response($this->stream(), 200, ['Content-Type' => 'text/event-stream'])->wait();
        $response = new Response($response);
        $n = 0;
        foreach (StreamFrames::read($response, fn () => false) as $frame) {
            $n++;
        }
        $this->assertSame(7001, $n);
    }

    public function test_excessive_raw_bytes_and_unterminated_frame_still_fail_boundedly(): void
    {
        foreach ([['raw_bytes' => 4096], ['frame_bytes' => 256], ['frames' => 2]] as $limits) {
            config(['ai.stream_limits' => $limits]);
            $diag = null;
            $r = $this->execute($this->stream(), function ($type, $data) use (&$diag) {
                if ($type === 'provider.diagnostic') {
                    $diag = $data;
                }
            });
            $this->assertSame('uncertain', $r['outcome']);
            $this->assertNull($r['usage'] ?? null);
            $this->assertNotNull($diag);
        }
        config(['ai.stream_limits' => ['frame_bytes' => 256]]);
        $r = $this->execute('data: '.str_repeat('x', 1024), fn () => null);
        $this->assertSame('uncertain', $r['outcome']);
    }

    public function test_interrupted_and_stopped_stream_preserve_partial_text_without_inventing_usage(): void
    {
        foreach ([false, true] as $stop) {
            config(['ai.stream_limits' => []]);
            $text = '';
            $r = $this->execute($this->stream(false), function ($type, $data) use (&$text) {
                if ($type === 'message.delta') {
                    $text .= $data['text'];
                }
            }, function () use ($stop, &$text) {
                return $stop && strlen($text) > 500;
            });
            $this->assertSame('uncertain', $r['outcome']);
            $this->assertNotEmpty($text);
            $this->assertArrayNotHasKey('usage', $r);
        }
    }

    public function test_terminal_receipt_precedes_a_local_delivery_failure(): void
    {
        $receipt = false;
        $sse = 'data: '.Scope::json(['type' => 'response.output_text.delta', 'delta' => 'short'])."\n\n";
        $sse .= 'data: '.Scope::json(['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]])."\n\n";
        $r = $this->execute($sse, function ($type) use (&$receipt) {
            if ($type === 'provider.receipt') {
                $receipt = true;
            }
            if ($type === 'message.delta') {
                throw new \RuntimeException('synthetic storage failure');
            }
        });
        $this->assertTrue($receipt);
        $this->assertSame('uncertain', $r['outcome']); // Runtime settles the previously recorded receipt separately.
    }

    public function test_claude_terminal_receipt_survives_local_buffer_delivery_failure(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $events = [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2, 'cache_read_input_tokens' => 3]]], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'short']], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']];
        Http::fake(['*' => Http::response(implode('', array_map(fn ($e) => 'data: '.Scope::json($e)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream'])]);
        $receipt = null;
        try {
            (new AnthropicMessages)->execute('synthetic', ['instructions' => 'synthetic', 'model' => 'synthetic', 'messages' => [['role' => 'user', 'content' => 'synthetic']], 'turns' => [], 'web_search' => false, 'allowed_tools' => [], 'output_limit' => 100], function ($type, $data) use (&$receipt) {
                if ($type === 'provider.receipt') {
                    $receipt = $data;
                } if ($type === 'message.delta') {
                    throw new \RuntimeException('synthetic sink failure');
                }
            }, fn () => false);
            $this->fail('Expected local delivery failure');
        } catch (\RuntimeException) {
            $this->assertNotNull($receipt);
            $this->assertSame(5, $receipt['usage']['input_tokens']);
            $this->assertSame(1, $receipt['usage']['output_tokens']);
        }
    }

    public function test_claude_distinguishes_output_cap_from_missing_final_receipt(): void
    {
        $start = [
            'type' => 'message_start',
            'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]],
        ];
        $text = ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Partial answer.']];
        $capped = [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'max_tokens'],
            'usage' => ['output_tokens' => 100],
        ];
        $completed = [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'end_turn'],
            'usage' => ['output_tokens' => 2],
        ];
        $stop = ['type' => 'message_stop'];

        foreach ([
            [[$capped, $stop, $stop], 'failed', 'provider_output_limit_reached', 100],
            [[$completed, $stop], 'completed', 'anthropic_end_turn', 2],
            [[['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']], $stop], 'uncertain', 'anthropic_usage_unknown', null],
            [[$capped], 'uncertain', 'provider_connection_closed_before_receipt', null],
        ] as [$tail, $state, $code, $output]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $sse = implode('', array_map(fn ($event) => 'data: '.Scope::json($event)."\n\n", [$start, $text, ...$tail]));
            Http::fake(['*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
            $events = [];
            $result = (new AnthropicMessages)->execute('synthetic', [
                'instructions' => '',
                'model' => 'synthetic',
                'messages' => [['role' => 'user', 'content' => 'synthetic']],
                'turns' => [],
                'web_search' => false,
                'allowed_tools' => [],
                'output_limit' => 100,
            ], function (string $type, array $data) use (&$events): void {
                $events[$type][] = $data;
            }, fn () => false);

            $this->assertSame($state, $result['outcome']);
            $this->assertSame($code, $result['code']);
            $this->assertSame([['text' => 'Partial answer.']], $events['message.delta']);
            $this->assertSame($output, $result['usage']['output_tokens'] ?? null);
            $this->assertCount($output === null ? 0 : 1, $events['provider.receipt'] ?? []);
            Http::assertSentCount(1);
        }
    }

    public function test_invalid_resource_policy_is_rejected_before_any_http(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake();
        config(['ai.stream_limits' => ['raw_bytes' => 0]]);
        foreach (['openai', 'xai'] as $provider) {
            try {
                (new ResponsesProtocol)->execute($provider, 'synthetic', ['model' => 'synthetic'], fn () => null, fn () => false);
                $this->fail();
            } catch (\RuntimeException $e) {
                $this->assertSame('invalid_stream_resource_policy', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }
}
