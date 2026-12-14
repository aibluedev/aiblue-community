<?php

namespace App\Contracts;

/** Identifies a first-party hosted tenant even before payment or after expiry. */
interface HostedStorefront
{
    public function tierForTenant(string $tenant): ?string;
}
