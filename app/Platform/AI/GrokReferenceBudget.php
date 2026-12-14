<?php

namespace App\Platform\AI;

use App\Platform\Credits\Decimal;
use App\Platform\Credits\UsageNormalizer;

/** Sequential evaluation planning only; never edits accounting, settles usage or imposes an upstream cap. */
final class GrokReferenceBudget
{
    /** @param list<array{id:string,outcome_known:bool,usage:array<string,mixed>}> $receipts
     * @param array<string,mixed> $rates Explicit versioned evaluation rates, not a customer pricing policy.
     * @return array<string,mixed> */
    public function assess(array $receipts, string $referenceUsd, int $tokenReference, int $nextInputEstimate, int $visibleOutput, int $reasoningReserve, array $rates): array
    {
        abort_unless($tokenReference > 0 && $nextInputEstimate >= 0 && $visibleOutput > 0 && $reasoningReserve >= 0 && $reasoningReserve <= 2000000 && $nextInputEstimate <= 2000000 && $visibleOutput <= 2000000 && count($receipts) <= 20, 422, 'invalid_reference_budget');
        abort_unless(($rates['model'] ?? null) === 'grok-4.7' && ($rates['currency'] ?? null) === 'USD' && is_string($rates['version'] ?? null) && $rates['version'] !== '', 422, 'reference_rates_required');
        $inputRate = Decimal::nanos($rates['input_usd_per_million'] ?? null);
        $outputRate = Decimal::nanos($rates['output_usd_per_million'] ?? null);
        $longInputRate = Decimal::nanos($rates['long_input_usd_per_million'] ?? null);
        $longOutputRate = Decimal::nanos($rates['long_output_usd_per_million'] ?? null);
        $reference = Decimal::nanos($referenceUsd);
        $calculate = fn (int $input, int $output) => Decimal::round(bcdiv(bcadd(bcmul((string) $input, $input >= 200000 ? $longInputRate : $inputRate, 0), bcmul((string) $output, $input >= 200000 ? $longOutputRate : $outputRate, 0), 0), '1000000', 18));
        $unknown = false;
        $cost = '0';
        $tokens = 0;
        $seen = [];
        $reasons = [];
        $observed = [];
        foreach ($receipts as $receipt) {
            $id = $receipt['id'];
            abort_unless($id !== '' && strlen($id) <= 200, 422, 'receipt_identity_required');
            $digest = hash('sha256', Scope::json($receipt));
            if (isset($seen[$id])) {
                if ($seen[$id] !== $digest) {
                    $reasons[] = 'conflicting_duplicate_receipt';
                    $unknown = true;
                }

                continue;
            }
            $seen[$id] = $digest;
            if (! $receipt['outcome_known']) {
                $reasons[] = 'previous_outcome_uncertain';
                $unknown = true;

                continue;
            }
            $u = app(UsageNormalizer::class)->normalize('xai', 'responses/v1', 'grok-4.7', $receipt['usage']);
            if ($u['issues'] || ! is_int($u['input_tokens']) || ! is_int($u['output_tokens']) || ! is_int($u['total_tokens']) || $u['reasoning_tokens'] === null || $u['reported_model'] !== 'grok-4.7') {
                $reasons[] = 'usage_or_model_unverified';
                $unknown = true;

                continue;
            }
            foreach ($u['modalities'] as $parts) {
                if (($parts['audio_tokens'] ?? 0) > 0 || ($parts['image_tokens'] ?? 0) > 0) {
                    $reasons[] = 'unexpected_modality_cost_unknown';
                    $unknown = true;
                }
            }
            if (array_filter($u['tools'], fn ($count) => $count === null || $count > 0)) {
                $reasons[] = 'unexpected_tool_cost_unknown';
                $unknown = true;
            }
            if (! in_array($u['service_tier'], [null, 'standard', 'default'], true)) {
                $reasons[] = 'service_tier_cost_unknown';
                $unknown = true;
            }
            $input = $u['input_tokens'];
            $output = $u['output_tokens'];
            // Explicit versioned global rates, no cache discount; reasoning is a subset of output.
            $line = $calculate($input, $output);
            $cost = bcadd($cost, $line, 0);
            $tokens += $u['total_tokens'];
            if ($u['reasoning_tokens'] > $reasoningReserve) {
                $reasons[] = 'internal_reasoning_estimate_exceeded_review_before_next';
            }
            $observed[] = ['receipt_id' => $id, 'input_tokens' => $input, 'output_tokens_including_reasoning' => $output, 'reasoning_subset' => $u['reasoning_tokens'], 'cached_input_subset' => $u['cached_tokens'], 'estimated_cost_nanos_without_cache_discount' => $line];
        }
        $next = $calculate($nextInputEstimate, $visibleOutput + $reasoningReserve);
        if (count($seen) >= 4) {
            $reasons[] = 'maximum_generation_envelope_consumed';
        }
        if (bccomp($cost, $reference, 0) >= 0 || bccomp(bcadd($cost, $next, 0), $reference, 0) > 0) {
            $reasons[] = 'reference_spend_insufficient_for_next_estimate';
        }
        if ($tokens + $nextInputEstimate + $visibleOutput + $reasoningReserve > $tokenReference) {
            $reasons[] = 'reference_usage_insufficient_for_next_estimate';
        }

        return ['may_dispatch_next' => $reasons === [], 'reasons' => array_values(array_unique($reasons)), 'observed_receipts' => $observed, 'known_reported_tokens' => $tokens, 'estimated_spend_nanos_from_reported_units' => $unknown ? null : $cost, 'known_token_cost_nanos' => $cost, 'incomplete_cost_or_usage' => $unknown, 'rates_version' => $rates['version'], 'rates_sha256' => hash('sha256', Scope::json($rates)), 'next_estimated_cost_nanos' => $next, 'reference_usd' => $referenceUsd, 'provider_enforced_cap' => false, 'actual_charge_may_exceed_estimate' => true, 'cost_basis' => 'configured_public_global_rates_no_cache_discount_not_invoice', 'accounting_records_modified' => false];
    }
}
