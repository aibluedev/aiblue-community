<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\ProviderFailure;
use Closure;
use Illuminate\Http\Client\Response;
use RuntimeException;

/** Bounded SSE decoding shared by adapters. It never retries or logs provider content. */
final class StreamFrames
{
    /** @param Closure(): bool $cancelled @return \Generator<int, array<string, mixed>> */
    public static function read(Response $response, Closure $cancelled, float $seconds = 90, ?Closure $observe = null): \Generator
    {
        if (! str_contains($response->header('Content-Type'), 'text/event-stream')) {
            throw new RuntimeException('invalid_provider_stream');
        }
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $bytes = 0;
        $frames = 0;
        $resources = new StreamBudget;
        $started = microtime(true);
        $phase = 'policy';
        try {
            while (! $body->eof()) {
                $phase = 'policy';
                if ($cancelled()) {
                    throw new RuntimeException('cancelled_usage_unknown');
                }
                if (microtime(true) - $started > $seconds) {
                    throw new RuntimeException('provider_stream_limit');
                }
                $observe?->__invoke('stream_read', ['stream_bytes' => $bytes]);
                $phase = 'stream_read';
                $part = $body->read(4096);
                $phase = 'resource_check';
                $bytes += strlen($part);
                $resources->check($bytes, 0, $frames);
                $buffer = str_replace("\r\n", "\n", $buffer.$part);
                while (($end = strpos($buffer, "\n\n")) !== false) {
                    $resources->check($bytes, $end, ++$frames);
                    $frame = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 2);
                    $lines = [];
                    foreach (explode("\n", $frame) as $line) {
                        if (str_starts_with($line, 'data:')) {
                            $lines[] = ltrim(substr($line, 5));
                        }
                    }
                    $data = implode("\n", $lines);
                    if ($data === '' || $data === '[DONE]') {
                        continue;
                    }
                    $observe?->__invoke('event_decode', ['stream_bytes' => $bytes]);
                    $phase = 'event_decode';
                    $value = json_decode($data, true, 64, JSON_THROW_ON_ERROR);
                    if (! is_array($value)) {
                        throw new RuntimeException('invalid_provider_event');
                    }
                    $observe?->__invoke('event_processing', ['stream_bytes' => $bytes, 'type' => $value['type'] ?? null]);
                    yield $value;
                }
                $resources->check($bytes, strlen($buffer), $frames);
            }
        } catch (\Throwable $error) {
            $code = null;
            if ($phase === 'stream_read') {
                $detail = StreamFailure::describe($error, $body);
                $observe?->__invoke('stream_fault', ['stream_bytes' => $bytes, ...$detail]);
                $code = StreamFailure::code($detail);
            }
            throw $code !== null && ! ($error instanceof \JsonException) ? new RuntimeException($code, 0, $error) : $error;
        } finally {
            $body->close();
        }
    }

    /** @return array<string, mixed> */
    public static function failure(Response $response, string $provider): array
    {
        return ProviderFailure::fromResponse($provider, $response)->result();
    }
}
