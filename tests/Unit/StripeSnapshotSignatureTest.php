<?php

namespace Tests\Unit;

use App\Platform\Payments\StripeSnapshotSignature;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class StripeSnapshotSignatureTest extends TestCase
{
    public function test_original_bytes_timestamp_rotation_and_domain_secret_are_enforced(): void
    {
        $body = '{"id":"evt_SIMULATED"}';
        $secret = 'whsec_SIMULATEDcentral';
        $signature = hash_hmac('sha256', '1000.'.$body, $secret);
        $header = 't=1000,v1=old,v1='.$signature;
        $this->assertSame(hash('sha256', $body), StripeSnapshotSignature::verify($body, $header, $secret, 1001));
        foreach ([[$body, $header, 'whsec_other', 1001], [$body.' ', $header, $secret, 1001], [$body, $header.',t=1000', $secret, 1001], [$body, $header, $secret, 1301], [str_repeat('a', 262145), $header, $secret, 1001]] as $args) {
            try {
                StripeSnapshotSignature::verify(...$args);
                $this->fail('Invalid notification accepted');
            } catch (HttpException $e) {
                $this->assertSame(400, $e->getStatusCode());
            }
        }
    }
}
