<?php

namespace App\Platform\AI;

use App\Platform\Products\ProductCatalog;
use App\Platform\Products\TenantCapacity;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

/** Rights originate above projects. No project action, plan assignment or release key can mint a license. */
final class CoreEntitlements
{
    public function __construct(private Scope $scope) {}

    private function rows(): Builder
    {
        return DB::table('ai_core_entitlements')->where('tenant_id', app(TenantContext::class)->tenantId());
    }

    /** @return array<string,mixed> */
    private function license(string $digest): array
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $digest) === 1, 403, 'core_license_required');
        $root = config('ai.core_license_directory');
        $root = is_string($root) ? realpath($root) : false;
        abort_unless($root && ! str_starts_with($root.'/', realpath(base_path()).'/'), 403, 'core_license_required');
        $path = $root.'/'.$digest.'.json';
        abort_unless(is_file($path) && ! is_link($path) && filesize($path) <= 65536, 403, 'core_license_required');
        $raw = file_get_contents($path);
        abort_unless(is_string($raw) && hash_equals($digest, hash('sha256', $raw)), 403, 'core_license_integrity_failed');

        return $this->verifyLicense($raw);
    }

    /** @return array<string,mixed> */
    private function verifyLicense(string $raw): array
    {
        abort_if(strlen($raw) > 65536, 403, 'core_license_invalid');
        $key = base64_decode((string) config('ai.core_premium_issuer_key'), true);
        abort_unless(is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && hash_equals((string) config('ai.core_premium_issuer_sha256'), hash('sha256', $key)), 403, 'core_license_issuer_required');
        try {
            $envelope = Scope::decode($raw);
        } catch (\JsonException|\TypeError) {
            abort(403, 'core_license_invalid');
        }
        abort_unless(is_string($envelope['payload'] ?? null) && is_string($envelope['signature'] ?? null), 403, 'core_license_invalid');
        $bytes = base64_decode($envelope['payload'], true);
        $sig = base64_decode($envelope['signature'], true);
        abort_unless(is_string($bytes) && is_string($sig) && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($sig, $bytes, $key), 403, 'core_license_invalid');
        try {
            $g = Scope::decode($bytes);
        } catch (\JsonException|\TypeError) {
            abort(403, 'core_license_invalid');
        }
        abort_unless(($g['schema_version'] ?? null) === 2 && ($g['product'] ?? null) === 'core-premium' && is_string(config('ai.installation_id')) && config('ai.installation_id') !== '' && ($g['installation_id'] ?? null) === config('ai.installation_id') && ($g['tenant_id'] ?? null) === app(TenantContext::class)->tenantId() && is_string($g['customer_account_id'] ?? null) && $g['customer_account_id'] !== '' && strlen($g['customer_account_id']) <= 200 && ($g['revoked'] ?? true) === false && is_int($g['not_before'] ?? null) && is_int($g['expires_at'] ?? null) && $g['not_before'] <= time() && $g['expires_at'] > time() && is_array($g['workspace_ids'] ?? null) && is_array($g['core_packages'] ?? null) && is_array($g['allowed_sector_runtimes'] ?? null), 403, 'core_license_scope_invalid');
        $known = ['schema_version', 'product', 'installation_id', 'tenant_id', 'customer_account_id', 'not_before', 'expires_at', 'revoked', 'workspace_ids', 'core_packages', 'allowed_sector_runtimes', 'plan_id'];
        abort_unless(array_diff(array_keys($g), $known) === [], 403, 'core_license_scope_invalid');
        abort_if(array_key_exists('plan_id', $g) && ! in_array($g['plan_id'], ProductCatalog::CORE, true), 403, 'core_license_plan_invalid');
        $validator = Validator::make($g, ['installation_id' => 'required|string|max:200', 'tenant_id' => 'required|uuid', 'customer_account_id' => 'required|string|max:200', 'workspace_ids' => 'required|array|min:1', 'workspace_ids.*' => 'required|uuid', 'core_packages' => 'required|array|min:1|max:20', 'core_packages.*.id' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._-]+\z/'], 'core_packages.*.version' => 'required|string|max:100', 'core_packages.*.sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/'], 'core_packages.*.bytes' => 'required|integer|min:1|max:160000', 'core_packages.*.production_authorized' => 'required|boolean', 'allowed_sector_runtimes' => 'present|array|max:20']);
        abort_if($validator->fails(), 403, 'core_license_scope_invalid');

        return $g;
    }

    /** Explicit installation/tenant operation, never called by project activation. */
    public function importFromHost(string $w): string
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        $digest = config('ai.core_license_proof_sha256');
        abort_unless(is_string($digest), 403, 'core_license_required');

        return $this->registerLicense($w, $digest, $this->license($digest));
    }

    /** Only called by the authenticated installation delivery client. */
    public function importPurchased(string $w, string $raw, string $plan): string
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        $g = $this->verifyLicense($raw);
        abort_unless(in_array($plan, ProductCatalog::CORE, true) && ($g['plan_id'] ?? null) === $plan, 403, 'core_purchase_license_mismatch');
        foreach ($g['core_packages'] as $package) {
            abort_unless($package['production_authorized'] === true, 403, 'core_purchase_license_mismatch');
        }

        return $this->registerLicense($w, hash('sha256', $raw), $g, $raw);
    }

    /** @param array<string,mixed> $g */
    private function registerLicense(string $w, string $digest, array $g, ?string $raw = null): string
    {
        abort_unless(in_array($w, $g['workspace_ids'], true), 403, 'core_workspace_outside_license');
        app(TenantCapacity::class)->lock();
        $existing = $this->rows()->where('proof_digest', $digest)->lockForUpdate()->first();
        if ($existing) {
            abort_if($existing->revoked_at, 403, 'core_license_revoked');

            return $existing->id;
        }
        $id = (string) Str::uuid();
        $this->rows()->insert(['id' => $id, 'tenant_id' => app(TenantContext::class)->tenantId(), 'kind' => 'licensed', 'installation_id' => $g['installation_id'], 'proof_digest' => $digest, 'delivered_proof' => $raw, 'scope' => Scope::json($g), 'expires_at' => CarbonImmutable::createFromTimestamp($g['expires_at']), 'created_at' => now(), 'updated_at' => now()]);

        if ($raw !== null) {
            $this->audit($w, $id, 'entitlement.delivered', $id);
        }

        return $id;
    }

    /** Latest signed tier wins. Invalidation cannot fall back to an older or unmetered tier. */
    public function capacityPlan(): ?string
    {
        $row = $this->rows()->where('kind', 'licensed')->where('installation_id', config('ai.installation_id'))
            ->whereRaw("(scope::jsonb->>'plan_id') IS NOT NULL")
            ->orderByRaw("(scope::jsonb->>'not_before')::bigint DESC")
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($row === null) {
            return null;
        }

        $grant = $this->valid($row);
        $plan = $grant['plan_id'] ?? null;
        abort_unless(in_array($plan, ProductCatalog::CORE, true), 403, 'core_license_plan_invalid');

        return $plan;
    }

    /** Separate, explicit non-production evaluation right. Never a production license. */
    public function registerEvaluation(string $w): string
    {
        Operator::authorize();
        abort_if(app()->isProduction(), 403, 'evaluation_rights_not_permitted_in_production');
        app(TenantContext::class)->authorizeWorkspace($w);
        $installation = config('ai.installation_id');
        abort_unless(is_string($installation) && $installation !== '', 403, 'core_installation_identity_required');
        $id = (string) Str::uuid();
        $this->rows()->insert(['id' => $id, 'tenant_id' => app(TenantContext::class)->tenantId(), 'kind' => 'evaluation', 'installation_id' => $installation, 'scope' => Scope::json(['workspace_ids' => [$w], 'allowed_sector_runtimes' => []]), 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Explicit owner-authorized tenant right. Legacy bindings never call this operation. */
    public function registerOwnerEvaluation(string $w): string
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        $proof = app(OwnerEvaluationAuthorization::class)->verify();
        $g = $proof['grant'];
        abort_unless($g['authorized_by_user_id'] === app(TenantContext::class)->userId(), 403, 'owner_evaluation_registrar_not_authorized');
        abort_unless(in_array($w, $g['workspace_ids'], true), 403, 'core_workspace_outside_license');
        DB::table('tenants')->where('id', app(TenantContext::class)->tenantId())->lockForUpdate()->firstOrFail();
        $existing = $this->rows()->where('proof_digest', $proof['digest'])->lockForUpdate()->first();
        if ($existing) {
            abort_unless($existing->kind === 'owner_internal_evaluation' && ! $existing->revoked_at, 403, 'core_license_revoked');

            return $existing->id;
        }
        $id = (string) Str::uuid();
        $this->rows()->insert(['id' => $id, 'tenant_id' => app(TenantContext::class)->tenantId(), 'kind' => 'owner_internal_evaluation', 'registered_by' => app(TenantContext::class)->userId(), 'installation_id' => $g['installation_id'], 'proof_digest' => $proof['digest'], 'scope' => Scope::json($g), 'expires_at' => $g['expires_at'] === null ? null : CarbonImmutable::createFromTimestamp($g['expires_at']), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($w, $id, 'owner_evaluation.registered', $id);

        return $id;
    }

    /** @return array<string,mixed> */
    private function valid(stdClass $row): array
    {
        abort_unless(! $row->revoked_at && (($row->kind === 'owner_internal_evaluation' && $row->expires_at === null) || ($row->expires_at !== null && CarbonImmutable::parse($row->expires_at)->isFuture())) && $row->installation_id === config('ai.installation_id'), 403, 'core_license_expired_or_revoked');
        if ($row->kind === 'owner_internal_evaluation') {
            $proof = app(OwnerEvaluationAuthorization::class)->verify();
            abort_unless(is_string($row->proof_digest) && hash_equals($row->proof_digest, $proof['digest']) && Scope::json($proof['grant']) === $row->scope, 403, 'owner_evaluation_proof_changed');

            return $proof['grant'];
        }
        if ($row->kind === 'evaluation') {
            abort_if(app()->isProduction(), 403, 'evaluation_rights_not_permitted_in_production');

            return Scope::decode($row->scope);
        }
        abort_unless($row->kind === 'licensed' && is_string($row->proof_digest), 403, 'core_license_required');

        if ($row->delivered_proof === null) {
            return $this->license($row->proof_digest);
        }
        abort_unless(is_string($row->delivered_proof) && hash_equals($row->proof_digest, hash('sha256', $row->delivered_proof)), 403, 'core_license_integrity_failed');

        return $this->verifyLicense($row->delivered_proof);
    }

    public function configureWorkspace(string $w, string $id, bool $enabled): string
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        DB::table('workspaces')->where('tenant_id', app(TenantContext::class)->tenantId())->where('id', $w)->lockForUpdate()->firstOrFail();
        $right = $this->rows()->where('id', $id)->firstOrFail();
        if ($enabled) {
            $g = $this->valid($right);
            abort_unless(in_array($w, $g['workspace_ids'], true), 403, 'core_workspace_outside_license');
        }

        $latest = $this->scope->table('ai_core_workspace_policies', $w)->orderByDesc('version')->first();
        if ($latest && $latest->entitlement_id === $id && (bool) $latest->enabled === $enabled) {
            return $latest->id;
        }
        $policy = $this->scope->insert('ai_core_workspace_policies', $w, ['entitlement_id' => $id, 'enabled' => $enabled, 'version' => 1 + (int) $this->scope->table('ai_core_workspace_policies', $w)->max('version')]);
        $this->audit($w, $id, $enabled ? 'workspace.enabled' : 'workspace.disabled', $policy);

        return $policy;
    }

    public function revoke(string $w, string $id): void
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        app(TenantCapacity::class)->lock();
        $row = $this->rows()->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($row->revoked_at) {
            return;
        }
        $this->rows()->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
        $this->audit($w, $id, 'entitlement.revoked', $id);
    }

    private function audit(string $w, string $id, string $action, string $object): void
    {
        $this->scope->insert('ai_core_right_events', $w, ['entitlement_id' => $id, 'actor_id' => app(TenantContext::class)->userId(), 'action' => $action, 'object_id' => $object]);
    }

    public function recordProjectApplication(string $w, string $binding): void
    {
        Operator::authorize();
        $row = $this->scope->get('ai_core_bindings', $w, $binding);
        abort_unless($row->entitlement_id !== null, 403, 'core_license_required');
        $this->audit($w, $row->entitlement_id, 'project.applied', $binding);
    }

    /** @return array<string,mixed> */
    public function forPackage(string $w, string $package, string $mode): array
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        $policy = $this->scope->table('ai_core_workspace_policies', $w)->orderByDesc('version')->first();
        abort_unless($policy && $policy->enabled, 403, 'core_workspace_not_enabled');
        $row = $this->rows()->where('id', $policy->entitlement_id)->firstOrFail();
        $g = $this->valid($row);
        abort_unless(in_array($w, $g['workspace_ids'], true), 403, 'core_workspace_outside_license');
        if ($mode === 'evaluation') {
            abort_unless(in_array($row->kind, ['evaluation', 'owner_internal_evaluation'], true), 403, 'evaluation_rights_required');
            if ($row->kind === 'owner_internal_evaluation') {
                abort_unless(count(array_filter($g['core_packages'], fn ($p) => $p['id'] === $package)) === 1, 403, 'core_package_outside_evaluation');
            }
        } else {
            abort_unless($mode === 'licensed' && $row->kind === 'licensed', 403, 'core_license_required');
            abort_unless(count(array_filter($g['core_packages'], fn ($p) => ($p['id'] ?? null) === $package)) === 1, 403, 'core_package_outside_license');
        }

        return ['status_at_admission' => $row->kind === 'licensed' ? 'licensed' : ($row->kind === 'owner_internal_evaluation' ? 'owner_internal_evaluation_only' : 'evaluation_test_only'), 'entitlement_id' => $row->id, 'kind' => $row->kind, 'installation_id' => $row->installation_id, 'proof_digest' => $row->proof_digest, 'expires_at' => $row->expires_at, 'workspace_policy_id' => $policy->id, 'workspace_policy_version' => $policy->version, 'workspace_enabled' => true, 'scope' => $g];
    }

    /** @param array<string,mixed> $binding
     * @return array<string,mixed> */
    public function assertBinding(string $w, array $binding): array
    {
        $chain = $this->verifiedBinding($w, $binding);
        unset($chain['scope']);

        return $chain;
    }

    /** @param array<string,mixed> $binding */
    public function licensedBindingPlan(string $w, array $binding): ?string
    {
        $chain = $this->verifiedBinding($w, $binding);
        $plan = $chain['scope']['plan_id'] ?? null;

        return $chain['kind'] === 'licensed' && is_string($plan) ? $plan : null;
    }

    /** @param array<string,mixed> $binding
     * @return array<string,mixed> */
    private function verifiedBinding(string $w, array $binding): array
    {
        abort_unless(isset($binding['entitlement_id'],$binding['workspace_policy_id']), 403, 'legacy_core_binding_pending_license');
        $chain = $this->forPackage($w, $binding['package_id'], $binding['activation']);
        abort_unless($chain['entitlement_id'] === $binding['entitlement_id'] && $chain['workspace_policy_id'] === $binding['workspace_policy_id'], 403, 'core_entitlement_or_workspace_policy_changed');
        if ($chain['kind'] === 'owner_internal_evaluation') {
            $p = array_values(array_filter($chain['scope']['core_packages'], fn ($p) => $p['id'] === $binding['package_id']))[0];
            abort_unless($p['version'] === $binding['version'] && $p['sha256'] === $binding['sha256'] && $p['bytes'] === $binding['bytes'], 403, 'core_package_outside_evaluation');
        }
        if ($chain['kind'] === 'licensed') {
            $packages = array_values(array_filter($chain['scope']['core_packages'], fn ($p) => ($p['id'] ?? null) === $binding['package_id']));
            $p = $packages[0];
            abort_unless(($p['version'] ?? null) === $binding['version'] && ($p['sha256'] ?? null) === $binding['sha256'] && ($p['bytes'] ?? null) === $binding['bytes'] && ($p['production_authorized'] ?? false) === true, 403, 'core_package_outside_license');
        }

        return $chain;
    }

    /** @return array<string,mixed> */
    public function metadata(string $w): array
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        $rights = $this->rows()->get()->map(function ($r) use ($w) {
            $available = false;
            try {
                $g = $this->valid($r);
                $available = in_array($w, $g['workspace_ids'], true);
            } catch (\Throwable) {
            }

            return ['id' => $r->id, 'kind' => $r->kind, 'expires_at' => $r->expires_at, 'revoked_at' => $r->revoked_at, 'registered_by' => $r->registered_by ?? null, 'available_for_workspace' => $available];
        });
        $policy = $this->scope->table('ai_core_workspace_policies', $w)->orderByDesc('version')->first(['id', 'entitlement_id', 'version', 'enabled']);
        $effective = $policy && $policy->enabled && $rights->contains(fn ($r) => $r['id'] === $policy->entitlement_id && $r['available_for_workspace']);

        return ['owner_evaluation_offer' => app(OwnerEvaluationAuthorization::class)->offer($w), 'rights' => $rights, 'effective_workspace_enabled' => $effective, 'workspace_policy' => $policy, 'audit' => $this->scope->table('ai_core_right_events', $w)->orderByDesc('created_at')->limit(50)->get(['actor_id', 'action', 'object_id', 'entitlement_id', 'created_at']), 'community_core_free_default' => true, 'sectors' => 'not_executable_until_reviewed_subordinate_runtime_contract'];
    }
}
