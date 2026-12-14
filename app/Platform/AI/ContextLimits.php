<?php

namespace App\Platform\AI;

use Illuminate\Validation\ValidationException;

/** Per-model context policy on the platform's existing provider endpoints. */
final class ContextLimits
{
    public const FALLBACK = 200_000;

    /**
     * @param  array<string,mixed>  $discovered
     * @param  array<string,mixed>  $approved
     * @return array{setting_maximum:int,documented_maximum:?int,account_maximum:?int}
     */
    public static function capability(string $provider, string $model, array $discovered = [], array $approved = []): array
    {
        $documented = ProviderCatalog::reviewed($provider)[$model]['documented_context_tokens'] ?? ($approved['context_limit'] ?? null);
        $account = $discovered['context_limit'] ?? null;
        if (! is_int($account) || $account < 1 || $account > 2_000_000) {
            $account = null;
        }

        // Some endpoints report input capacity instead of the combined window.
        // Treat a lower account limit as a conservative ceiling on local policy.
        $maximum = $documented !== null && $account !== null ? min($documented, $account) : ($account ?? $documented ?? self::FALLBACK);

        return [
            'setting_maximum' => $maximum,
            'documented_maximum' => $documented,
            'account_maximum' => $account,
        ];
    }

    /**
     * @param  array<string,mixed>  $model
     * @param  array<string,mixed>  $discovered
     * @param  array<string,mixed>  $approved
     */
    public static function validate(string $provider, array $model, array $discovered, int $index, array $approved = []): void
    {
        $capability = self::capability($provider, $model['id'], $discovered, $approved);
        if ($model['context_tokens'] <= $capability['setting_maximum']) {
            return;
        }
        $reason = $capability['documented_maximum'] === null && $capability['account_maximum'] === null
            ? 'context_capability_unverified_discover_exact_model'
            : 'context_exceeds_verified_limit:'.$capability['setting_maximum'];
        throw ValidationException::withMessages(["models.$index.context_tokens" => $reason]);
    }
}
