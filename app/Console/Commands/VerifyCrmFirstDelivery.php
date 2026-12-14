<?php

namespace App\Console\Commands;

use App\Platform\Modules\CrmFirstDeliveryEligibility;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

/** Local read-only hook; never issues, imports, installs or activates a right. */
final class VerifyCrmFirstDelivery extends Command
{
    protected $signature = 'crm:verify-first-delivery';

    protected $description = 'Verify exact signed CRM 0.2.0 manual first-delivery authority';

    public function handle(CrmFirstDeliveryEligibility $eligibility): int
    {
        try {
            $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
            $raw = stream_get_contents(is_resource($stream) ? $stream : STDIN, 131073);
            if (! is_string($raw) || strlen($raw) > 131072) {
                throw new \RuntimeException('bounded_input_required');
            }
            $request = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($request) || array_is_list($request)) {
                throw new \RuntimeException('descriptor_required');
            }
            $eligibility->assertAllowed($request);
        } catch (\Throwable) {
            $this->error('crm_first_delivery_rejected');

            return self::FAILURE;
        }
        $this->line('crm_first_delivery_allowed');

        return self::SUCCESS;
    }
}
