<?php

namespace App\Contracts;

/** Published Skills application boundary. Calls use the current verified TenantContext. */
interface SkillTaskProposalReceipts
{
    /** @return list<array<string,mixed>> */
    public function assigned(string $workspace, string $project): array;

    /**
     * Run the pinned definition and persist its receipt without applying the proposed change.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function run(string $workspace, string $project, array $data): array;

    /**
     * Resolve the exact persisted published receipt and reauthorize its project, pin, sources and target.
     * The caller owns review and any subsequent operation.
     *
     * @return array<string,mixed>
     */
    public function resolveTaskProposal(string $workspace, string $project, string $run, string $proposal, string $digest): array;
}
