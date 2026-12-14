<?php

namespace App\Platform\Commerce;

use App\Contracts\AffiliatePaymentAuthority;

/** Record-only foundation_payment_events cannot certify a paid purchase. */
final class UnavailablePaymentAuthority implements AffiliatePaymentAuthority
{
    public function verify(array $event): string
    {
        abort(422, 'affiliate_authenticated_billing_adapter_unavailable');
    }
}
