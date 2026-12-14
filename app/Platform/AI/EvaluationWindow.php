<?php

namespace App\Platform\AI;

/** Frozen transport, run and lease deadlines. */
final class EvaluationWindow
{
    public const QUEUED_JOB_TIMEOUT = 960;

    public const QUEUE_VISIBILITY = 1020;

    /** @return array<string,int> */
    private static function standard(): array
    {
        return ['version' => 2, 'provider_seconds' => 900, 'read_seconds' => 60, 'run_seconds' => 930, 'lease_seconds' => 990];
    }

    /** @param array<string,int> $policy */
    public static function usesQueue(array $policy): bool
    {
        return $policy === self::defaults() || $policy === self::standard();
    }

    /** @return array<string,int> */
    private static function defaults(): array
    {
        return ['version' => 1, 'provider_seconds' => 180, 'read_seconds' => 60, 'run_seconds' => 210, 'lease_seconds' => 300];
    }

    /** @return array<string,int> */
    public static function freeze(string $provider, string $model): array
    {
        if ($provider === 'xai' && $model === 'grok-4.7') {
            $seconds = config('ai.xai_evaluation_transport_seconds', 180);
            abort_unless(in_array($seconds, [180, '180', 900, '900'], true), 422, 'evaluation_transport_configuration_invalid');
            if ((int) $seconds === 900) {
                return self::restore(['version' => 1, 'provider_seconds' => 900, 'read_seconds' => 900, 'run_seconds' => 930, 'lease_seconds' => 990], $provider, $model);
            }
        }

        $queue = config('queue.connections.'.config('queue.default'), []);
        if (($queue['driver'] ?? null) === 'sync'
            || (int) ($queue['retry_after'] ?? 0) > self::standard()['lease_seconds']) {
            return self::standard();
        }

        return self::defaults();
    }

    /** Old snapshots retain their old deadlines, independently of new configuration.
     * @param array<string,mixed>|null $policy
     * @return array<string,int> */
    public static function restore(?array $policy, string $provider, string $model): array
    {
        if ($policy === null || $policy === self::defaults()) {
            return self::defaults();
        }
        if (in_array($provider, ProviderCatalog::PROVIDERS, true) && $policy === self::standard()) {
            return $policy;
        }
        $extended = ['version' => 1, 'provider_seconds' => 900, 'read_seconds' => 900, 'run_seconds' => 930, 'lease_seconds' => 990];
        abort_unless($policy === $extended && $provider === 'xai' && $model === 'grok-4.7', 422, 'evaluation_transport_policy_invalid');
        abort_unless(PHP_SAPI === 'cli' && app()->environment(['testing', 'staging']) && str_starts_with((string) config('ai.installation_id'), 'aiblue-core-evaluation-') && getenv('AIBLUE_ISOLATED_GROK_WINDOW') === 'prepared-no-automatic-retry', 422, 'isolated_evaluation_transport_required');

        return $extended;
    }
}
