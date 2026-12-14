<?php

namespace App\Platform\Credits;

use App\Platform\Identity\PublicChatOnboarding;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @phpstan-type EstimateAssumptions array{credits: int, input_tokens: int, output_tokens: int, cached_tokens: int, web_calls: int, messages_per_conversation: int, conversations: int, monthly_signups: int, max_subsidy: numeric-string|int|float|null}
 */
final class FreePlanEstimate
{
    public function __construct(private CreditSettings $settings, private Pricing $pricing) {}

    /**
     * @param  list<array<string, mixed>>  $models
     * @param  EstimateAssumptions  $assumptions
     * @param  array<string, mixed>|null  $draft
     * @return array<string, mixed>
     */
    public function forModels(string $workspace, array $models, array $assumptions, ?array $draft = null): array
    {
        $rows = [];
        foreach ($models as $model) {
            $override = $draft !== null && $draft['provider'] === $model['provider'] && $draft['rate']['model'] === $model['id']
                && $draft['rate']['api'] === $model['api'] ? $draft : null;
            $rows[] = [...$model, ...$this->model($workspace, $model, $assumptions, $override)];
        }

        return ['models' => $rows, 'assumptions' => $assumptions, ...$this->aggregate($rows, $assumptions)];
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  EstimateAssumptions  $a
     * @param  array<string, mixed>|null  $draft
     * @return array<string, mixed>
     */
    private function model(string $workspace, array $model, array $a, ?array $draft): array
    {
        try {
            $frozen = $draft ?? $this->settings->freeze($workspace, $model['provider'], $model['api'], $model['id'], false);
        } catch (HttpExceptionInterface $failure) {
            return ['warning' => $failure->getMessage()];
        }
        if (! PublicChatOnboarding::isBounded($frozen) || $frozen['policy']['kind'] === 'licensed_hosted') {
            return ['warning' => $frozen['policy'] ? 'credit_policy_not_bounded' : 'credit_policy_not_bound'];
        }
        $rate = $frozen['rate'];
        $policy = $frozen['policy'];
        $input = $a['input_tokens'];
        $output = $a['output_tokens'];
        $cached = $a['cached_tokens'];
        $web = $a['web_calls'];
        if ($cached > $input || ($model['context_tokens'] !== null && $input + $output > $model['context_tokens'])
            || ($model['max_output_tokens'] !== null && $output > $model['max_output_tokens'])) {
            return ['warning' => 'estimate_model_limit'];
        }
        if ($web && (! $model['web_search'] || in_array('native_search_fees', $policy['excluded_costs'], true))) {
            return ['warning' => 'estimate_search_not_covered'];
        }
        $quote = $this->pricing->quote([
            'components' => ['input' => $input - $cached, 'cached_input' => $cached, 'output' => $output],
            'tools' => ['web_search_call' => $web],
            'issues' => [],
            'reported_model' => null,
            'service_tier' => $rate['service_tier'],
            'input_tokens' => $input,
            'output_tokens' => $output,
        ], $frozen);
        if ($quote['status'] !== 'priced') {
            return ['warning' => $quote['issues'][0]];
        }
        try {
            $reserve = $this->pricing->reserve($frozen, $input + $output, $output, true, $web > 0, $model['api']);
        } catch (HttpExceptionInterface $failure) {
            return ['warning' => $failure->getMessage()];
        }
        $debit = $quote['credits'];
        $reservation = max($debit, $reserve['credits']);
        if ($reservation > $policy['max_credits_per_attempt']) {
            return ['warning' => 'estimate_attempt_ceiling'];
        }

        $allowance = $a['credits'];
        // The next attempt needs the full hold even if its eventual debit is smaller.
        $messages = $allowance < $reservation ? 0 : ($debit > 0 ? 1 + intdiv($allowance - $reservation, $debit) : null);
        $expected = min($messages ?? PHP_INT_MAX, $a['messages_per_conversation'] * $a['conversations']);
        $providerCost = $quote['cost_nanos'];

        return [
            'currency' => $quote['currency'],
            'policy_id' => $policy['id'],
            'policy_kind' => $policy['kind'],
            'policy_name' => $policy['name'],
            'policy_version' => $policy['version'],
            'rounding' => $policy['rounding'],
            'max_credits_per_attempt' => $policy['max_credits_per_attempt'],
            'excluded_costs' => $policy['excluded_costs'],
            'rate_id' => $rate['id'],
            'rate_version' => $rate['version'],
            'rate_source' => $rate['synthetic'] ? null : ($rate['source_reference'] ?? null),
            'draft' => $draft !== null,
            'rate_verified_at' => $rate['created_at'],
            'rate_effective_until' => $rate['effective_until'],
            'synthetic' => $rate['synthetic'],
            'credits_per_message' => $debit,
            'reservation_credits' => $reservation,
            'estimated_messages' => $messages,
            'expected_messages_per_user' => $expected,
            'credit_reference' => Decimal::money(bcmul($policy['credit_value_nanos'], (string) $allowance, 0)),
            'provider_per_message' => Decimal::money($providerCost),
            'sale_reference_per_message' => Decimal::money($quote['sale_nanos']),
            'provider_per_user' => Decimal::money(bcmul($providerCost, (string) $expected, 0)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  EstimateAssumptions  $a
     * @return array<string, mixed>
     */
    private function aggregate(array $rows, array $a): array
    {
        $usable = array_filter($rows, fn (array $row) => ! isset($row['warning']));
        if (! $usable || count($usable) !== count($rows) || count(array_unique(array_column($usable, 'policy_id'))) !== 1) {
            return ['recommendation' => null, 'exposure' => null];
        }

        $providerPerUser = '0';
        $highestUnitCost = '0';
        $highestCostPerCredit = '0';
        $hasPositiveCostWithoutDebit = false;
        $required = '0';
        $budgetAllowance = '1000000000';
        $desired = $a['messages_per_conversation'] * $a['conversations'];
        $maxSubsidy = $a['max_subsidy'] !== null ? (string) $a['max_subsidy'] : null;
        foreach ($usable as $row) {
            if (bccomp($row['provider_per_user'], $providerPerUser, 9) > 0) {
                $providerPerUser = $row['provider_per_user'];
            }
            $reserve = (int) $row['reservation_credits'];
            $debit = (int) $row['credits_per_message'];
            $unitCost = $row['provider_per_message'];
            if (bccomp($unitCost, $highestUnitCost, 9) > 0) {
                $highestUnitCost = $unitCost;
            }
            $hasPositiveCostWithoutDebit = $hasPositiveCostWithoutDebit || ($debit === 0 && bccomp($unitCost, '0', 9) > 0);
            if ($debit > 0) {
                $ratio = bcdiv($unitCost, (string) $debit, 18);
                if (bccomp($ratio, $highestCostPerCredit, 18) > 0) {
                    $highestCostPerCredit = $ratio;
                }
            }
            $needed = bcadd((string) $reserve, bcmul((string) ($desired - 1), (string) $debit, 0), 0);
            if (bccomp($needed, $required, 0) > 0) {
                $required = $needed;
            }
            if ($maxSubsidy !== null && bccomp($row['provider_per_message'], '0', 9) > 0) {
                $affordable = bcdiv($maxSubsidy, $row['provider_per_message'], 0);
                // Below this boundary a user cannot reserve their first over-budget attempt.
                $ceiling = bcsub(bcadd((string) $reserve, bcmul($affordable, (string) $debit, 0), 0), '1', 0);
                // Mixed usage can consume smaller debits first. Use the strictest cost-per-credit bound.
                $mixedCeiling = bcdiv(bcmul($maxSubsidy, (string) $debit, 9), $row['provider_per_message'], 0);
                foreach ([$ceiling, $mixedCeiling] as $limit) {
                    if (bccomp($limit, $budgetAllowance, 0) < 0) {
                        $budgetAllowance = $limit;
                    }
                }
            }
        }
        if (count($usable) > 1) {
            // A mixed sequence may start with a high hold and then use a cheaper model.
            $messageBound = bcmul($highestUnitCost, (string) $desired, 9);
            $creditBound = bcmul($highestCostPerCredit, (string) $a['credits'], 18);
            $providerPerUser = $hasPositiveCostWithoutDebit || bccomp($messageBound, $creditBound, 18) <= 0
                ? $messageBound : Decimal::money(Decimal::round(bcmul($creditBound, '1000000000', 18)));
        }
        $target = $maxSubsidy === null ? $required : $budgetAllowance;
        $recommended = bccomp($target, '1', 0) >= 0 && bccomp($target, '1000000000', 0) <= 0 ? (int) $target : null;
        $cohorts = [];
        foreach (array_unique([100, 1000, 10000, $a['monthly_signups']]) as $size) {
            $cohorts[] = ['signups' => $size, 'provider_cost' => bcmul($providerPerUser, (string) $size, 9)];
        }

        return [
            'recommendation' => $recommended,
            'exposure' => ['currency' => reset($usable)['currency'], 'per_user' => $providerPerUser, 'cohorts' => $cohorts],
        ];
    }
}
