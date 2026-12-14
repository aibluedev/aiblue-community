<?php

namespace App\Platform\Commerce;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AffiliateRules
{
    /** No invented commission, attribution or recurring policy is activated by default.
     * @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function validate(array $input): array
    {
        $rules = [
            'type' => ['required', 'in:percentage,fixed'],
            'rate' => ['required', 'string', 'regex:/\A(?:0|[1-9]\d{0,12})(?:\.\d{1,3})?\z/'],
            'currency' => ['required', Rule::in(array_keys(Currencies::MINOR_UNITS))],
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['required', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,119}\z/', 'distinct'],
            'basis' => ['required', 'in:purchase_amount,eligible_amount'],
            'eligibility' => ['required', 'in:one_time,recurring'],
            'rounding' => ['required', 'in:floor,half_up'],
            'conflict_policy' => ['required', 'in:first_touch,last_touch'],
            'window_days' => ['required', 'integer', 'between:1,365'],
            'refund_policy' => ['required', 'in:reverse,manual_review'],
            'deactivation_policy' => ['required', 'in:stop_unconverted,honor_registered'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ];
        abort_unless(array_diff(array_keys($input), array_keys($rules)) === [], 422, 'affiliate_unknown_rule_field');
        $d = Validator::make($input, $rules)->validate();
        if ($d['type'] === 'percentage') {
            abort_unless(bccomp($d['rate'], '100', 3) <= 0, 422, 'affiliate_percentage_range');
        } else {
            try {
                Money::fromDecimal($d['rate'], $d['currency']);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['rate' => 'affiliate_currency_precision']);
            }
        }
        $d['rate'] = $d['type'] === 'percentage' ? bcadd($d['rate'], '0', 3) : Money::fromDecimal($d['rate'], $d['currency'])->decimal();
        $d['window_days'] = (int) $d['window_days'];
        $d['effective_from'] = CarbonImmutable::parse($d['effective_from'])->utc()->toIso8601String();
        $d['effective_until'] = empty($d['effective_until']) ? null : CarbonImmutable::parse($d['effective_until'])->utc()->toIso8601String();
        sort($d['products']);

        // Stable key order for immutable snapshots and event conflict detection.
        ksort($d);

        return $d;
    }

    /** @param array<string,mixed> $rule
     * @return numeric-string */
    public function commission(array $rule, string $basisMinor): string
    {
        abort_unless(is_numeric($basisMinor), 422);
        $amount = $rule['type'] === 'fixed'
            ? Money::fromDecimal($rule['rate'], $rule['currency'])->amountMinor
            : bcdiv(bcmul($basisMinor, $rule['rate'], 3), '100', 6);

        return $this->round($amount, $rule['rounding']);
    }

    /** @return numeric-string */
    public function round(string $amount, string $method): string
    {
        abort_unless(is_numeric($amount), 422);
        abort_unless(bccomp($amount, '0', 6) >= 0 && in_array($method, ['floor', 'half_up'], true), 422);

        return bcadd($amount, $method === 'half_up' ? '0.5' : '0', 0);
    }
}
