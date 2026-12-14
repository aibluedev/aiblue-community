<?php

namespace App\Platform\AI;

final class RunDelivery
{
    public const RECEIPT_PENDING = 'provider_usage_receipt_pending_after_delivery';

    public const UNKNOWN_OUTCOME_RESOLVED = 'operator_resolved_unknown_outcome';

    public static function state(string $state, ?string $error): string
    {
        return $state === 'reconciling' && $error === self::RECEIPT_PENDING ? 'completed' : $state;
    }
}
