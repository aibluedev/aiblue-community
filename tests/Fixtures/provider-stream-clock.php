<?php

namespace App\Infrastructure\AI;

// Loaded only by the isolated provider-stream test process.
function microtime(bool $asFloat = false): string|float
{
    return $asFloat ? $GLOBALS['aiblue_test_stream_clock'] : \microtime();
}
