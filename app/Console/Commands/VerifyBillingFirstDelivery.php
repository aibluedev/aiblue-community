<?php

namespace App\Console\Commands;

use App\Platform\Modules\BillingFirstDeliveryEligibility;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

/** Native host hook. No HTTP route, key output, transport, issuance or mutation. */
final class VerifyBillingFirstDelivery extends Command
{
    protected $signature = 'billing:verify-first-delivery';

    protected $description = 'Verify the signed authorization for the exact first Billing installation';

    public function handle(BillingFirstDeliveryEligibility $eligibility): int
    {
        try {
            $input = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
            $raw = stream_get_contents(is_resource($input) ? $input : STDIN, 131073);
            if (! is_string($raw) || strlen($raw) > 131072) {
                throw new \RuntimeException('bounded_input_required');
            }
            $request = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($request) || array_is_list($request)) {
                throw new \RuntimeException('descriptor_required');
            }
            $eligibility->assertAllowed($request);
        } catch (\Throwable) {
            $this->error('billing_first_delivery_rejected');

            return self::FAILURE;
        }
        $this->line('billing_first_delivery_allowed');

        return self::SUCCESS;
    }
}
