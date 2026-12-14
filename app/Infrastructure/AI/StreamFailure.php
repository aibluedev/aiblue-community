<?php

namespace App\Infrastructure\AI;

use GuzzleHttp\Psr7\Exception\TimeoutException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/** Closed allowlist only. Never serialize exception messages, traces, URIs or response bytes. */
final class StreamFailure
{
    /** @return array<string,mixed> */
    public static function describe(Throwable $error, StreamInterface $body): array
    {
        $state = [];
        foreach (['timed_out', 'eof', 'blocked', 'unread_bytes'] as $key) {
            try {
                $v = $body->getMetadata($key);
                if (is_bool($v) || ($key === 'unread_bytes' && is_int($v) && $v >= 0)) {
                    $state[$key] = $v;
                }
            } catch (Throwable) { /* A closed resource may have no metadata. */
            }
        }
        // These two literals originate in the locked Guzzle HTTP framing decoders.
        $framing = match ($error->getMessage()) {
            'Response body ended before the chunked body was complete' => 'incomplete_chunked_body',
            'Response body ended before the declared Content-Length was reached' => 'incomplete_declared_length',
            default => null,
        };
        $kind = $error instanceof TimeoutException ? 'read_timeout' : ($error instanceof \JsonException ? 'json_decode' : ($error instanceof \RuntimeException ? 'runtime_exception' : 'other'));
        $eof = $framing !== null || (($state['eof'] ?? false) && ! ($state['timed_out'] ?? false));

        return ['exception_kind' => $kind, 'stream_state' => $state, 'http_framing_failure' => $framing, 'read_failure' => $kind === 'read_timeout' || ($state['timed_out'] ?? false) ? 'read_timeout' : ($eof ? 'connection_closed' : 'unclassified_read_failure')];
    }

    /** @param array<string,mixed> $detail */
    public static function code(array $detail): ?string
    {
        return match ($detail['read_failure']) {
            'connection_closed' => 'provider_stream_connection_closed',
            'read_timeout' => 'provider_stream_read_timeout',
            default => null,
        };
    }
}
