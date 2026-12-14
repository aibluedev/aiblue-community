<?php

namespace App\Infrastructure\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/** Ordinary logs carry no request bodies, query bindings or exception traces. */
final class SafeLog
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(fn (LogRecord $record) => $record->with(
            message: 'Application event; sensitive details omitted.',
            context: ($record->context['safe_http_failure'] ?? null) instanceof HttpFailureEvidence ? ['safe_http_failure' => $record->context['safe_http_failure']->metadata] : [],
            extra: [],
        ));
    }
}
