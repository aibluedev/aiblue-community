<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Optional external entitlement and mandatory execution checks; Community never needs a package. */
final class CoreRuntime
{
    public function __construct(private Scope $scope, private PrivateRuntimePackage $packages) {}

    /** @return array<string, mixed>|null */
    public function metadata(string $w, string $project): ?array
    {
        $p = $this->scope->get('ai_projects', $w, $project);
        if (! $p->core_binding_id) {
            return null;
        }
        $b = $this->scope->get('ai_core_bindings', $w, $p->core_binding_id);
        abort_unless($b->project_id === $project, 404);

        $production = false;
        if ($b->activation === 'licensed') {
            try {
                app(CoreEntitlements::class)->assertBinding($w, ['entitlement_id' => $b->entitlement_id, 'workspace_policy_id' => $b->workspace_policy_id, 'package_id' => $b->package_id, 'version' => $b->version, 'sha256' => $b->digest, 'bytes' => $b->bytes, 'activation' => 'licensed']);
                $production = ! $b->revoked_at;
            } catch (\Throwable) { /* A binding does not prove current rights. */
            }
        }

        return ['binding_id' => $b->id, 'package_id' => $b->package_id, 'version' => $b->version, 'sha256' => $b->digest, 'bytes' => $b->bytes, 'activation' => $b->activation, 'expires_at' => $b->expires_at, 'revoked_at' => $b->revoked_at, 'entitlement_id' => $b->entitlement_id ?? null, 'workspace_policy_id' => $b->workspace_policy_id ?? null, 'production_authorized' => $production, 'signed' => false, 'authorization_digest' => $b->authorization_digest ?? null];
    }

    /** Installation availability does not imply activation in this project.
     * @return array{state:string} */
    public function status(string $w, string $project): array
    {
        $current = $this->metadata($w, $project);
        if ($current === null) {
            return ['state' => 'community'];
        }
        try {
            $chain = app(CoreEntitlements::class)->assertBinding($w, $current);
            $loaded = $this->packages->load($current['package_id']);
            if ($current['activation'] === 'licensed') {
                abort_unless($loaded['metadata']['activation'] === 'licensed' && ! $current['revoked_at'] && hash_equals($current['sha256'], $loaded['metadata']['sha256']) && $current['version'] === $loaded['metadata']['version'], 403, 'core_production_package_unavailable');

                return ['state' => 'core_licensed_active'];
            }
            if ($current['activation'] === 'private_pilot') {
                $this->assertPilot($w, $project, $current, $loaded['metadata']);

                return ['state' => 'core_private_pilot_active'];
            }
            $active = (! app()->isProduction() || $chain['kind'] === 'owner_internal_evaluation') && $current['activation'] === 'evaluation' && ! $current['revoked_at'] && (($chain['kind'] === 'owner_internal_evaluation' && $current['expires_at'] === null) || ($current['expires_at'] !== null && CarbonImmutable::parse($current['expires_at'])->isFuture())) && hash_equals($current['sha256'], $loaded['metadata']['sha256']) && $current['version'] === $loaded['metadata']['version'];

            return ['state' => $active ? 'core_evaluation_active' : 'core_unavailable'];
        } catch (\Throwable) {
            return ['state' => 'core_unavailable'];
        }
    }

