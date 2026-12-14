<?php

namespace App\Console\Commands;

use App\Platform\Commerce\BillingDeliveryOutbox;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class ReadBillingDelivery extends Command
{
    protected $signature = 'billing:read-staged-delivery {--renewal}';

    protected $description = 'Pass the pending authorized delivery to the native host updater';

    public function handle(BillingDeliveryOutbox $outbox): int
    {
        try {
            $body = $outbox->read((bool) $this->option('renewal'));
            if ($body !== null) {
                $this->output->write($body, options: OutputInterface::OUTPUT_RAW);
            }
        } catch (\Throwable) {
            $this->error('billing_delivery_outbox_unavailable');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
