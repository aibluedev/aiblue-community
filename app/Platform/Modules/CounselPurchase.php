<?php

namespace App\Platform\Modules;

use Carbon\CarbonImmutable;

/** Terms of the Counsel offer. Payment and grant issuance belong to Central. */
final class CounselPurchase
{
    public const PRODUCT = 'official.ai-counsel';

    public const MAINTENANCE = 'official.ai-counsel.maintenance';

    public const AMOUNT = 29900;

    public const RENEWAL_AMOUNT = 4900;

    public const CURRENCY = 'USD';

    public const MONTHS = 6;

    public static function until(int $from): int
    {
        return CarbonImmutable::createFromTimestampUTC($from)->addMonthsNoOverflow(self::MONTHS)->getTimestamp();
    }
}
