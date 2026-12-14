<?php

namespace App\Platform\AI;

use App\Contracts\WorkingMemory;

final class WorkingMemoryBridge implements WorkingMemory
{
    public function __construct(private Memories $memories) {}

    public function recall(string $workspace, string $project, string $query, ?array $types = null): array
    {
        abort_unless(mb_strlen($query) <= 4000, 422);

        return $this->memories->select($workspace, $project, $query, types: $types);
    }

    public function propose(string $workspace, string $project, array $proposal, string $idempotencyKey): array
    {
        abort_unless(! isset($proposal['action']) && ! isset($proposal['memory_id']) && ($proposal['scope'] ?? 'personal') === 'personal', 422, 'memory_proposal_starts_private');

        return $this->memories->mutate($workspace, $project, [...$proposal, 'action' => 'propose', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'personal', 'proposal_origin' => 'extension'], $idempotencyKey);
    }
}
