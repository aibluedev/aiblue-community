<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerPaymentVerification;
use App\Contracts\VerifiedCreditPayment;

final class UnavailableCustomerPaymentVerification implements CustomerPaymentVerification
{
    public function available(string $workspace): bool
    {
        return false;
    }

    public function funding(string $workspace, int $user, string $purchase): string
    {
        abort(503, 'credit_purchase_verifier_unavailable');
    }

    public function verify(string $workspace, int $user, string $purchase): VerifiedCreditPayment
    {
        abort(503, 'customer_payment_verification_unavailable');
    }
}
