<?php

namespace App\Contracts;

/** Trusted precompiled payment adapter. No public route accepts a verified-payment DTO. */
interface CustomerPaymentVerification
{
    public function available(string $workspace): bool;

    /** Read immutable purchase/account lineage without Billing row locks. No evidence supplied by caller. */
    public function funding(string $workspace, int $user, string $purchase): string;

    /** Perform canonical provider reads against immutable local purchase associations. */
    public function verify(string $workspace, int $user, string $purchase): VerifiedCreditPayment;
}
