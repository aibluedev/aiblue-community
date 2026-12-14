<?php

namespace App\Platform\AI;

use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\Decimal;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/** Explicit reviews for discovered text models; never a provider adapter or an execution grant. */
final class ModelApproval
{
    public const SCHEMA = 'aiblue.model-approval.v1';

    private const HOSTS = [
        'openai' => ['developers.openai.com', 'platform.openai.com'],
        'anthropic' => ['platform.claude.com', 'docs.anthropic.com'],
        'gemini' => ['ai.google.dev'],
        'xai' => ['docs.x.ai'],
    ];

    public static function protocol(string $provider): string
    {
        ProviderCatalog::validate($provider);

        return match ($provider) {
            'anthropic' => 'Messages/2026-10-21', 'gemini' => 'GenerateContent/v1beta', default => 'Responses/v1',
        };
    }

    /** @param array<string,mixed> $data
     * @param array<string,mixed> $discovery
     * @return array<string,mixed> */
    public static function validate(string $provider, array $data, array $discovery): array
    {
        $d = Validator::make($data, [
            'model' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,99}\z/'],
            'protocol' => ['required', 'string', 'max:80'],
            'context_limit' => ['required', 'integer', 'between:1024,2000000'],
            'output_limit' => ['required', 'integer', 'between:16,2000000', 'lt:context_limit'],
            'tools' => ['required', 'boolean'], 'web_search' => ['required', 'boolean'],
            'source_reference' => ['required', 'url:https', 'max:500'], 'source_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'rate_id' => ['required', 'uuid'], 'confirmed' => ['required', 'accepted'],
        ])->validate();
        abort_unless(array_diff(array_keys($data), array_keys($d)) === [], 422, 'unknown_model_approval_field');
        abort_unless($d['protocol'] === self::protocol($provider), 422, 'model_adapter_protocol_not_supported');
        abort_unless(! $d['tools'] && ! $d['web_search'], 422, 'model_capability_requires_adapter_review');
        // GenerateContent embeds the exact ID into a fixed URL path; never accept paths or actions.
        abort_if($provider === 'gemini' && ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/', $d['model']), 422, 'model_id_not_safe_for_adapter');
        abort_if($provider === 'gemini' && $d['output_limit'] > 65536, 422, 'model_output_exceeds_adapter_limit');
        $url = parse_url($d['source_reference']);
        abort_unless(in_array($url['host'] ?? null, self::HOSTS[$provider], true) && ! isset($url['user']) && ! isset($url['pass']), 422, 'model_official_source_required');
        abort_unless(($discovery['registry']['status'] ?? null) === 'current'
            && in_array($d['model'], $discovery['available_models'] ?? [], true), 422, 'model_current_discovery_required');
        $observed = $discovery['model_limits'][$d['model']] ?? [];
        foreach (['context_limit', 'output_limit'] as $limit) {
            abort_if(is_int($observed[$limit] ?? null) && $d[$limit] > $observed[$limit], 422, 'model_limit_exceeds_discovered_capacity');
        }

        return ['model' => $d['model'], 'protocol' => $d['protocol'],
            'limits' => ['context_limit' => (int) $d['context_limit'], 'output_limit' => (int) $d['output_limit']],
            'capabilities' => ['text' => true, 'streaming' => true, 'tools' => false, 'web_search' => false, 'reasoning' => 'omitted'],
            'source' => ['reference' => $d['source_reference'], 'date' => $d['source_date']], 'rate_id' => $d['rate_id']];
    }

    /** Existing immutable rate cards own price publication and versions.
     * @return array<string,mixed> */
    public static function currentRate(string $provider, string $model, string $id): array
    {
        $rate = app(CreditSettings::class)->rate($id);
        abort_unless($rate['provider'] === $provider && $rate['model'] === $model && $rate['api'] === UsageNormalizer::api($provider), 422, 'model_rate_identity_mismatch');
        abort_unless(now()->greaterThanOrEqualTo(CarbonImmutable::parse($rate['effective_from']))
            && now()->lessThan(CarbonImmutable::parse($rate['effective_until'])), 422, 'model_rate_not_effective');
        abort_if($rate['synthetic'] && ! app()->environment('testing'), 422, 'model_synthetic_rate_not_for_live_execution');
        foreach (['input', 'cached_input', 'output'] as $part) {
            abort_unless(isset($rate['prices'][$part]), 422, 'model_rate_components_missing');
        }
        abort_unless(in_array($model, $rate['response_models'], true), 422, 'model_rate_response_identity_missing');
        $latest = app(CreditSettings::class)->latestModelRateId($provider, $rate['api'], $model, $rate['currency']);
        abort_unless($latest === $id, 422, 'model_rate_review_required');

        return $rate;
    }

