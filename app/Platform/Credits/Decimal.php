<?php

namespace App\Platform\Credits;

use Illuminate\Validation\ValidationException;

/** All monetary arithmetic uses BCMath strings; currency scale is exactly nine decimals. */
final class Decimal
{
    /** @return numeric-string */
    public static function nanos(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A\d{1,12}(?:\.\d{1,9})?\z/', $value)) {
            throw ValidationException::withMessages(['amount' => 'Enter a non-negative decimal with up to nine decimal places.']);
        }

        assert(is_numeric($value));

        return bcmul($value, '1000000000', 0);
    }

    /** @param numeric-string $nanos
     * @return numeric-string */
    public static function money(string $nanos): string
    {
        return bcdiv($nanos, '1000000000', 9);
    }

    /** @param numeric-string $value
     * @return numeric-string */
    public static function round(string $value, string $mode = 'ceil'): string
    {
        $whole = bcadd($value, '0', 0);
        $fraction = bcsub($value, $whole, 18);

        return bcadd($whole, (bccomp($fraction, $mode === 'half_up' ? '0.5' : '0', 18) >= ($mode === 'half_up' ? 0 : 1)) ? '1' : '0', 0);
    }

    /** @param numeric-string $sale
     * @param numeric-string $value */
    public static function credits(string $sale, string $value): int
    {
        abort_unless(bccomp($value, '0', 0) > 0, 422, 'credit_unit_value_required');
        $units = self::round(bcdiv($sale, $value, 18));
        abort_unless(bccomp($units, '1000000000000', 0) <= 0, 422, 'credit_amount_overflow');

        return (int) $units;
    }
}
