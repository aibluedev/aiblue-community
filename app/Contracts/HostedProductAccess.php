<?php

namespace App\Contracts;

/** Trusted installation/tenant projection. Writers serialize on the tenant row before changing either value. */
interface HostedProductAccess
{
    /** Assigned hosted tier, including an expired or inactive subscription. */
    public function planForTenant(string $tenant): ?string;

    /** Verified current hosted eligibility. Null grants no hosted benefits. */
    public function activePlanForTenant(string $tenant): ?string;
}
