<?php

namespace App\Contracts;

/** Tag the host-reviewed source implementation with ScopedDrafts::TAG. */
interface ScopedDraftSource
{
    public function module(): string;

    /**
     * Verify the current actor, project, module rights, source revision and authorized content digest.
     * The operation must already exist. A null run means first admission.
     * A non-null run must belong to the source operation, including on replay and while the worker is active.
     * Throw on denial. Keep the check within the caller's tenant transaction.
     */
    public function authorize(string $workspace, string $project, ScopedDraftReference $reference, ?string $run): void;
}
