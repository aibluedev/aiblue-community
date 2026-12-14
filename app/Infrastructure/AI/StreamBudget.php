<?php

namespace App\Infrastructure\AI;

use RuntimeException;

/** Trusted server resource limits; raw SSE overhead is not output-token usage. */
final class StreamBudget
{
    public readonly int $rawBytes;

    public readonly int $frameBytes;

    public readonly int $frames;

    public readonly int $outputBytes;

    public function __construct()
    {
        $this->rawBytes = $this->bounded('raw_bytes', 64 * 1024 * 1024, 1024, 128 * 1024 * 1024);
        $this->frameBytes = $this->bounded('frame_bytes', 8 * 1024 * 1024, 256, 16 * 1024 * 1024);
        $this->frames = $this->bounded('frames', 200000, 1, 500000);
        $this->outputBytes = $this->bounded('output_bytes', 4 * 1024 * 1024, 1024, 8 * 1024 * 1024);
    }

    public function check(int $raw, int $buffer, int $count): void
    {
        if ($raw > $this->rawBytes) {
            throw new RuntimeException('provider_stream_byte_limit');
        }
        if ($buffer > $this->frameBytes) {
            throw new RuntimeException('provider_stream_frame_limit');
        }
        if ($count > $this->frames) {
            throw new RuntimeException('provider_stream_event_limit');
        }
    }

    private function bounded(string $key, int $default, int $min, int $max): int
    {
        $value = config('ai.stream_limits.'.$key, $default);
        if (! is_numeric($value) || (int) $value < $min || (int) $value > $max) {
            throw new RuntimeException('invalid_stream_resource_policy');
        }

        return (int) $value;
    }
}
