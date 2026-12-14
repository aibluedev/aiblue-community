<?php

namespace App\Contracts;

use Illuminate\Support\Str;

/** Stable operation and exact source revision, owned by the registered source implementation. */
final readonly class ScopedExecutionReference
{
    public function __construct(
        public string $module,
        public string $operation,
        public string $revision,
        public string $sha256,
    ) {
        abort_unless(preg_match('/\A[a-z0-9][a-z0-9.-]{0,99}\z/', $module) === 1
            && Str::isUuid($operation) && strtolower($operation) === $operation
            && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $revision) === 1
            && preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1, 422, 'scoped_execution_reference_invalid');
    }

    /** @return array{module:string,operation:string,revision:string,sha256:string} */
    public function freeze(): array
    {
        return ['module' => $this->module, 'operation' => $this->operation, 'revision' => $this->revision, 'sha256' => $this->sha256];
    }

    /** @param array{module:string,operation:string,revision:string,sha256:string} $record */
    public static function restore(array $record): self
    {
        return new self($record['module'], $record['operation'], $record['revision'], $record['sha256']);
    }
}
