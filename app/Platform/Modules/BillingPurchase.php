<?php

namespace App\Platform\Modules;

use Carbon\CarbonImmutable;

final class BillingPurchase
{
    public const PRODUCT = 'official.billing';

    public const MAINTENANCE = 'official.billing.maintenance';

    public const DISCLOSURE = 'Lifetime use of the licensed version. Includes 12 months of updates and support. Each optional USD 10 purchase adds 6 months of updates and support.';

    public const UPDATES = [
        'automatic' => false,
        'includes_support' => true,
        'initial_months' => 12,
        'renewal_amount' => 1000,
        'renewal_months' => 6,
    ];

    public static function updatesUntil(int $paidAt): int
    {
        return CarbonImmutable::createFromTimestampUTC($paidAt)
            ->addMonthsNoOverflow(self::UPDATES['initial_months'])->getTimestamp();
    }

    /** @return array{starts_at:int,expires_at:int} */
    public static function maintenancePeriod(int $paidAt, int $previousUntil): array
    {
        $start = max($paidAt, $previousUntil);

        return ['starts_at' => $start, 'expires_at' => CarbonImmutable::createFromTimestampUTC($start)
            ->addMonthsNoOverflow(self::UPDATES['renewal_months'])->getTimestamp()];
    }
}
