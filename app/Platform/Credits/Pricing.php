<?php

namespace App\Platform\Credits;

use App\Platform\AI\NativeSearchLimit;

final class Pricing
{
    /**
     * @param array<string,mixed> $normalized
     * @param array<string,mixed> $frozen
     * @return array<string,mixed> */
    public function quote(array $normalized, array $frozen): array
    {
        $rate = $frozen['rate'] ?? null;
        $policy = $frozen['policy'] ?? null;
        /** @var list<string> $issues */
        $issues = $normalized['issues'];
        $covered = [];
        if (! $rate || ! $policy) {
            $issues[] = 'pricing_not_configured';
        }
        if ($rate && $normalized['reported_model'] !== null && ! in_array($normalized['reported_model'], $rate['response_models'], true)) {
            $issues[] = 'receipt_model_not_covered';
        }
        if ($rate && $normalized['service_tier'] !== null && $normalized['service_tier'] !== $rate['service_tier']) {
            $issues[] = 'receipt_service_tier_not_covered';
        }
        if ($rate && ($normalized['input_tokens'] ?? 0) > $rate['input_ceiling']) {
            $issues[] = 'receipt_context_tier_not_covered';
        }
        if ($issues) {
            return ['status' => 'unresolved', 'issues' => array_values(array_unique($issues)), 'cost_nanos' => null, 'sale_nanos' => null, 'credits' => null, 'currency' => $policy['currency'] ?? null, 'lines' => []];
        }
        $parts = $normalized['components'];
        // An unknown cache split is priceable only if every possible input category has the same explicit price.
        $inputKeys = array_intersect(array_keys($parts), ['input', 'cached_input', 'cache_write_5m', 'cache_write_1h', 'cache_write_unknown']);
        if (array_filter($inputKeys, fn ($key) => $parts[$key] === null) && $normalized['input_tokens'] !== null) {
            $inputRates = array_map(fn ($key) => $rate['prices'][$key] ?? null, $inputKeys);
            if (! in_array(null, $inputRates, true) && count(array_unique($inputRates)) === 1) {
                foreach ($inputKeys as $key) {
                    unset($parts[$key]);
                }
                $parts['input'] = $normalized['input_tokens'];
            }
        }
        $parts = [...$parts, ...$normalized['tools']];
        $cost = '0';
        foreach ($parts as $key => $quantity) {
            if (in_array($key, ['web_search_call', 'x_posts_fetched', 'x_users_fetched'], true) && in_array('native_search_fees', $policy['excluded_costs'], true)) {
                continue;
            }
            if ($quantity === 0 || $quantity === '0') {
                continue;
            }
            $price = $rate['prices'][$key] ?? null;
            if ($quantity === null || $price === null) {
                $issues[] = $quantity === null ? 'usage_unknown:'.$key : 'rate_missing:'.$key;

                continue;
            }
            $denominator = in_array($key, ['input', 'cached_input', 'cache_write_5m', 'cache_write_1h', 'cache_write_unknown', 'output'], true) ? '1000000' : ($key === 'audio_second' ? '1' : '1000');
            $numericQuantity = (string) $quantity;
            abort_unless(is_numeric($numericQuantity), 422);
            $line = bcdiv(bcmul($numericQuantity, $price, 18), $denominator, 18);
            $cost = bcadd($cost, $line, 18);
            $covered[] = ['component' => $key, 'quantity' => $quantity, 'rate_nanos' => $price, 'per' => $denominator, 'unrounded_cost_nanos' => $line];
        }
        if ($issues) {
            return ['status' => 'unresolved', 'issues' => array_values(array_unique($issues)), 'cost_nanos' => null, 'sale_nanos' => null, 'credits' => null, 'currency' => $policy['currency'], 'lines' => $covered];
        }
        $unroundedCost = $cost;
        $cost = Decimal::round($cost, $policy['rounding']);
        $sale = Decimal::round(bcdiv(bcmul($unroundedCost, (string) (10000 + $policy['markup_bps']), 18), '10000', 18), $policy['rounding']);
        if ($policy['kind'] === 'licensed_hosted') {
            $minimum = Decimal::round(bcmul($unroundedCost, '4', 18), 'ceil');
            $sale = bccomp($sale, $minimum, 0) >= 0 ? $sale : $minimum;
        }
        $creditNumber = Decimal::round(bcdiv($sale, $policy['credit_value_nanos'], 18));
        if (bccomp($creditNumber, '1000000000000', 0) > 0) {
            return ['status' => 'unresolved', 'issues' => ['credit_amount_overflow'], 'cost_nanos' => $cost, 'sale_nanos' => $sale, 'credits' => null, 'currency' => $policy['currency'], 'lines' => $covered];
        }

        return ['status' => 'priced', 'issues' => [], 'cost_nanos' => $cost, 'sale_nanos' => $sale, 'credits' => Decimal::credits($sale, $policy['credit_value_nanos']), 'currency' => $policy['currency'], 'lines' => $covered, 'cost_basis' => 'configured_rates_times_reported_units_not_invoice', 'excluded_costs' => $policy['excluded_costs'], 'customer_payment_received' => false, 'reasoning_already_in_output' => true];
    }

