<?php

namespace App\Contracts;

/** Trusted hosting projection of the current verified paid Pro monthly period. */
interface HostedProPeriods
{
    public function currentForTenant(string $tenant): ?VerifiedHostedProPeriod;
}
