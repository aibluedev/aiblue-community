<?php

namespace App\Platform\Commerce;

use InvalidArgumentException;

/** Selected ISO4217 minor-unit facts, SIX list published 2026-09-17. No runtime network. */
final class Currencies
{
    public const MINOR_UNITS = ['AUD' => 2, 'BHD' => 3, 'BRL' => 2, 'CAD' => 2, 'CHF' => 2, 'CLP' => 0, 'EUR' => 2, 'GBP' => 2, 'INR' => 2, 'JOD' => 3, 'JPY' => 0, 'KRW' => 0, 'KWD' => 3, 'MXN' => 2, 'OMR' => 3, 'TND' => 3, 'USD' => 2];

    public static function digits(string $currency): int
    {
        return self::MINOR_UNITS[$currency] ?? throw new InvalidArgumentException('unsupported_currency');
    }
}
