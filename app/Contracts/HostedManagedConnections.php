<?php

namespace App\Contracts;

interface HostedManagedConnections
{
    /** Approved active fingerprint in the current verified tenant and workspace. */
    public function fingerprintFor(string $tenant, string $workspace, string $provider): ?string;
}
