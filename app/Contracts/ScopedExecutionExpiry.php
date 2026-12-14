<?php

namespace App\Contracts;

use DateTimeInterface;

/** Optional deadline for a v1 envelope. Expiry releases only allocations with no run. */
interface ScopedExecutionExpiry
{
    public function pinDeadline(string $workspace, string $project, string $envelope, DateTimeInterface $deadline): void;
}
