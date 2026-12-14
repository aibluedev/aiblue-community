<?php

namespace App\Console\Commands;

use App\Platform\Modules\CastiaFirstDeliveryEligibility;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

/** Local read-only hook; never issues, imports, installs or activates a right. */
final class VerifyCastiaFirstDelivery extends Command
{
    protected $signature = 'castia:verify-first-delivery';

    protected $description = 'Verify exact signed CASTIA 0.1.0 manual first-delivery authority';

    public function handle(CastiaFirstDeliveryEligibility $eligibility): int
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
            $this->error('castia_first_delivery_rejected');

            return self::FAILURE;
        }
        $this->line('castia_first_delivery_allowed');

        return self::SUCCESS;
    }
}
