<?php

namespace App\Contracts;

/** Register a single source per module using ScopedExecution::SOURCE_TAG. */
interface ScopedExecutionSource
{
    public function module(): string;

    /**
     * Deny unless the current principal owns the durable operation and can use this exact
     * revision and digest in this project. Verify module rights and source grants on each call.
     * A null stage is the parent reservation; a non-null run must belong to the supplied stage.
     */
    public function authorize(string $workspace, string $project, ScopedExecutionReference $source, ?string $stage, ?string $run, bool $execution): void;
}
