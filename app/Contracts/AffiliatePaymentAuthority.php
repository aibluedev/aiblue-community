<?php

namespace App\Contracts;

/** Trusted Billing bridge only. No public purchase endpoint or browser-paid boolean.
 * Identity/payment verification belongs to Billing; no plan, credit or Core grant follows here.
 * An in-process extension is trusted PHP, not sandboxed by this interface. */
interface AffiliatePaymentAuthority
{
    public const VERSION = 1;

    /** Verify webhook/receipt authenticity, module grant, tenant and merchant-account scope.
     * Return an auditable, non-secret verification reference; refuse unknown acceptance.
     *
     * @param array<string,mixed> $event */
    public function verify(array $event): string;
}