    /** @return array<string, mixed> */
    public function activateEvaluation(string $w, string $project, string $package, bool $acknowledged): array
    {
        Operator::authorize();
        app(ProjectAccess::class)->authorizeManage($w, $project);
        abort_if(app()->isProduction() && ! app(OwnerEvaluationAuthorization::class)->offer($w)['available'], 403, 'core_evaluation_not_permitted_in_production');
        abort_unless($acknowledged, 422, 'evaluation_acknowledgement_required');
        $p = $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $chain = app(CoreEntitlements::class)->forPackage($w, $package, 'evaluation');
        $m = $this->packages->load($package)['metadata'];
        abort_unless($m['activation'] === 'evaluation', 403, 'evaluation_rights_required');
        if ($chain['kind'] === 'owner_internal_evaluation') {
            $allowed = array_values(array_filter($chain['scope']['core_packages'], fn ($candidate) => $candidate['id'] === $package))[0];
            abort_unless($allowed['version'] === $m['version'] && $allowed['sha256'] === $m['sha256'] && $allowed['bytes'] === $m['bytes'], 403, 'core_package_outside_evaluation');
        }
        if ($p->core_binding_id) {
            $existing = $this->scope->get('ai_core_bindings', $w, $p->core_binding_id);
            if (! $existing->revoked_at && $existing->activation === 'evaluation' && $existing->entitlement_id === $chain['entitlement_id'] && $existing->workspace_policy_id === $chain['workspace_policy_id'] && $existing->package_id === $package && $existing->version === $m['version'] && $existing->bytes === $m['bytes'] && $existing->digest === $m['sha256'] && (($chain['kind'] === 'owner_internal_evaluation' && $existing->expires_at === null) || ($existing->expires_at !== null && CarbonImmutable::parse($existing->expires_at)->isFuture()))) {
                return $this->metadata($w, $project);
            }
        }
        $id = $this->scope->insert('ai_core_bindings', $w, ['entitlement_id' => $chain['entitlement_id'], 'workspace_policy_id' => $chain['workspace_policy_id'], 'project_id' => $project, 'package_id' => $package, 'version' => $m['version'], 'digest' => $m['sha256'], 'bytes' => $m['bytes'], 'activation' => 'evaluation', 'expires_at' => $chain['expires_at'] === null ? null : CarbonImmutable::parse($chain['expires_at']), 'activated_by' => app(TenantContext::class)->userId()]);
        $this->scope->table('ai_projects', $w)->where('id', $p->id)->update(['core_binding_id' => $id]);
        app(CoreEntitlements::class)->recordProjectApplication($w, $id);

        return $this->metadata($w, $project);
    }

    /** Owner authorization is outside the checkout and read-only to application code.
     * @return array<string, mixed> */
    public function activatePilot(string $w, string $project, string $package, bool $acknowledged): array
    {
        abort(403, 'legacy_core_binding_pending_license');
    }

