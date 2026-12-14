<?php

namespace App\Platform\AI;

/** Internal planning allowance, never a provider-enforced reasoning/output cap. */
final class ReasoningReserve
{
    public static function configured(string $provider, string $model): int
    {
        if ($provider !== 'xai' || $model !== 'grok-4.7') {
            return 0;
        }
        $value = config('ai.xai_reasoning_reserve_tokens', 0);
        abort_unless(is_int($value) || is_string($value), 422, 'reasoning_reserve_configuration_invalid');
        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2000000]]);
        abort_unless($validated !== false, 422, 'reasoning_reserve_configuration_invalid');

        return $validated;
    }
}
