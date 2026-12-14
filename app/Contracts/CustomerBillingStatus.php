<?php

namespace App\Contracts;

/** Optional verified subscription/allowance status, independent of host credit units. */
interface CustomerBillingStatus
{
    /**
     * @return array<string, mixed>|null
     */
    public function read(string $workspace, int $user): ?array;
}
