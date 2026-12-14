<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;

/** Trusted operator consent for one private pilot; not a commercial license or Auto entitlement. */
final class CorePilotAuthorization
{
    public function offer(string $workspace, string $project): null
    {
        return null; // Legacy project-specific consent never offers production entitlement.
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array{digest: string, expires_at: int|null}
     */
    public function verify(string $workspace, string $project, array $package): array
    {
        $path = config('ai.core_pilot_authorization_path');
        $pin = config('ai.core_pilot_authorization_sha256');
        $real = is_string($path) ? realpath($path) : false;
        abort_unless($real && ! is_link($path) && ! str_starts_with($real.'/', realpath(base_path()).'/') && is_file($real) && filesize($real) <= 16384 && is_string($pin) && preg_match('/\A[a-f0-9]{64}\z/', $pin), 403, 'core_pilot_authorization_required');
        $bytes = file_get_contents($real);
        abort_unless(is_string($bytes) && hash_equals($pin, hash('sha256', $bytes)), 403, 'core_pilot_authorization_integrity_failed');
        try {
            $grant = Scope::decode($bytes);
        } catch (\JsonException) {
            abort(403, 'core_pilot_authorization_integrity_failed');
        }
        $tenant = app(TenantContext::class);
        abort_unless(($grant['schema_version'] ?? null) === 1 && ($grant['scope'] ?? null) === 'owner-authorized-private-pilot' && ($grant['origin'] ?? null) === config('app.url') && is_string(config('ai.installation_id')) && config('ai.installation_id') !== '' && ($grant['installation_id'] ?? null) === config('ai.installation_id') && ($grant['tenant_id'] ?? null) === $tenant->tenantId() && ($grant['workspace_id'] ?? null) === $workspace && ($grant['project_id'] ?? null) === $project && ($grant['package_id'] ?? null) === $package['id'] && ($grant['version'] ?? null) === $package['version'] && ($grant['sha256'] ?? null) === $package['sha256'] && ($grant['bytes'] ?? null) === $package['bytes'] && ($grant['source_release_status'] ?? null) === $package['release_status'] && ($grant['commercial_release_approved'] ?? null) === false && ($grant['conformance_38_approved'] ?? null) === false && ($grant['auto_routing_authorized'] ?? null) === false && is_array($grant['authorized_user_ids'] ?? null) && in_array($tenant->userId(), $grant['authorized_user_ids'], true) && ($grant['revoked'] ?? true) === false, 403, 'core_pilot_authorization_scope_invalid');
        abort_unless(is_int($grant['not_before'] ?? null) && $grant['not_before'] <= time() && array_key_exists('expires_at', $grant) && ($grant['expires_at'] === null || (is_int($grant['expires_at']) && $grant['expires_at'] > time())), 403, 'core_pilot_authorization_expired');

        return ['digest' => $pin, 'expires_at' => $grant['expires_at']];
    }
}
