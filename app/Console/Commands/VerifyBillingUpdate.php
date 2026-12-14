<?php

namespace App\Console\Commands;

use App\Platform\Modules\BillingUpdateEligibility;
use App\Platform\Modules\ModuleMetadata;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

/** Local updater hook; deliberately has no HTTP route, mutation or transport. */
final class VerifyBillingUpdate extends Command
{
    protected $signature = 'billing:verify-update {--independent-publication : Verify an authenticated standalone release publication}';

    protected $description = 'Verify local Billing update rights against an already verified release descriptor';

    public function handle(BillingUpdateEligibility $eligibility): int
    {
        try {
            $input = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
            $raw = stream_get_contents(is_resource($input) ? $input : STDIN, 8193);
            if (! is_string($raw) || strlen($raw) > 8192) {
                throw new \RuntimeException('bounded_input_required');
            }
            $descriptor = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($descriptor) || array_is_list($descriptor)
                || (! $this->option('independent-publication') && ($descriptor['version'] ?? null) !== ModuleMetadata::BILLING_VERSION)) {
                throw new \RuntimeException('descriptor_required');
            }
            $eligibility->assertAllowed($descriptor);
        } catch (\Throwable) {
            $this->error('billing_update_rejected');

            return self::FAILURE;
        }
        $this->line('billing_update_allowed');

        return self::SUCCESS;
    }
}
