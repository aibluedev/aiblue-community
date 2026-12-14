<?php

namespace App\Contracts;

/** Read-only authenticated customer's authoritative host usage; never creates a wallet. */
interface CustomerUsage
{
    /**
     * @return array<string, mixed>
     */
    public function funding(string $workspace, int $user): array;

    /**
     * @return array<string, mixed>
     */
    public function workspace(string $workspace, int $user): array;
}
