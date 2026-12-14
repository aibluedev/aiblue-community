<?php

namespace App\Platform\AI;

/** Trusted guard signal: this invocation did not reach its transport handler. */
final class DispatchRefused extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('serialized_request_integrity_failed');
    }
}