    /** The current durable token reservation is an admission ceiling, never actual usage.
     *
     * @param array<string,mixed> $frozen
     * @return array<string,mixed> */
    public function reserve(array $frozen, int $units, int $output, bool $counted, bool $web, string $api): array
    {
        $rate = $frozen['rate'];
        $policy = $frozen['policy'];
        abort_if($web && in_array($frozen['provider'], ['gemini', 'xai'], true), 422, 'credit_native_tool_bound_unavailable');
        if ($api === 'audio-transcriptions/v1') {
            $parts = ['audio_second' => $units];
            $input = $out = null;
        } elseif ($api === 'embeddings/v1') {
            $parts = ['input' => $units, 'output' => 0];
            $input = $units;
            $out = 0;
        } else {
            $inputPrices = array_filter(array_intersect_key($rate['prices'], array_flip(['input', 'cached_input', 'cache_write_5m', 'cache_write_1h', 'cache_write_unknown'])), fn ($v) => $v !== null);
            abort_unless(isset($rate['prices']['input'], $rate['prices']['cached_input'], $rate['prices']['output']) && $inputPrices !== [], 422, 'credit_rate_components_missing');
            $maximum = '0';
            foreach ($inputPrices as $price) {
                if (bccomp($price, $maximum, 0) > 0) {
                    $maximum = $price;
                }
            }
            if ($counted) {
                $input = max(0, $units - $output);
                $out = $output;
                $parts = ['input' => $input, 'output' => $out];
            } else {
                // Unknown split across the bounded inclusive total: use the higher input/output rate once.
                if (bccomp($rate['prices']['output'], $maximum, 0) > 0) {
                    $maximum = $rate['prices']['output'];
                }
                $input = max(0, $units - $output);
                $out = 0;
                $parts = ['input' => $units, 'output' => 0];
            }
            $frozen['rate']['prices']['input'] = $maximum;
        }
        $tools = [];
        if ($web && ! in_array('native_search_fees', $policy['excluded_costs'], true)) {
            abort_unless(in_array($frozen['provider'], ['openai', 'anthropic'], true), 422, 'credit_native_tool_bound_unavailable');
            $tools['web_search_call'] = $frozen['provider'] === 'openai'
                ? NativeSearchLimit::read($frozen['native_search_max_calls'] ?? null) : 2;
        }
        $quote = $this->quote(['components' => $parts, 'tools' => $tools, 'issues' => [], 'reported_model' => null, 'service_tier' => null, 'input_tokens' => $input, 'output_tokens' => $out], $frozen);
        abort_unless($quote['status'] === 'priced', 422, 'credit_rate_components_missing');

        return $quote;
    }
}
