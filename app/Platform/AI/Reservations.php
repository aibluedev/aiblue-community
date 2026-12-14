<?php

namespace App\Platform\AI;

/** Hold the full configured per-request ceiling. Never learn a token conversion ratio from usage. */
final class Reservations
{
    public const POLICY = 'per-attempt-v2';

    public const COUNTED = 'openai-counted-per-attempt-v3';

    // Native counts validate context; estimates do not reduce the conservative hold.
    public const GUARDED = 'provider-input-guarded-per-attempt-v4';

    public const REASONING_ESTIMATE = 'xai-estimated-reasoning-per-attempt-v5';

    public static function requiresCount(string $policy): bool
    {
        return in_array($policy, [self::COUNTED, self::GUARDED], true);
    }

    public static function perAttempt(string $policy): bool
    {
        return in_array($policy, [self::POLICY, self::COUNTED, self::GUARDED, self::REASONING_ESTIMATE], true);
    }

    public function __construct(private Scope $scope, private Credentials $credentials) {}

    /** @param array<string,mixed> $model
     * @return array<string,mixed> */
    public static function plan(array $model, string $provider, bool $web, int $steps = 3, bool $counted = false): array
    {
        $reasoning = ReasoningReserve::configured($provider, (string) ($model['id'] ?? ''));
        $native = $provider === 'xai' && $web ? 2 : 1;
        $units = ((int) $model['context_tokens'] + (int) $model['max_output_tokens'] + $reasoning) * $native;
        if ($reasoning > 0) {
            return ['policy' => self::REASONING_ESTIMATE, 'basis' => 'configured_context_visible_output_plus_internal_reasoning_estimate', 'per_attempt_units' => $units, 'internal_reasoning_reserve_per_native_turn' => $reasoning, 'internal_reasoning_reserve_total' => $reasoning * $native, 'reasoning_reserve_is_estimate' => true, 'provider_enforced_reasoning_cap' => false, 'individual_request_may_exceed_estimate' => true, 'native_turn_factor' => $native, 'maximum_client_attempts' => $steps, 'previous_upfront_units' => $units * $steps, 'measured_token_count' => false, 'continuation_requires_new_atomic_reservation' => true];
        }

        if ($counted && $provider !== 'openai') {
            return ['policy' => self::GUARDED, 'basis' => 'native_input_estimate_context_check_with_configured_ceiling_hold', 'per_attempt_units' => $units, 'count_required' => true, 'count_reduces_reservation' => false, 'native_turn_factor' => $native, 'maximum_client_attempts' => $steps, 'previous_upfront_units' => $units * $steps, 'measured_token_count' => false, 'continuation_requires_new_atomic_reservation' => true];
        }

        if ($counted) {
            return ['policy' => self::COUNTED, 'basis' => 'provider_input_count_plus_output_cap_before_each_generation', 'per_attempt_units' => 0, 'count_required' => true, 'native_turn_factor' => 1, 'maximum_client_attempts' => $steps, 'previous_upfront_units' => $units * $steps, 'measured_token_count' => false, 'continuation_requires_new_atomic_reservation' => true];
        }

        return ['policy' => self::POLICY, 'basis' => 'configured_context_plus_output_ceiling_per_http_attempt', 'per_attempt_units' => $units, 'native_turn_factor' => $native, 'maximum_client_attempts' => $steps, 'previous_upfront_units' => $units * $steps, 'measured_token_count' => false, 'continuation_requires_new_atomic_reservation' => true];
    }

    public static function assertAvailable(string $scope, int $limit, int $used, int $reserved, int $required): void
    {
        $remaining = $limit - $used - $reserved;
        if ($required > $remaining) {
            $reason = $scope === 'project' && $required > $limit
                ? 'project_request_exceeds_allowance'
                : $scope.'_budget_exhausted';
            throw new AdmissionFailure($reason, null, [
                'scope' => $scope,
                'limit' => $limit,
                'settled' => $used,
                'reserved' => $reserved,
                'available' => max(0, $remaining),
                'required' => $required,
            ]);
        }
    }

    public function ensure(string $w, \stdClass $run, int $required): void
    {
        $p = $this->scope->table('ai_projects', $w)->where('id', $run->project_id)->lockForUpdate()->firstOrFail();
        $hold = $this->scope->table('ai_holds', $w)->where('run_id', $run->id)->lockForUpdate()->firstOrFail();
        abort_unless($hold->state === 'held' && $hold->units <= $required, 409, 'reservation_state_invalid');
        $extra = $required - $hold->units;
        if ($extra === 0) {
            return;
        }
        abort_if($p->budget_used + $p->budget_reserved + $extra > $p->budget_limit, 422, 'project_budget_exhausted');
        $this->credentials->reserve($w, $hold->provider, $extra, (bool) ($hold->managed_gateway ?? false));
        $this->scope->table('ai_projects', $w)->where('id', $p->id)->increment('budget_reserved', $extra);
        $this->scope->table('ai_holds', $w)->where('id', $hold->id)->increment('units', $extra);
    }

    /** Called only after immutable known-usage settlement; uncertain attempts keep their complete hold. */
    public function releaseKnown(string $w, \stdClass $run, \stdClass $attempt): void
    {
        $hold = $this->scope->table('ai_holds', $w)->where('run_id', $run->id)->lockForUpdate()->firstOrFail();
        $units = (int) ($attempt->reserved_units ?? 0);
        abort_unless($hold->state === 'held' && $units > 0 && $hold->units === $units, 409, 'reservation_state_invalid');
        $this->scope->table('ai_projects', $w)->where('id', $run->project_id)->decrement('budget_reserved', $units);
        $this->credentials->release($w, $hold->provider, $units, (bool) ($hold->managed_gateway ?? false));
        $this->scope->table('ai_holds', $w)->where('id', $hold->id)->update(['units' => 0]);
    }
}