    /** @return array<string,mixed> */
    public function activateLicensed(string $w, string $project, string $package, bool $acknowledged): array
    {
        Operator::authorize();
        app(ProjectAccess::class)->authorizeManage($w, $project);
        abort_unless($acknowledged, 422, 'core_activation_acknowledgement_required');
        $p = $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $chain = app(CoreEntitlements::class)->forPackage($w, $package, 'licensed');
        $m = $this->packages->load($package)['metadata'];
        abort_unless($m['activation'] === 'licensed' && $m['release_status'] === 'licensed_release', 403, 'core_production_package_unavailable');
        $binding = ['entitlement_id' => $chain['entitlement_id'], 'workspace_policy_id' => $chain['workspace_policy_id'], 'package_id' => $package, 'version' => $m['version'], 'sha256' => $m['sha256'], 'bytes' => $m['bytes'], 'activation' => 'licensed'];
        app(CoreEntitlements::class)->assertBinding($w, $binding);
        if ($p->core_binding_id) {
            $existing = $this->scope->get('ai_core_bindings', $w, $p->core_binding_id);
            if (! $existing->revoked_at && $existing->activation === 'licensed' && $existing->entitlement_id === $chain['entitlement_id'] && $existing->workspace_policy_id === $chain['workspace_policy_id'] && $existing->digest === $m['sha256']) {
                return $this->metadata($w, $project);
            }
        }
        $id = $this->scope->insert('ai_core_bindings', $w, ['project_id' => $project, 'entitlement_id' => $chain['entitlement_id'], 'workspace_policy_id' => $chain['workspace_policy_id'], 'package_id' => $package, 'version' => $m['version'], 'digest' => $m['sha256'], 'bytes' => $m['bytes'], 'activation' => 'licensed', 'expires_at' => $chain['expires_at'], 'activated_by' => app(TenantContext::class)->userId()]);
        $this->scope->table('ai_projects', $w)->where('id', $p->id)->update(['core_binding_id' => $id]);

        return $this->metadata($w, $project);
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $package
     */
    private function assertPilot(string $w, string $project, array $binding, array $package): void
    {
        abort_unless(! $binding['revoked_at'] && hash_equals($binding['sha256'], $package['sha256']) && $binding['version'] === $package['version'], 422, 'core_entitlement_unavailable');
        $grant = app(CorePilotAuthorization::class)->verify($w, $project, $package);
        abort_unless(is_string($binding['authorization_digest']) && hash_equals($binding['authorization_digest'], $grant['digest']), 422, 'core_pilot_authorization_changed');
    }

    /** @return array<string,mixed> */
    public function applicationStatus(string $w, string $project): array
    {
        $binding = $this->metadata($w, $project);
        if ($binding === null) {
            return ['state' => 'community', 'binding_present' => false, 'production_entitlement' => false, 'new_core_executions_blocked' => false, 'history_readable_subject_to_authorization' => true, 'admin_action' => []];
        }
        $legacy = ! isset($binding['entitlement_id'],$binding['workspace_policy_id']) || $binding['activation'] === 'private_pilot';
        $active = $this->status($w, $project)['state'];
        $blocked = $legacy || $active === 'core_unavailable';

        return ['state' => $legacy ? 'legacy_or_evaluation_binding_pending_license' : ($binding['activation'] === 'evaluation' ? 'evaluation_only' : ($blocked ? 'core_unavailable' : 'core_applied')), 'binding_present' => true, 'production_entitlement' => $binding['production_authorized'], 'new_core_executions_blocked' => $blocked, 'history_readable_subject_to_authorization' => true, 'admin_action' => $blocked ? ['activate_valid_tenant_installation_license_and_reapply', 'explicit_manual_switch_to_community'] : []];
    }

    public function assertCanExecute(string $w, string $project): void
    {
        $binding = $this->metadata($w, $project);
        if ($binding !== null) {
            app(CoreEntitlements::class)->assertBinding($w, $binding);
        }
    }

    public function revoke(string $w, string $project): void
    {
        Operator::authorize();
        $p = $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        if ($p->core_binding_id) {
            $this->scope->table('ai_core_bindings', $w)->where('id', $p->core_binding_id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Removes the requirement explicitly. Old queued runs still check their frozen binding and live policy.
     */
    public function community(string $w, string $project): void
    {
        $this->revoke($w, $project);
        $this->scope->table('ai_projects', $w)->where('id', $project)->update(['core_binding_id' => null]);
    }

    /** @param array<string, mixed>|null $binding */
    public function instructions(string $w, string $project, ?array $binding, string $base): string
    {
        $current = $this->metadata($w, $project);
        abort_unless(($current['binding_id'] ?? null) === ($binding['binding_id'] ?? null), 422, 'core_binding_changed');
        if ($binding === null) {
            return $base;
        }
        $chain = app(CoreEntitlements::class)->assertBinding($w, $current);
        $loaded = $this->packages->load($current['package_id']);
        if ($current['activation'] === 'licensed') {
            abort_unless($loaded['metadata']['activation'] === 'licensed' && ! $current['revoked_at'] && hash_equals($current['sha256'], $loaded['metadata']['sha256']) && $current['version'] === $loaded['metadata']['version'], 403, 'core_production_package_unavailable');
        } elseif ($current['activation'] === 'private_pilot') {
            abort_unless(($binding['authorization_digest'] ?? null) === $current['authorization_digest'], 422, 'core_pilot_authorization_changed');
            $this->assertPilot($w, $project, $current, $loaded['metadata']);
        } else {
            abort_if(app()->isProduction() && $chain['kind'] !== 'owner_internal_evaluation', 403, 'core_evaluation_not_permitted_in_production');
            abort_unless($current['activation'] === 'evaluation' && ! $current['revoked_at'] && (($chain['kind'] === 'owner_internal_evaluation' && $current['expires_at'] === null) || ($current['expires_at'] !== null && CarbonImmutable::parse($current['expires_at'])->isFuture())), 422, 'core_entitlement_unavailable');
        }
        abort_unless(hash_equals($binding['sha256'], $loaded['metadata']['sha256']) && $binding['version'] === $loaded['metadata']['version'], 422, 'core_package_version_changed');

        // Verbatim candidate precedes the published project profile. No model-assisted rewriting.
        return $loaded['instructions']."\n\n--- Project configuration (subordinate to the private runtime) ---\n".$base;
    }

    /** Safe aggregate only. The protected candidate is never returned or rewritten.
     * @return array{core_occurrences:int,duplicate_verbatim_core:bool} */
    public function assemblyMetrics(string $w, string $project, string $base): array
    {
        $binding = $this->metadata($w, $project);
        if ($binding === null) {
            return ['core_occurrences' => 0, 'duplicate_verbatim_core' => false];
        }
        $loaded = $this->packages->load($binding['package_id']);
        $count = substr_count($this->instructions($w, $project, $binding, $base), $loaded['instructions']);

        return ['core_occurrences' => $count, 'duplicate_verbatim_core' => $count > 1];
    }
}
