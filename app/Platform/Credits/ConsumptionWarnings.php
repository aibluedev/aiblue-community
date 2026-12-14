<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerBillingStatus;
use App\Contracts\CustomerUsage;
use App\Platform\Tenancy\TenantContext;

/** Informational only. Admission remains authoritative. */
final class ConsumptionWarnings
{
    /**
     * @return array<string, mixed>
     */
    public function workspace(string $workspace, int $user): array
    {
        $funding = app(CustomerUsage::class)->funding($workspace, $user)['funding'];
        $billing = app(CustomerBillingStatus::class)->read($workspace, $user);
        $available = $funding['available'];
        $reserved = $funding['reserved'] ?? 0;
        $prepaid = $funding['debit_enabled'] && $funding['effective'] && ! $funding['free_waiver_effective'] && is_int($available);
        $allowance = $billing['allowance'] ?? null;
        $verified = ($billing['temporal_validity'] ?? null) === 'paid'
            && ($allowance['limit'] ?? 0) > 0 && isset($allowance['used'], $allowance['held'], $allowance['remaining']);
        $code = match (true) {
            $billing !== null && ! $billing['module_available'] => 'billing_unavailable',
            ($billing['temporal_validity'] ?? null) === 'ended' => 'paid_period_ended',
            $verified && $allowance['remaining'] === 0 => 'allowance_empty',
            $prepaid && $available <= 10 && $reserved > 0 => 'credits_held',
            $prepaid && $available === 0 => 'credits_empty',
            $verified && $allowance['limit'] >= $allowance['remaining'] * 5 => 'allowance_low',
            $prepaid && $available <= 10 => 'credits_low',
            default => null,
        };
        $showAllowance = in_array($code, ['allowance_low', 'allowance_empty'], true);
        $blocked = $code !== null && ! in_array($code, ['allowance_low', 'credits_low', 'credits_held'], true)
            || ($code === 'credits_held' && $available === 0);

        return [
            'alerts' => $code === null ? [] : [$code],
            'available_credits' => in_array($code, ['credits_low', 'credits_held'], true) ? $available : null,
            'reserved_credits' => $code === 'credits_held' ? $reserved : null,
            'consumed_ratio' => $showAllowance ? $allowance['used'] / $allowance['limit'] : null,
            'allowance_held' => $showAllowance ? $allowance['held'] : null,
            'period_end' => $showAllowance ? $allowance['period_end'] : null,
            'blocked' => $blocked,
            'basis' => hash('sha256', json_encode([
                app(TenantContext::class)->tenantId(), $workspace, $user, $code, $allowance['period_end'] ?? null,
            ], JSON_THROW_ON_ERROR)),
            'usage_url' => '/settings/usage',
            'billing_url' => null,
            'action' => in_array($code, ['credits_empty', 'billing_unavailable', 'paid_period_ended'], true) ? 'ask_admin' : 'view_usage',
        ];
    }
}
