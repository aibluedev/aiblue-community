<?php

namespace App\Infrastructure\Logging;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/** Metadata only: never interpolate exception messages, request data, query strings or traces. */
final class HttpFailureEvidence
{
    /** @param array<string, int|string|null> $metadata */
    private function __construct(public readonly array $metadata) {}

    /** Metadata is constructed from trusted route definitions, not client URL/query values. */
    public static function capture(Throwable $error, Request $request): self
    {
        $id = (string) Str::uuid();
        $request->attributes->set('safe_failure_id', $id);
        $fatal = $error instanceof FatalError;
        $memory = $fatal && preg_match('/Allowed memory size of ([0-9]+) bytes exhausted \(tried to allocate ([0-9]+) bytes\)/', $error->getMessage(), $allocation);
        $timeout = $fatal && preg_match('/Maximum execution time of ([0-9]+) seconds exceeded/', $error->getMessage(), $duration);

        return new self([
            'id' => $id,
            'resource_failure' => $memory ? 'memory_exhausted' : ($timeout ? 'execution_timeout' : ($fatal ? 'unclassified_fatal' : null)),
            'memory_limit_bytes' => $memory ? (int) $allocation[1] : null,
            'allocation_bytes' => $memory ? (int) $allocation[2] : null,
            'execution_limit_seconds' => $timeout ? (int) $duration[1] : null,
            'exception' => get_class($error),
            'cause' => $error->getPrevious() ? get_class($error->getPrevious()) : null,
            'sqlstate' => $error instanceof QueryException && preg_match('/\A[A-Z0-9]{5}\z/', (string) $error->getCode()) ? (string) $error->getCode() : null,
            'file' => basename($error->getFile()),
            'line' => $error->getLine(),
            'route' => $request->route()?->uri(),
            'method' => $request->method(),
            'idempotency_sha256' => $request->hasHeader('Idempotency-Key') ? hash('sha256', $request->header('Idempotency-Key')) : null,
        ]);
    }
}
