<?php

namespace App\Contracts;

/** Read-only projection of operator-owned subscription plans in a workspace. */
interface ConnectorPlanAccess
{
    /** @return array<string,string> Plan ID to label. */
    public function plans(string $workspace): array;

    public function activePlan(int $user, string $workspace): ?string;
}
