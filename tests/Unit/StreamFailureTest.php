<?php

namespace Tests\Unit;

use App\Infrastructure\AI\StreamFailure;
use App\Infrastructure\AI\StreamFrames;
use GuzzleHttp\Handler\ChunkedBodyStream;
use GuzzleHttp\Handler\DeclaredLengthStream;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Tests\TestCase;

/** Real HTTP framing decoders and synthetic bytes only; no HTTP transport or provider. */
class StreamFailureTest extends TestCase
{
    public function test_valid_chunked_body_finishes_without_a_spurious_eof_error(): void
    {
        $sse = "data: {\"synthetic\":true}\n\n";
        $wire = dechex(strlen($sse))."\r\n".$sse."\r\n0\r\n\r\n";
        $body = new ChunkedBodyStream(Utils::streamFor($wire));
        $events = iterator_to_array(StreamFrames::read(new Response(new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $body)), fn () => false));
        $this->assertSame([['synthetic' => true]], $events);
    }

    public function test_incomplete_content_length_is_distinct_from_a_read_timeout(): void
    {
        $sse = "data: {\"synthetic\":true}\n\n";
        $body = new DeclaredLengthStream(Utils::streamFor($sse), strlen($sse) + 50);
        $diagnostic = null;
        $seen = [];
        try {
            foreach (StreamFrames::read(new Response(new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $body)), fn () => false, 90, function ($phase, $data) use (&$diagnostic) {
                if ($phase === 'stream_fault') {
                    $diagnostic = $data;
                }
            }) as $frame) {
                $seen[] = $frame;
            }
            $this->fail('Incomplete HTTP framing must not be a completed SSE body');
        } catch (\RuntimeException $error) {
            $this->assertSame('provider_stream_connection_closed', $error->getMessage());
        }
        $this->assertSame([['synthetic' => true]], $seen);
        $this->assertSame('incomplete_declared_length', $diagnostic['http_framing_failure']);
        $this->assertSame('connection_closed', $diagnostic['read_failure']);
    }

    public function test_read_timeout_details_exclude_private_exception_and_uri(): void
    {
        $body = FnStream::decorate(Utils::streamFor(''), ['getMetadata' => fn ($key) => ['timed_out' => true, 'eof' => false, 'uri' => 'SECRET_URI'][$key] ?? null]);
        $detail = StreamFailure::describe(new \RuntimeException('SECRET_PRIVATE_BODY'), $body);
        $this->assertSame('provider_stream_read_timeout', StreamFailure::code($detail));
        $this->assertStringNotContainsString('SECRET', json_encode($detail));
        $this->assertArrayNotHasKey('uri', $detail['stream_state']);
    }

    public function test_a_resource_limit_is_not_misreported_as_connection_eof(): void
    {
        config(['ai.stream_limits.frame_bytes' => 256]);
        $body = Utils::streamFor('data: '.json_encode(['synthetic' => str_repeat('x', 500)])."\n\n");
        try {
            iterator_to_array(StreamFrames::read(new Response(new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $body)), fn () => false));
            $this->fail('A bounded frame must still be enforced');
        } catch (\RuntimeException $error) {
            $this->assertSame('provider_stream_frame_limit', $error->getMessage());
        }
    }
}
