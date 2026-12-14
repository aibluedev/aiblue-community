<?php

namespace App\Platform\Identity;

/** Future trusted adapter contract. No implementation, public webhook or checkout is installed. */
interface PaymentProvider
{
    /** Verify authenticity before returning a normalized event. Never grant resource access.
     * @return array<string,mixed> */
    public function verify(string $payload, string $signature): array;
}
