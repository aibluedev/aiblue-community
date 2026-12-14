<?php

namespace App\Platform\AI;

use Illuminate\Validation\ValidationException;

/** Endpoint-specific reviewed output capabilities, separate from saved administrator policy. */
final class OutputLimits
{
    public const DEFAULT_RESPONSE = 2048;

    /** @param array<string,mixed> $discovered
     * @param array<string,mixed> $approved
     * @return array<string,mixed> */
    public static function capability(string $provider, string $model, array $discovered = [], array $approved = []): array
    {
        $documented = match (true) {
            $provider === 'openai' && in_array($model, OfficialModels::IDS, true) => 128000,
            $provider === 'anthropic' && in_array($model, ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-1'], true) => 128000,
            $provider === 'gemini' && isset(ProviderCatalog::reviewed('gemini')[$model]) => 65536,
            default => $approved['output_limit'] ?? null,
        };
        $account = $discovered['output_limit'] ?? null;
        if (! is_int($account) || $account < 16 || $account > 2000000) {
            $account = null;
        }
        $maximum = $documented !== null && $account !== null ? min($documented, $account) : ($account ?? $documented);
        // Synchronous GenerateContent is not the background/long-decode endpoint.
        if ($provider === 'gemini' && $maximum !== null) {
            $maximum = min($maximum, 65536);
        }
        $reviewedSetting = $provider === 'xai' && in_array($model, ['grok-4.7', 'grok-4.6', 'grok-4.5'], true) ? 128000 : null;

        return ['default_response_tokens' => self::DEFAULT_RESPONSE, 'verified_maximum' => $maximum, 'documented_maximum' => $documented, 'account_maximum' => $account, 'reviewed_setting_ceiling' => $reviewedSetting, 'reasoning_included' => $provider !== 'xai', 'verified_on' => '2026-10-26', 'endpoint' => match ($provider) {
            'anthropic' => 'Messages/2026-10-21','gemini' => 'GenerateContent/v1beta',default => 'Responses/v1'
        }];
    }

    /**
     * @param  array<string,mixed>  $model
     * @param  array<string,mixed>  $discovered
     * @param  array<string,mixed>  $approved
     */
    public static function validate(string $provider, array $model, array $discovered, int $index, array $approved = []): void
    {
        $c = self::capability($provider, $model['id'], $discovered, $approved);
        $ceiling = $c['verified_maximum'] ?? $c['reviewed_setting_ceiling'];
        if ($ceiling === null && $model['max_output_tokens'] > self::DEFAULT_RESPONSE) {
            throw ValidationException::withMessages(["models.$index.max_output_tokens" => 'output_capability_unverified_discover_exact_model']);
        }
        if ($ceiling !== null && $model['max_output_tokens'] > $ceiling) {
            throw ValidationException::withMessages(["models.$index.max_output_tokens" => ($c['verified_maximum'] !== null ? "output_exceeds_verified_limit:$ceiling" : "output_exceeds_reviewed_setting:$ceiling")]);
        }
        if ($model['max_output_tokens'] >= $model['context_tokens']) {
            throw ValidationException::withMessages(["models.$index.max_output_tokens" => 'response_limit_exceeds_configured_context']);
        }
    }

    /**
     * @param  array<string,mixed>  $model
     * @param  array<string,mixed>  $configuration
     */
    public static function effective(array $model, string $provider, array $configuration, ?int $override): int
    {
        $project = $configuration['response_tokens'][$provider.':'.$model['id']] ?? $model['max_output_tokens'];
        abort_unless(is_int($project) && $project >= 16 && $project <= $model['max_output_tokens'], 422, 'project_response_limit_exceeds_administrator_policy');
        $effective = $override ?? $project;
        abort_unless($effective >= 16 && $effective <= $project, 422, 'chat_response_limit_exceeds_administrator_policy');

        return $effective;
    }
}
