<?php

namespace App\Contracts;

/** Trusted active hosted assignment from the verified tenant context. */
interface HostedAssignmentAccess
{
    public function activeAssignmentForTenant(string $tenant): ?VerifiedHostedAssignment;
}
