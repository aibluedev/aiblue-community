<?php

namespace App\Contracts;

/** V1 extension boundary. Requires the caller's existing verified TenantContext.
 * In-process PHP extensions are trusted code, not sandboxed by this interface.
 * No identity override, tool execution, auto-approval or outbound connector call. */
interface WorkingMemory
{
    public const VERSION = 1;

    /** @param list<string>|null $types
     * @return array{manifest:array<string,mixed>,factual:string} */
    public function recall(string $workspace, string $project, string $query, ?array $types = null): array;

    /** Unverified private proposal; an authorized person must explicitly review.
     * @param array<string,mixed> $proposal
     * @return array<string,mixed> */
    public function propose(string $workspace, string $project, array $proposal, string $idempotencyKey): array;
}