    /** @param array<string,mixed> $rate
     * @return array<string,mixed> */
    public static function priceIdentity(array $rate): array
    {
        $identity = array_intersect_key($rate, array_flip(['id', 'family_id', 'version', 'provider', 'api', 'model', 'currency', 'input_ceiling', 'service_tier', 'synthetic', 'source_reference', 'effective_from', 'effective_until', 'prices', 'response_models']));

        return ['id' => $rate['id'], 'family_id' => $rate['family_id'], 'version' => $rate['version'], 'currency' => $rate['currency'],
            'api' => $rate['api'], 'units' => 'per_million_tokens', 'sha256' => self::digest($identity)];
    }

    /** @param array<string,mixed> $record
     * @return array<string,mixed> */
    public static function assertCurrent(string $workspace, string $provider, string $model, array $record): array
    {
        $revision = $record['revision'] ?? '';
        $body = $record;
        unset($body['revision']);
        abort_unless(is_string($revision) && strlen($revision) === 64 && isset($record['schema'], $record['workspace'], $record['provider'], $record['model'], $record['protocol'], $record['pricing']['id'])
            && $record['schema'] === self::SCHEMA && ($record['tenant'] ?? null) === app(TenantContext::class)->tenantId() && $record['workspace'] === $workspace && $record['provider'] === $provider
            && $record['model'] === $model && $record['protocol'] === self::protocol($provider)
            && hash_equals($revision, self::digest($body)), 422, 'model_approval_integrity_failed');
        $rate = self::currentRate($provider, $model, $record['pricing']['id']);
        abort_unless(hash_equals(self::digest(self::priceIdentity($rate)), self::digest($record['pricing'])), 422, 'model_rate_review_required');
        // Optional BYOK accounting stays optional. When a policy selects a rate, it must be this reviewed rate.
        $funding = app(CreditSettings::class)->freeze($workspace, $provider, UsageNormalizer::api($provider), $model, false);
        abort_if($funding['rate'] !== null && $funding['rate']['id'] !== $rate['id'], 422, 'model_rate_review_required');

        return ['revision' => $revision, 'version' => $record['version'], 'protocol' => $record['protocol'], 'pricing' => $record['pricing']];
    }

    /** @param array<string,mixed> $record
     * @return array<string,mixed> */
    public static function suggestion(array $record): array
    {
        $context = min(16000, $record['limits']['context_limit']);

        return ['id' => $record['model'], 'tools' => false, 'web_search' => false, 'context_tokens' => $context,
            'max_output_tokens' => min(2048, $record['limits']['output_limit'], $context - 1),
            'documentation' => $record['source']['reference'], 'lifecycle' => 'operator_reviewed', 'approval_revision' => $record['revision']];
    }

    /** JSONB key ordering must not change a reviewed revision or a frozen price identity.
     * @param array<string,mixed> $value */
    public static function digest(array $value): string
    {
        $canonical = function (array $items) use (&$canonical): array {
            if (! array_is_list($items)) {
                ksort($items);
            }
            foreach ($items as $key => $item) {
                if (is_array($item)) {
                    $items[$key] = $canonical($item);
                }
            }

            return $items;
        };

        return hash('sha256', Scope::json($canonical($value)));
    }

    /** @param array<string,mixed> $rate
     * @return array<string,mixed> */
    public static function priceOption(array $rate): array
    {
        return ['id' => $rate['id'], 'version' => $rate['version'], 'currency' => $rate['currency'], 'units' => 'per_million_tokens',
            'effective_from' => $rate['effective_from'], 'effective_until' => $rate['effective_until'], 'source_reference' => $rate['source_reference'],
            'prices' => array_map(fn ($price) => Decimal::money($price), array_intersect_key($rate['prices'], array_flip(['input', 'cached_input', 'output'])))];
    }
}
