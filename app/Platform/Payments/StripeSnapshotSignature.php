<?php

namespace App\Platform\Payments;

/** Cryptographic primitive only. Does not verify a sale, grant access or issue rights. */
final class StripeSnapshotSignature
{
    public static function verify(string $body, string $header, string $secret, int $receivedAt): string
    {
        abort_unless(strlen($body) <= 262144 && strlen($header) <= 4096 && str_starts_with($secret, 'whsec_'), 400, 'stripe_snapshot_invalid');
        preg_match_all('/(?:^|,)\s*(t|v1)=([^,]+)/', $header, $fields, PREG_SET_ORDER);
        $timestamps = array_values(array_filter($fields, fn ($v) => $v[1] === 't'));
        abort_unless(count($timestamps) === 1 && ctype_digit($timestamps[0][2]) && abs($receivedAt - (int) $timestamps[0][2]) <= 300, 400, 'stripe_signature_invalid');
        $expected = hash_hmac('sha256', $timestamps[0][2].'.'.$body, $secret);
        abort_unless(count(array_filter($fields, fn ($v) => $v[1] === 'v1' && hash_equals($expected, $v[2]))) > 0, 400, 'stripe_signature_invalid');

        return hash('sha256', $body);
    }
}
