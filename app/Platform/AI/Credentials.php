<?php

namespace App\Platform\AI;

use App\Contracts\HostedGatewayPolicy;
use App\Jobs\SyncModelCatalog;
use App\Models\User;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Credentials
{
    public function __construct(private Scope $scope) {}

    private function rows(string $w, string $provider, bool $managed = false): Builder
    {
        $rows = $this->scope->table('ai_credentials', $w)->where('provider', $provider);
        // The custody column belongs to the optional Hosted migration, not the Community schema.
        if (app()->bound(HostedGatewayPolicy::class)) {
            $rows->where('managed_gateway', $managed);
        } else {
            abort_if($managed, 403, 'hosted_api_grant_required');
        }

        return $rows;
    }

    /** @param array<int, array<string, mixed>> $models */
    public function write(string $w, #[\SensitiveParameter] string $key, array $models, bool $spending, ?string $default = null, string $provider = 'openai', ?int $tokenLimit = null): void
    {
        Operator::authorize();
        $this->assertWorkspaceCredentialMutable($w, $provider);
        $this->store($w, $key, $models, $spending, $default, $provider, $tokenLimit);
    }

    /**
     * A protected host command. The installed gateway policy verifies custody and authority.
     *
     * @param  array<int, array<string, mixed>>  $models
     */
    public function writeManaged(string $w, #[\SensitiveParameter] string $key, array $models, string $provider): string
    {
        abort_unless(app()->bound(HostedGatewayPolicy::class), 403);
        app(HostedGatewayPolicy::class)->assertManagedWrite($w, $provider, hash('sha256', trim($key)));
        $this->store($w, $key, $models, true, null, $provider, null, managed: true);
        $this->rows($w, $provider, true)->update(['verified_at' => now()]);

        return $this->rows($w, $provider, true)->value('fingerprint');
    }

    /**
     * @param  array<int, array<string, mixed>>  $models
     */
    private function store(string $w, #[\SensitiveParameter] string $key, array $models, bool $spending, ?string $default, string $provider, ?int $tokenLimit, bool $managed = false): void
    {
        ProviderCatalog::validate($provider);
        $key = trim($key);
        // Provider credentials are opaque, including current Google auth-key encodings.
        // Enforce bounded single-header transport safety; discovery decides provider validity.
        abort_unless(strlen($key) >= 10 && strlen($key) <= 4096 && preg_match('/\A[\x21-\x7E]+\z/', $key) === 1, 422, 'provider_key_transport_format_invalid');
        $row = $this->rows($w, $provider, $managed)->lockForUpdate()->first();
        $discovery = $row?->discovery ? Scope::decode($row->discovery) : [];
        $models = $this->normalize($models, $provider, $row?->discovery);
        $this->assertReviewedCapabilities($models, $provider, $discovery);
        abort_if(! $managed && ($row->managed_gateway ?? false), 403, 'hosted_provider_managed');
        $data = ['secret' => Crypt::encryptString($key), 'fingerprint' => substr(hash('sha256', $key), 0, 16), 'models' => Scope::json($models), 'default_model' => $this->defaultModel($models, $default ?? $row?->default_model, $provider), 'verified_at' => null, 'discovery' => empty($discovery['approvals']) ? null : Scope::json(['approvals' => $discovery['approvals']]), 'generation_verified_at' => null, 'generation_model' => null, 'generation_status' => null, 'spending_enabled' => $spending && count($models) > 0, 'updated_at' => now()];
        if ($managed) {
            $data['managed_gateway'] = true;
        }
        if ($tokenLimit !== null) {
            $data['token_limit'] = $this->limit($tokenLimit, $row);
        }
        if ($row) {
            $this->scope->table('ai_credentials', $w)->where('id', $row->id)->update($data);
        } else {
            $this->scope->insert('ai_credentials', $w, ['provider' => $provider, ...$data]);
        }
    }

    /** @param array<int, array<string, mixed>> $models */
    public function configureModels(string $w, array $models, bool $spending, ?string $default = null, string $provider = 'openai', ?int $tokenLimit = null, ?string $expectedVersion = null): void
    {
        Operator::authorize();
        $this->assertWorkspaceCredentialMutable($w, $provider);
        ProviderCatalog::validate($provider);
        abort_unless(count($models) > 0, 422, 'model_required');
        $row = $this->rows($w, $provider)->lockForUpdate()->firstOrFail();
        $discovery = $row->discovery ? Scope::decode($row->discovery) : [];
        $models = $this->normalize($models, $provider, $row->discovery);
        $this->assertReviewedCapabilities($models, $provider, $discovery);
        if ($spending) {
            foreach ($models as $model) {
                if (isset($discovery['approvals'][$model['id']])) {
                    ModelApproval::assertCurrent($w, $provider, $model['id'], $discovery['approvals'][$model['id']]);
                }
            }
        }
        abort_if($row->managed_gateway ?? false, 403, 'hosted_provider_managed');
        abort_unless($expectedVersion === null || hash_equals($this->metadata($w, $provider)['configuration_version'], $expectedVersion), 409, 'provider_configuration_changed_reload');
        $this->scope->table('ai_credentials', $w)->where('id', $row->id)->update(['token_limit' => $this->limit($tokenLimit ?? $row->token_limit, $row), 'models' => Scope::json($models), 'default_model' => $this->defaultModel($models, $default ?? $row->default_model, $provider), 'spending_enabled' => $spending, 'verified_at' => null, 'generation_verified_at' => null, 'generation_model' => null, 'generation_status' => null, 'updated_at' => now()]);
    }

    /** Reviewed metadata is separate from account availability and from configured execution policy.
     * @param array<string,mixed> $discovery
     * @return array<string,array<string,mixed>> */
    private function reviewed(string $provider, array $discovery): array
    {
        $reviewed = ProviderCatalog::reviewed($provider);
        foreach ($discovery['approvals'] ?? [] as $id => $record) {
            $reviewed[$id] ??= ModelApproval::suggestion($record);
        }

        return $reviewed;
    }

    /** Preserve the original explicit OpenAI custom-model contract and all reviewed static models.
     * Only the new approved-record path expands non-OpenAI text model eligibility.
     *
     * @param array<int, array<string,mixed>> $models
     * @param array<string,mixed> $discovery */
    private function assertReviewedCapabilities(array $models, string $provider, array $discovery): void
    {
        $reviewed = $this->reviewed($provider, $discovery);
        foreach ($models as $model) {
            if ($provider === 'openai' && ! isset($discovery['approvals'][$model['id']])) {
                continue;
            }
            abort_unless(isset($reviewed[$model['id']]), 422, 'model_capabilities_not_reviewed');
            $capability = $reviewed[$model['id']];
            abort_if(($model['web_search'] && ! $capability['web_search']) || ($model['tools'] && ! $capability['tools']), 422, 'model_capabilities_not_reviewed');
        }
    }

    /** Operator-only local review data. Does not fetch provider metadata or publish prices.
     * @return array<string,mixed> */
    public function reviewOptions(string $w, string $provider, string $model): array
    {
        Operator::authorize();
        $this->assertWorkspaceCredentialMutable($w, $provider);
        ProviderCatalog::validate($provider);
        $row = $this->rows($w, $provider)->firstOrFail();
        abort_if($row->managed_gateway ?? false, 403, 'hosted_provider_managed');
        $discovery = $row->discovery ? Scope::decode($row->discovery) : [];
        abort_unless(($discovery['registry']['status'] ?? null) === 'current' && in_array($model, $discovery['available_models'] ?? [], true), 422, 'model_current_discovery_required');
        abort_if(isset(ProviderCatalog::reviewed($provider)[$model]), 422, 'model_already_configured_or_reviewed');
        abort_if(in_array($model, array_column(Scope::decode($row->models), 'id'), true)
            && (! isset($discovery['approvals'][$model]) || $row->spending_enabled), 422, 'model_disable_before_metadata_review');
        $rates = [];
        foreach (app(CreditSettings::class)->currentModelRateIds($provider, UsageNormalizer::api($provider), $model) as $id) {
            try {
                $rates[] = ModelApproval::priceOption(ModelApproval::currentRate($provider, $model, $id));
            } catch (HttpExceptionInterface|RecordNotFoundException) {
                // Invalid or superseded prices are never presented as a free or compatible offer.
            }
        }

        return ['provider' => $provider, 'model' => $model, 'protocol' => ModelApproval::protocol($provider),
            'limits' => $discovery['model_limits'][$model] ?? [], 'previous' => isset($discovery['approvals'][$model])
                ? array_intersect_key($discovery['approvals'][$model], array_flip(['limits', 'source'])) : null,
            'rates' => $rates, 'configuration_version' => $this->metadata($w, $provider)['configuration_version']];
    }

    /** Explicit review only: leaves enabled models/default/spending/limits/budgets unchanged.
     * @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function approveModel(string $w, string $provider, array $data, string $expectedVersion): array
    {
        Operator::authorize();
        $this->assertWorkspaceCredentialMutable($w, $provider);
        ProviderCatalog::validate($provider);

        return DB::transaction(function () use ($w, $provider, $data, $expectedVersion) {
            $row = $this->rows($w, $provider)->lockForUpdate()->firstOrFail();
            abort_if($row->managed_gateway ?? false, 403, 'hosted_provider_managed');
            abort_unless(hash_equals($this->metadata($w, $provider)['configuration_version'], $expectedVersion), 409, 'provider_configuration_changed_reload');
            $discovery = $row->discovery ? Scope::decode($row->discovery) : [];
            $approved = ModelApproval::validate($provider, $data, $discovery);
            $id = $approved['model'];
            abort_if(isset(ProviderCatalog::reviewed($provider)[$id]), 422, 'model_already_configured_or_reviewed');
            abort_if(in_array($id, array_column(Scope::decode($row->models), 'id'), true)
                && (! isset($discovery['approvals'][$id]) || $row->spending_enabled), 422, 'model_disable_before_metadata_review');
            abort_unless(isset($discovery['approvals'][$id]) || count($discovery['approvals'] ?? []) < 100, 422, 'model_approval_limit');
            $rate = ModelApproval::currentRate($provider, $id, $approved['rate_id']);
            unset($approved['rate_id']);
            $context = app(TenantContext::class);
            $record = ['schema' => ModelApproval::SCHEMA, 'tenant' => $context->tenantId(), 'workspace' => $w, 'provider' => $provider,
                ...$approved, 'pricing' => ModelApproval::priceIdentity($rate), 'version' => ($discovery['approvals'][$id]['version'] ?? 0) + 1,
                'reviewed_by' => $context->userId(), 'reviewed_at' => now()->toIso8601String(), 'adapter_contract' => 'platform-provider-protocol-fixtures/v1'];
            $record['revision'] = ModelApproval::digest($record);
            $discovery['approvals'][$id] = $record;
            $suggested = array_values(array_filter($this->reviewed($provider, $discovery), fn ($model) => in_array($model['id'], $discovery['available_models'], true) && ($discovery['model_limits'][$model['id']]['web_search_supported'] ?? true) !== false));
            $catalog = ModelDiscovery::reconcile($provider, Scope::decode($row->models), (bool) $row->spending_enabled,
                $discovery['available_models'], $discovery['model_limits'] ?? [], $suggested, true, $discovery, $discovery['at']);
            $this->rows($w, $provider)->where('id', $row->id)->update(['discovery' => Scope::json([...$discovery, ...$catalog]), 'updated_at' => now()]);
            ManagementEvents::record('model.approved', null, ['approval' => $record], $context->tenantId(), $w, 'model-review:'.$record['revision']);

            return $this->metadata($w, $provider);
        });
    }

    private function assertWorkspaceCredentialMutable(string $w, string $provider): void
    {
        if (app()->bound(HostedGatewayPolicy::class)) {
            app(HostedGatewayPolicy::class)->assertWorkspaceCredentialMutable($w, $provider);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $models
     * @return array<int, array<string, mixed>>
     */
    private function normalize(array $models, string $provider, ?string $discovery): array
    {
        Validator::make(['models' => $models], [
            'models' => ['present', 'array', 'max:20'], 'models.*' => ['required', 'array:id,web_search,tools,context_tokens,max_output_tokens'],
            'models.*.id' => ['required', 'string', 'distinct', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'models.*.web_search' => ['required', 'boolean'], 'models.*.tools' => ['required', 'boolean'],
            'models.*.context_tokens' => ['required', 'integer', 'min:1024', 'max:2000000'], 'models.*.max_output_tokens' => ['required', 'integer', 'min:16', 'max:2000000'],
        ])->validate();

        $decoded = $discovery ? Scope::decode($discovery) : [];
        $limits = $decoded['model_limits'] ?? [];
        foreach ($models as $index => $model) {
            ContextLimits::validate($provider, $model, $limits[$model['id']] ?? [], $index, $decoded['approvals'][$model['id']]['limits'] ?? []);
            OutputLimits::validate($provider, $model, $limits[$model['id']] ?? [], $index, $decoded['approvals'][$model['id']]['limits'] ?? []);
        }

        return array_map(fn ($m) => ['id' => (string) $m['id'], 'web_search' => (bool) $m['web_search'], 'tools' => (bool) $m['tools'], 'context_tokens' => (int) $m['context_tokens'], 'max_output_tokens' => (int) $m['max_output_tokens']], $models);
    }

    /** Explicit metadata-only delegation. Never called by login, generation, migration or defaults.
     * @return array<string,mixed> */
    public function configureDiscoverySync(string $w, string $provider, bool $enabled, int $interval, string $expectedVersion, ?string $expectedSyncRevision): array
    {
        Operator::authorize();
        $this->assertWorkspaceCredentialMutable($w, $provider);
        abort_unless(in_array($interval, [3600, 21600, 86400], true), 422, 'catalog_sync_interval_invalid');

        return DB::transaction(function () use ($w, $provider, $enabled, $interval, $expectedVersion, $expectedSyncRevision) {
            $row = $this->rows($w, $provider)->lockForUpdate()->firstOrFail();
            abort_if($row->managed_gateway ?? false, 403, 'hosted_provider_managed');
            $metadata = $this->metadata($w, $provider);
            abort_unless(hash_equals($metadata['configuration_version'], $expectedVersion), 409, 'provider_configuration_changed_reload');
            $discovery = $row->discovery ? Scope::decode($row->discovery) : [];
            // Consent has its own CAS. Model-policy revision intentionally does not include it:
            // a stale tab must not revive a delegation revoked by another operator action.
            $currentSyncRevision = array_key_exists('sync', $discovery) ? ($discovery['sync']['revision'] ?? 'invalid') : null;
            abort_unless($expectedSyncRevision === $currentSyncRevision
                && ($expectedSyncRevision === null || Str::isUuid($expectedSyncRevision)), 409, 'catalog_sync_consent_changed_reload');
            $context = app(TenantContext::class);
            $connection = (string) config('queue.default');
            if ($enabled) {
                $this->assertDiscoverySyncQueue($connection);
            }
            $sync = ['schema' => 'aiblue.model-metadata-sync.v1', 'enabled' => $enabled, 'revision' => (string) Str::uuid(),
                'principal' => $context->userId(), 'tenant' => $context->tenantId(), 'workspace' => $w, 'provider' => $provider,
                'configuration_version' => $metadata['configuration_version'], 'connection' => $connection,
                'interval_seconds' => $interval, 'failures' => 0, 'status' => $enabled ? 'scheduled' : 'disabled',
                'last_attempt_at' => null, 'next_at' => $enabled ? now()->addSeconds(60)->toIso8601String() : null];
            $discovery['sync'] = $sync;
            $this->rows($w, $provider)->where('id', $row->id)->update(['discovery' => Scope::json($discovery), 'updated_at' => now()]);
            ManagementEvents::record('model.metadata-sync.configured', null,
                ['provider' => $provider, 'enabled' => $enabled, 'revision' => $sync['revision'], 'interval_seconds' => $interval],
                $context->tenantId(), $w);
            if ($enabled) {
                $this->scheduleDiscoverySync($sync);
            }

            return $this->metadata($w, $provider);
        });
    }

    /** Worker-only entry: the enclosing job establishes verified TenantContext, never Auth/session.
     * Every due job rechecks the live delegator and exact configuration before touching the key.
     *
     * @return array<string,mixed>|null */
    public function syncDiscovery(string $w, string $provider, string $revision): ?array
    {
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($w);
        $context->authorizeAdmin();
        $user = User::find($context->userId());
        abort_unless($user?->isActive() && $user->is_operator && $user->two_factor_confirmed_at && $user->email_verified_at, 403, 'catalog_sync_delegator_unavailable');
        $this->assertWorkspaceCredentialMutable($w, $provider);
        // This scoped row lock serializes manual refresh, duplicate delivery and opted-in jobs.
        // Existing TenantContext keeps the lock and all state changes in one transaction.
        $row = $this->rows($w, $provider)->lockForUpdate()->firstOrFail();
        abort_if($row->managed_gateway ?? false, 403, 'hosted_provider_managed');
        $discovery = $row->discovery ? Scope::decode($row->discovery) : [];
        $sync = $discovery['sync'] ?? [];
        abort_unless(($sync['schema'] ?? null) === 'aiblue.model-metadata-sync.v1' && ($sync['enabled'] ?? false)
            && ($sync['revision'] ?? null) === $revision && ($sync['principal'] ?? null) === $context->userId()
            && ($sync['tenant'] ?? null) === $context->tenantId() && ($sync['workspace'] ?? null) === $w && ($sync['provider'] ?? null) === $provider,
            403, 'catalog_sync_delegation_revoked');
        if (! hash_equals((string) ($sync['configuration_version'] ?? ''), $this->metadata($w, $provider)['configuration_version'])) {
            $sync['enabled'] = false;
            $sync['status'] = 'configuration_changed';
            $sync['next_at'] = null;
            $this->storeDiscoverySync($w, $provider, $sync);

            return null;
        }
        $this->assertDiscoverySyncQueue($sync['connection']);
        if (CarbonImmutable::parse($sync['next_at'])->isFuture()) {
            return null;
        }
        $result = $this->inspectCatalog($w, $provider, background: true);
        // Re-read only our CAS-written observation; a conflicting transaction aborts before here.
        $sync['failures'] = $result['registry']['status'] === 'current' ? 0 : min(8, (int) $sync['failures'] + 1);
        $sync['status'] = $sync['failures'] === 0 ? 'scheduled' : 'backoff';
        $sync['last_attempt_at'] = now()->toIso8601String();
        $seconds = $sync['failures'] === 0 ? (int) $sync['interval_seconds'] : min(21600, 300 * (2 ** ($sync['failures'] - 1)));
        $sync['next_at'] = now()->addSeconds($seconds + random_int(0, (int) floor($seconds / 10)))->toIso8601String();
        $this->storeDiscoverySync($w, $provider, $sync);
        $this->scheduleDiscoverySync($sync);

        return $result;
    }

    /** @param array<string,mixed> $sync */
    private function storeDiscoverySync(string $w, string $provider, array $sync): void
    {
        $row = $this->rows($w, $provider)->firstOrFail();
        $discovery = $row->discovery ? Scope::decode($row->discovery) : [];
        $discovery['sync'] = $sync;
        $this->rows($w, $provider)->where('id', $row->id)->update(['discovery' => Scope::json($discovery), 'updated_at' => now()]);
    }

    private function assertDiscoverySyncQueue(string $connection): void
    {
        // Delayed durable delivery only. A synchronous/deferred or short-delay transport must
        // never recursively run the schedule, silently discard it, or require new infrastructure.
        abort_unless(in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true),
            422, 'catalog_sync_durable_queue_required');
    }

    /** @param array<string,mixed> $sync */
    private function scheduleDiscoverySync(array $sync): void
    {
        SyncModelCatalog::dispatch($sync['principal'], $sync['tenant'], $sync['workspace'], $sync['provider'], $sync['revision'])
            ->onConnection($sync['connection'])->delay(CarbonImmutable::parse($sync['next_at']))->afterCommit();
    }

    /** @return array<string, mixed> */
    public function metadata(string $w, string $provider = 'openai', bool $managed = false): array
    {
        $c = $this->rows($w, $provider, $managed)->first();
        if (! $managed && ($c->managed_gateway ?? false)) {
            $c = null;
        }

        $models = $c ? Scope::decode($c->models) : [];
        $discovery = $c?->discovery ? Scope::decode($c->discovery) : [];
        $limits = $discovery['model_limits'] ?? [];
        $versionParts = $c ? [$c->models, $c->fingerprint, $c->default_model, $c->spending_enabled, $c->token_limit] : [];
        if (! empty($discovery['approvals'])) {
            $revisions = array_map(fn ($record) => $record['revision'], $discovery['approvals']);
            ksort($revisions);
            $versionParts[] = $revisions;
        }
        $capabilities = [];
        $contextCapabilities = [];
        foreach (array_unique([...array_column($models, 'id'), ...array_keys($this->reviewed($provider, $discovery))]) as $id) {
            $capabilities[$id] = OutputLimits::capability($provider, $id, $limits[$id] ?? [], $discovery['approvals'][$id]['limits'] ?? []);
            $contextCapabilities[$id] = ContextLimits::capability($provider, $id, $limits[$id] ?? [], $discovery['approvals'][$id]['limits'] ?? []);
        }

        return ['metadata_sync_supported' => in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis'], true), 'configuration_version' => $c ? hash('sha256', Scope::json($versionParts)) : null, 'output_capabilities' => $capabilities, 'context_capabilities' => $contextCapabilities, 'provider' => $provider, 'token_limit' => $c->token_limit ?? 1000000, 'budget_used' => $c->budget_used ?? 0, 'budget_reserved' => $c->budget_reserved ?? 0, 'present' => $c !== null, 'default_model' => $c?->default_model, 'fingerprint' => $c?->fingerprint, 'verified_at' => $c?->verified_at, 'spending_enabled' => (bool) $c?->spending_enabled, 'models' => $c ? json_decode($c->models, true, 32, JSON_THROW_ON_ERROR) : [], 'discovery' => $c?->discovery ? Scope::decode($c->discovery) : null, 'suggested_models' => $c?->discovery ? (Scope::decode($c->discovery)['suggested_models'] ?? []) : [], 'generation_verified_at' => $c?->generation_verified_at, 'generation_model' => $c?->generation_model, 'generation_status' => $c?->generation_status ? Scope::decode($c->generation_status) : null];
    }

    public function verify(string $w, string $provider = 'openai'): bool
    {
        return $this->inspect($w, $provider)['verified'];
    }

    /** @return array<string, mixed> */
    public function inspect(string $w, string $provider = 'openai'): array
    {
        Operator::authorize();
        $this->assertWorkspaceCredentialMutable($w, $provider);

        return $this->inspectCatalog($w, $provider);
    }

    /**
     * Same bounded metadata transport/CAS for manual and explicitly delegated refresh.
     *
     * @return array<string, mixed>
     */
    private function inspectCatalog(string $w, string $provider, bool $background = false): array
    {
        // Manual verification relies on the guarded update below while discovery is in flight.
        // The background path already owns its delegation lock in syncDiscovery().
        $row = $this->rows($w, $provider)->firstOrFail();
        abort_if($row->managed_gateway ?? false, 403, 'hosted_provider_managed');
        $ids = [];
        $details = [];
        $completed = false;
        $diagnostic = ['code' => $provider.'_discovery_succeeded', 'category' => 'discovery', 'http_status' => 200];
        try {
            $discovery = ProviderCatalog::discover($provider, Crypt::decryptString($row->secret));
            $ids = $discovery['ids'];
            $details = $discovery['details'];
            $completed = true;
            $ok = count($ids) > 0 && array_diff(array_column(Scope::decode($row->models), 'id'), $ids) === [];
            foreach (Scope::decode($row->models) as $model) {
                $limits = $details[$model['id']] ?? [];
                if (is_int($limits['context_limit'] ?? null) && $model['context_tokens'] > $limits['context_limit']) {
                    $ok = false;
                }
                if (is_int($limits['output_limit'] ?? null) && $model['max_output_tokens'] > $limits['output_limit']) {
                    $ok = false;
                }
                if ($model['web_search'] && ($limits['web_search_supported'] ?? null) === false) {
                    $ok = false;
                }
            }
        } catch (ProviderFailure $failure) {
            $completed = false;
            $ok = false;
            $ids = [];
            $diagnostic = $failure->diagnostic;
        } catch (ConnectionException) {
            $completed = false;
            $ok = false;
            $ids = [];
            $diagnostic = ['code' => $provider.'_transport_failed', 'category' => 'transport', 'http_status' => null];
        } catch (\Throwable) {
            $completed = false;
            $ok = false;
            $ids = [];
            $diagnostic = ['code' => $provider.'_discovery_response_failed', 'category' => 'response', 'http_status' => null];
        }
        sort($ids);
        $reviewed = $this->reviewed($provider, $row->discovery ? Scope::decode($row->discovery) : []);
        $suggested = array_values(array_filter($reviewed, fn ($m) => in_array($m['id'], $ids, true) && ($details[$m['id']]['web_search_supported'] ?? true) !== false));
        if (! $ok && $diagnostic['category'] === 'discovery') {
            $diagnostic = ['code' => $provider.'_model_configuration_failed', 'category' => 'configuration', 'http_status' => 200];
        }
        $at = now()->toIso8601String();
        $catalog = ModelDiscovery::reconcile($provider, Scope::decode($row->models), (bool) $row->spending_enabled,
            $ids, $details, $suggested, $completed, $row->discovery ? Scope::decode($row->discovery) : [], $at);
        $discoveryState = ['at' => $at, 'verified' => $ok, 'diagnostic' => $diagnostic, 'generation_verified' => false, ...$catalog];
        // Compare-and-set prevents discovery from verifying a key/configuration changed while HTTP was in flight.
        $updated = $this->rows($w, $provider)->where('id', $row->id)->where('secret', $row->secret)->where('models', $row->models)->where('default_model', $row->default_model)->where('spending_enabled', $row->spending_enabled)->where('token_limit', $row->token_limit)->where('discovery', $row->discovery)->where('updated_at', $row->updated_at)->update([
            // Optional metadata automation must not revoke existing execution verification.
            // Availability/last-good remain explicit in the advisory registry. Manual Verify is unchanged.
            'verified_at' => $background ? $row->verified_at : ($ok ? now() : null),
            'discovery' => Scope::json($discoveryState),
        ]);
        abort_unless($updated === 1, 409, 'provider_configuration_changed_reconnect');

        return ['verified' => $ok, 'available_models' => $discoveryState['available_models'], 'suggested_models' => $suggested, 'suggested_default' => $row->default_model ?? ($suggested[0]['id'] ?? null), 'diagnostic' => $diagnostic, 'generation_verified' => false, 'registry' => $catalog['registry']];
    }

    /** @param array<int, array<string, mixed>> $models */
    private function defaultModel(array $models, ?string $default, string $provider): ?string
    {
        if (! $models) {
            return null;
        }
        $ids = array_column($models, 'id');
        if ($default !== null) {
            abort_unless(in_array($default, $ids, true), 422, 'default_model_must_be_enabled');

            return $default;
        }

        return $provider === 'openai' && in_array('gpt-6.1-sol', $ids, true) ? 'gpt-6.1-sol' : $ids[0];
    }

    private function limit(int $limit, ?\stdClass $row): int
    {
        abort_unless($limit >= 0 && $limit <= 100000000 && $limit >= ($row->budget_used ?? 0) + ($row->budget_reserved ?? 0), 422, 'provider_budget_below_usage_or_invalid');

        return $limit;
    }

    public function reserve(string $w, string $provider, int $units, bool $managed = false): string
    {
        $c = $this->rows($w, $provider, $managed)->lockForUpdate()->firstOrFail();
        Reservations::assertAvailable('provider', $c->token_limit, $c->budget_used, $c->budget_reserved, $units);
        $this->scope->table('ai_credentials', $w)->where('id', $c->id)->increment('budget_reserved', $units);

        return $c->id;
    }

    public function consumed(string $w, string $provider, int $units, bool $managed = false): void
    {
        $this->rows($w, $provider, $managed)->increment('budget_used', $units);
    }

    public function release(string $w, string $provider, int $units, bool $managed = false): void
    {
        $this->rows($w, $provider, $managed)->decrement('budget_reserved', $units);
    }

    public function key(string $w, string $provider = 'openai'): string
    {
        return $this->connection($w, $provider)['key'];
    }

    /** Old snapshots carry Hosted lineage rather than the explicit custody field.
     * @param array<string,mixed> $snapshot */
    public static function managedSnapshot(array $snapshot): bool
    {
        $managed = isset($snapshot['hosted_gateway']);
        abort_unless(! array_key_exists('credential_source', $snapshot)
            || $snapshot['credential_source'] === ($managed ? 'hosted_managed' : 'byok'), 403, 'credential_source_changed');

        return $managed;
    }

    /** @return list<\stdClass> */
    public function byokUsage(string $w): array
    {
        $rows = $this->scope->table('ai_credentials', $w);
        if (app()->bound(HostedGatewayPolicy::class)) {
            $rows->where('managed_gateway', false);
        }

        return array_values($rows->get(['provider', 'token_limit', 'budget_used', 'budget_reserved'])->all());
    }

    /** Secret-bearing internal execution path. Never return from a controller, event or diagnostic.
     * @return array{managed:bool,key:string,fingerprint:string,models:string,default_model:?string,spending_enabled:bool,token_limit:int}
     */
    public function connection(string $w, string $provider): array
    {
        return $this->readConnection($w, $provider);
    }

    /**
     * Used only with lineage read from the digest-verified run snapshot.
     *
     * @param  array<string, mixed>|null  $lineage
     * @return array<string, mixed>
     */
    public function gatewayConnection(string $w, string $provider, ?array $lineage): array
    {
        if ($lineage === null) {
            return $this->connection($w, $provider);
        }
        abort_unless(app()->bound(HostedGatewayPolicy::class) && $lineage['workspace'] === $w
            && $lineage['provider'] === $provider, 403, 'hosted_api_grant_required');

        return $this->readConnection($w, $provider, managed: true);
    }

    /**
     * @return array{managed:bool,key:string,fingerprint:string,models:string,default_model:?string,spending_enabled:bool,token_limit:int}
     */
    private function readConnection(string $w, string $provider, bool $managed = false): array
    {
        $c = $this->rows($w, $provider, $managed)->first();
        abort_unless((bool) ($c->managed_gateway ?? false) === $managed, 403, 'hosted_api_grant_required');
        if ($c === null && ! $managed && app()->bound(HostedGatewayPolicy::class)) {
            abort_if(app(HostedGatewayPolicy::class)->requiresGrant($w, $provider), 403, 'hosted_api_grant_required');
        }
        abort_unless($c && $c->verified_at && $c->spending_enabled && Scope::decode($c->models) !== [], 422, 'provider_not_ready');

        return ['managed' => $managed, 'key' => Crypt::decryptString($c->secret), 'fingerprint' => (string) $c->fingerprint, 'models' => (string) $c->models, 'default_model' => $c->default_model, 'spending_enabled' => (bool) $c->spending_enabled, 'token_limit' => (int) $c->token_limit];
    }

    /** @param array<string,mixed> $connection
     * @param array<string,mixed> $result */
    public function recordGeneration(string $w, string $provider, string $model, array $connection, array $result): void
    {
        $succeeded = $result['outcome'] === 'completed' && isset($result['usage']);
        $status = ['at' => now()->toIso8601String(), 'model' => $model, 'state' => $succeeded ? 'completed' : $result['outcome'], 'code' => $result['code'] ?? null];
        $update = ['generation_status' => Scope::json($status)];
        if (in_array($result['diagnostic']['category'] ?? null, ['authentication', 'permission'], true)) {
            $update['verified_at'] = null;
        }
        if ($succeeded) {
            $update += ['generation_verified_at' => now(), 'generation_model' => $model];
        }
        $this->rows($w, $provider, (bool) ($connection['managed'] ?? false))->where('fingerprint', $connection['fingerprint'])->where('models', $connection['models'])->where('default_model', $connection['default_model'])->where('spending_enabled', $connection['spending_enabled'])->where('token_limit', $connection['token_limit'])->update($update);
    }

    /** @return array<string, mixed> */
    public function model(string $w, string $id, string $provider = 'openai', bool $managed = false): array
    {
        $meta = $this->metadata($w, $provider, $managed);
        abort_unless($meta['verified_at'] && $meta['spending_enabled'], 422, 'provider_not_ready');
        foreach ($meta['models'] as $model) {
            if ($model['id'] === $id) {
                $approval = $meta['discovery']['approvals'][$id] ?? null;
                if ($approval !== null) {
                    return [...$model, 'registry_approval' => ModelApproval::assertCurrent($w, $provider, $id, $approval)];
                }

                return $model;
            }
        }
        abort(422, 'model_not_permitted');
    }
}
