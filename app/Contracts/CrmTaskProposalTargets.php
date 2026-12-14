<?php

namespace App\Contracts;

/** Optional, read-only CRM integration. Every call uses the active verified TenantContext. */
interface CrmTaskProposalTargets
{
    /** Reject unavailable integration rights or a record outside the actor's project scope. */
    public function authorizeRecord(string $workspace, string $project, string $record): void;

    /** Return one currently eligible project assignee, or null for an unknown or ambiguous label. */
    public function resolveAssignee(string $workspace, string $project, string $record, string $label): ?int;
}
