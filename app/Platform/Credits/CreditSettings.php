<?php

namespace App\Platform\Credits;

use App\Platform\AI\Operator;
use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CreditSettings
{
    public const COMPONENTS = ['input', 'cached_input', 'cache_write_5m', 'cache_write_1h', 'cache_write_unknown', 'output', 'web_search_call', 'x_posts_fetched', 'x_users_fetched', 'audio_second'];

    public const EXCLUDED = ['infrastructure', 'taxes', 'payment_fees', 'storage', 'native_search_fees', 'unreported_modalities', 'support'];

    /**
     * @return array<string,mixed> */
    public function rate(string $id): array
    {
        $r = DB::table('credit_rate_cards')->where('id', $id)->firstOrFail();

        return [...(array) $r, 'prices' => Scope::decode($r->prices), 'response_models' => Scope::decode($r->response_models)];
    }

    /** Read-only identities for an authorized model-review caller; publication stays in publishRate.
     * @return list<string> */
    public function currentModelRateIds(string $provider, string $api, string $model): array
    {
        abort_unless(in_array($api, UsageNormalizer::APIS[$provider] ?? [], true), 422, 'credit_api_provider_mismatch');

        return array_values(DB::table('credit_rate_cards')->where('provider', $provider)->where('api', $api)->where('model', $model)
            ->where('effective_from', '<=', now()->toIso8601String())->where('effective_until', '>', now()->toIso8601String())
            ->orderByDesc('effective_from')->orderByDesc('version')->limit(20)->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    /** Same effective-version precedence as freeze, without requiring or changing a BYOK policy. */
    public function latestModelRateId(string $provider, string $api, string $model, string $currency): ?string
    {
        abort_unless(in_array($api, UsageNormalizer::APIS[$provider] ?? [], true), 422, 'credit_api_provider_mismatch');

        return DB::table('credit_rate_cards')->where('provider', $provider)->where('api', $api)->where('model', $model)->where('currency', $currency)
            ->where('effective_from', '<=', now()->toIso8601String())->orderByDesc('effective_from')->orderByDesc('version')->value('id');
    }

    /**
     * @return array<string,mixed> */
    public function policy(string $id): array
    {
        $r = DB::table('credit_pricing_policies')->where('id', $id)->firstOrFail();

        return [...(array) $r, 'credit_value_nanos' => (string) $r->credit_value_nanos, 'excluded_costs' => Scope::decode($r->excluded_costs)];
    }

    /**
     * @return array<string,mixed> */
    public function catalog(): array
    {
        AuthenticationSettings::authorize();

        return ['rates' => DB::table('credit_rate_cards')->orderByDesc('created_at')->limit(100)->pluck('id')->map(fn ($id) => $this->rate($id))->all(), 'policies' => DB::table('credit_pricing_policies')->orderByDesc('created_at')->limit(100)->pluck('id')->map(fn ($id) => $this->policy($id))->all(), 'components' => self::COMPONENTS, 'excluded_costs' => self::EXCLUDED, 'apis' => UsageNormalizer::APIS];
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:string,1:string} */
    private function dates(array $data): array
    {
        Validator::make($data, ['effective_from' => ['required', 'date'], 'effective_until' => ['required', 'date', 'after:effective_from']])->validate();

        return [CarbonImmutable::parse($data['effective_from'])->utc()->toIso8601String(), CarbonImmutable::parse($data['effective_until'])->utc()->toIso8601String()];
    }

    /**
     * @param array<string,mixed> $data */
    public function publishRate(array $data): string
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['previous_id' => ['nullable', 'uuid'], 'provider' => ['required', 'in:openai,anthropic,gemini,xai'], 'api' => ['required', 'string', 'max:80'], 'model' => ['required', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,159}\z/'], 'currency' => ['required', 'regex:/\A[A-Z]{3}\z/'], 'input_ceiling' => ['required', 'integer', 'between:1,100000000'], 'service_tier' => ['required', 'in:standard,default,priority,flex,auto'], 'synthetic' => ['required', 'boolean'], 'source_reference' => ['required', 'string', 'max:500'], 'response_models' => ['sometimes', 'array', 'max:20'], 'response_models.*' => ['string', 'max:160'], 'prices' => ['required', 'array:'.implode(',', self::COMPONENTS)]])->validate();
        abort_unless(in_array($d['api'], UsageNormalizer::APIS[$d['provider']], true), 422, 'credit_api_provider_mismatch');
        $prices = [];
        foreach (self::COMPONENTS as $key) {
            $prices[$key] = isset($d['prices'][$key]) && $d['prices'][$key] !== '' ? Decimal::nanos($d['prices'][$key]) : null;
        }
        [$from,$until] = $this->dates($data);
        if (! $d['synthetic']) {
            $host = parse_url($d['source_reference'], PHP_URL_HOST);
            abort_unless(is_string($host) && in_array($host, ['developers.openai.com', 'platform.openai.com', 'platform.claude.com', 'docs.anthropic.com', 'ai.google.dev', 'docs.x.ai'], true) && str_starts_with($d['source_reference'], 'https://'), 422, 'credit_rate_official_reference_required');
        }

        return DB::transaction(function () use ($d, $prices, $from, $until) {
            DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $old = ! empty($d['previous_id']) ? DB::table('credit_rate_cards')->where('id', $d['previous_id'])->firstOrFail() : null;
            if ($old) {
                abort_unless(DB::table('credit_rate_cards')->where('family_id', $old->family_id)->max('version') === $old->version, 409, 'credit_version_conflict');
                foreach (['provider', 'api', 'model', 'currency'] as $field) {
                    abort_unless($d[$field] === $old->$field, 422, 'credit_rate_identity_immutable');
                }
                abort_unless(CarbonImmutable::parse($from)->greaterThanOrEqualTo($old->effective_from), 422, 'credit_effective_date_precedes_previous_version');
            } else {
                $overlap = DB::table('credit_rate_cards')->where('provider', $d['provider'])->where('api', $d['api'])->where('model', $d['model'])->where('currency', $d['currency'])->where('effective_from', '<', $until)->where('effective_until', '>', $from)->exists();
                abort_if($overlap, 422, 'credit_rate_overlaps_existing_family');
            }
            $id = (string) Str::uuid();
            DB::table('credit_rate_cards')->insert(['id' => $id, 'family_id' => $old->family_id ?? $id, 'version' => ($old->version ?? 0) + 1, ...array_intersect_key($d, array_flip(['provider', 'api', 'model', 'currency', 'input_ceiling', 'service_tier', 'synthetic', 'source_reference'])), 'effective_from' => $from, 'effective_until' => $until, 'prices' => Scope::json($prices), 'response_models' => Scope::json(($d['response_models'] ?? []) ?: [$d['model']]), 'created_by' => auth()->id(), 'created_at' => now()]);
            ManagementEvents::record('credit.rate_published', null, ['rate_id' => $id]);

            return $id;
        });
    }

    /**
     * @param array<string,mixed> $data */
    public function publishPolicy(array $data): string
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['previous_id' => ['nullable', 'uuid'], 'name' => ['required', 'string', 'max:100'], 'kind' => ['required', 'in:byok,licensed_hosted,custom_hosted'], 'debit_enabled' => ['required', 'boolean'], 'authorized' => ['required', 'accepted'], 'currency' => ['required', 'regex:/\A[A-Z]{3}\z/'], 'markup_bps' => ['sometimes', 'integer', 'between:0,1000000'], 'rounding' => ['required', 'in:ceil,half_up'], 'credit_value' => ['required', 'string'], 'max_credits_per_attempt' => ['required', 'integer', 'between:1,1000000000000'], 'account_scope' => ['required', 'in:installation,tenant,workspace'], 'waive_free' => ['required', 'boolean'], 'excluded_costs' => ['present', 'array', 'max:7'], 'excluded_costs.*' => ['in:'.implode(',', self::EXCLUDED)], 'override_reason' => ['nullable', 'string', 'min:8', 'max:500'], 'license_reference' => ['nullable', 'string', 'max:240']])->validate();
        $d['markup_bps'] = (int) ($d['markup_bps'] ?? 30000);
        if ($d['kind'] === 'licensed_hosted' && ($d['markup_bps'] < 30000 || empty($d['license_reference']))) {
            throw ValidationException::withMessages(['markup_bps' => 'Licensed hosted pricing requires at least 300% markup and an operator license reference.']);
        }
        if ($d['kind'] !== 'licensed_hosted' && $d['markup_bps'] < 30000 && empty($d['override_reason'])) {
            throw ValidationException::withMessages(['override_reason' => 'Explain the explicit pricing override below the 300% default.']);
        }
        if ($d['kind'] !== 'byok' && ! $d['debit_enabled']) {
            throw ValidationException::withMessages(['debit_enabled' => 'Hosted pricing requires explicit credit debit authorization.']);
        }
        $value = Decimal::nanos($d['credit_value']);
        abort_unless(bccomp($value, '0', 0) > 0, 422, 'credit_unit_value_required');
        [$from,$until] = $this->dates($data);

        return DB::transaction(function () use ($d, $value, $from, $until) {
            DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $old = ! empty($d['previous_id']) ? DB::table('credit_pricing_policies')->where('id', $d['previous_id'])->firstOrFail() : null;
            if ($old) {
                abort_unless(DB::table('credit_pricing_policies')->where('family_id', $old->family_id)->max('version') === $old->version, 409, 'credit_version_conflict');
            }
            $id = (string) Str::uuid();
            DB::table('credit_pricing_policies')->insert(['id' => $id, 'family_id' => $old->family_id ?? $id, 'version' => ($old->version ?? 0) + 1, ...array_intersect_key($d, array_flip(['name', 'kind', 'debit_enabled', 'currency', 'markup_bps', 'rounding', 'max_credits_per_attempt', 'account_scope', 'waive_free', 'override_reason', 'license_reference'])), 'credit_value_nanos' => $value, 'excluded_costs' => Scope::json($d['excluded_costs']), 'effective_from' => $from, 'effective_until' => $until, 'created_by' => auth()->id(), 'created_at' => now()]);
            ManagementEvents::record('credit.policy_published', null, ['policy_id' => $id]);

            return $id;
        });
    }

    public function bind(string $w, ?string $policy, int $version): void
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        DB::transaction(function () use ($w, $policy, $version) {
            DB::table('workspaces')->where('tenant_id', app(TenantContext::class)->tenantId())->where('id', $w)->lockForUpdate()->firstOrFail();
            $q = app(Scope::class)->table('credit_policy_bindings', $w);
            $old = $q->first();
            abort_unless(($old->version ?? 0) === $version, 409, 'credit_version_conflict');
            if ($policy !== null) {
                $this->policy($policy);
            }
            if ($old) {
                $q->update(['policy_id' => $policy, 'version' => $version + 1, 'updated_at' => now()]);
            } else {
                app(Scope::class)->insert('credit_policy_bindings', $w, ['policy_id' => $policy]);
            }
            ManagementEvents::record('credit.policy_bound', null, ['policy_id' => $policy, 'version' => $version + 1], app(TenantContext::class)->tenantId(), $w);
        });
    }

    /** One local lookup per execution; subsequent steps use this immutable selection.
     *
     * @return array<string,mixed> */
    public function freeze(string $w, string $provider, string $api, string $model, bool $managed = true): array
    {
        $now = now();
        $binding = app(Scope::class)->table('credit_policy_bindings', $w)->first();
        $out = ['schema_version' => 1, 'provider' => $provider, 'api' => $api, 'model' => $model, 'policy' => null, 'rate' => null, 'debit_enabled' => false, 'status' => 'unconfigured_byok', 'frozen_at' => $now->toIso8601String()];
        if (! $binding?->policy_id) {
            return $out;
        }
        $policy = $this->policy($binding->policy_id);
        if (! $managed && $policy['kind'] === 'licensed_hosted') {
            return $out;
        }
        $out['policy'] = $policy;
        $out['debit_enabled'] = (bool) $policy['debit_enabled'];
        $valid = $now->greaterThanOrEqualTo($policy['effective_from']) && $now->lessThan($policy['effective_until']);
        if (! $valid && $out['debit_enabled']) {
            abort(422, 'credit_policy_not_effective');
        }
        // Keep the offset when binding the instant to PostgreSQL's timestamp with time zone.
        $r = DB::table('credit_rate_cards')->where('provider', $provider)->where('api', $api)->where('model', $model)->where('currency', $policy['currency'])->where('effective_from', '<=', $now->toIso8601String())->orderByDesc('effective_from')->orderByDesc('version')->first();
        if ($r && $now->lessThan($r->effective_until) && $valid) {
            $rate = $this->rate($r->id);
            if ($rate['synthetic'] && ! app()->environment('testing')) {
                if ($out['debit_enabled']) {
                    abort(422, 'credit_synthetic_rate_not_for_live_execution');
                }
            } else {
                $out['rate'] = $rate;
                $out['status'] = 'frozen';
            }
        }
        if (! $out['rate'] && $out['debit_enabled']) {
            abort(422, 'credit_rate_missing_or_stale');
        }

        return $out;
    }
}
