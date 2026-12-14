<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/** Owner host authorization for an owner/internal tenant evaluation, never a commercial license. */
final class OwnerEvaluationAuthorization
{
    /** @return array{digest:string,grant:array<string,mixed>} */
    public function verify(): array
    {
        $path = config('ai.owner_evaluation_proof_path');
        $pin = config('ai.owner_evaluation_proof_sha256');
        if (is_string($path)) {
            clearstatcache(true, $path);
        }
        $real = is_string($path) ? realpath($path) : false;
        abort_unless($real && ! is_link($path) && ! str_starts_with($real.'/', realpath(base_path()).'/') && is_file($real) && filesize($real) <= 65536 && (fileperms($real) & 0222) === 0 && is_string($pin) && preg_match('/\A[a-f0-9]{64}\z/', $pin), 403, 'owner_evaluation_proof_required');
        $raw = file_get_contents($real);
        abort_unless(is_string($raw) && hash_equals($pin, hash('sha256', $raw)), 403, 'owner_evaluation_proof_integrity_failed');
        try {
            $g = Scope::decode($raw);
        } catch (\JsonException) {
            abort(403, 'owner_evaluation_proof_integrity_failed');
        }
        $keys = ['schema_version', 'scope', 'authorization_id', 'origin', 'installation_id', 'tenant_id', 'workspace_ids', 'core_packages', 'not_before', 'expires_at', 'revoked', 'commercial_production_license', 'auto_routing_authorized', 'conformance_38_approved', 'authorized_by_user_id'];
        abort_unless(array_diff(array_keys($g), $keys) === [] && ($g['schema_version'] ?? null) === 1 && ($g['scope'] ?? null) === 'owner-authorized-internal-evaluation' && is_string($g['origin'] ?? null) && $g['origin'] === config('app.url') && (! app()->isProduction() || str_starts_with($g['origin'], 'https://')) && is_string(config('ai.installation_id')) && config('ai.installation_id') !== '' && ($g['installation_id'] ?? null) === config('ai.installation_id') && ($g['tenant_id'] ?? null) === app(TenantContext::class)->tenantId() && ($g['revoked'] ?? true) === false && ($g['commercial_production_license'] ?? true) === false && ($g['auto_routing_authorized'] ?? true) === false && ($g['conformance_38_approved'] ?? true) === false, 403, 'owner_evaluation_scope_invalid');
        $v = Validator::make($g, ['authorization_id' => 'required|uuid', 'authorized_by_user_id' => 'required|integer|min:1', 'installation_id' => 'required|string|max:200', 'tenant_id' => 'required|uuid', 'origin' => 'required|url|max:200', 'workspace_ids' => 'required|array|min:1|max:20', 'workspace_ids.*' => 'required|uuid|distinct', 'core_packages' => 'required|array|min:1|max:20', 'core_packages.*' => 'array:id,version,sha256,bytes', 'core_packages.*.id' => ['required', 'string', 'distinct', 'max:100', 'regex:/\A[A-Za-z0-9._-]+\z/'], 'core_packages.*.version' => 'required|string|max:100', 'core_packages.*.sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/'], 'core_packages.*.bytes' => 'required|integer|min:1|max:160000', 'not_before' => 'required|integer', 'expires_at' => 'present|nullable|integer']);
        abort_if($v->fails(), 403, 'owner_evaluation_scope_invalid');
        $now = CarbonImmutable::now()->timestamp;
        abort_unless(is_int($g['not_before']) && $g['not_before'] <= $now && ($g['expires_at'] === null || (is_int($g['expires_at']) && $g['expires_at'] > $now && $g['expires_at'] > $g['not_before'])), 403, 'owner_evaluation_expired_or_invalid_window');

        return ['digest' => $pin, 'grant' => $g];
    }

    /**
     * Safe discovery; no entitlement or project application is created.
     *
     * @return array<string,mixed>
     */
    public function offer(string $w): array
    {
        try {
            $proof = $this->verify();
            abort_unless(in_array($w, $proof['grant']['workspace_ids'], true), 403);

            return ['available' => true, 'expires_at' => $proof['grant']['expires_at'] === null ? null : CarbonImmutable::createFromTimestamp($proof['grant']['expires_at'])->toIso8601String(), 'packages' => $proof['grant']['core_packages'], 'commercial_license' => false];
        } catch (\Throwable) {
            return ['available' => false, 'commercial_license' => false];
        }
    }
}
