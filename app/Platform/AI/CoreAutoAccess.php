<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Offline evidence of existing Core Premium rights. Never an independent routing license. */
final class CoreAutoAccess
{
    private function file(mixed $path): string
    {
        $real = is_string($path) ? realpath($path) : false;
        abort_unless($real && ! is_link($path) && ! str_starts_with($real.'/', base_path().'/') && is_file($real) && filesize($real) <= 65536, 403, 'core_auto_configuration_required');
        $bytes = file_get_contents($real);
        abort_unless(is_string($bytes), 403, 'core_auto_configuration_required');

        return $bytes;
    }

    /** @return array<string,mixed> */
    public function load(string $w, string $project): array
    {
        abort_unless(config('ai.core_auto_enabled'), 403, 'core_auto_configuration_required');
        $core = app(CoreRuntime::class)->metadata($w, $project);
        abort_unless($core !== null, 403, 'core_auto_core_required');
        // The current private loader is evaluation-only. A Premium grant must not turn it into a production package.
        abort_if(app()->isProduction() && ! $core['production_authorized'], 403, 'core_auto_production_authorization_required');
        abort_unless(app(CoreRuntime::class)->status($w, $project)['state'] === ($core['activation'] === 'licensed' ? 'core_licensed_active' : 'core_evaluation_active'), 403, 'core_auto_core_required');
        $preview = app()->environment('testing') && config('ai.core_auto_interactive_preview') === true
            && isset(config('ai.core_auto_preview_projects', [])[$project]);
        if ($core['activation'] === 'licensed') {
            $chain = app(CoreEntitlements::class)->assertBinding($w, $core);
            $grantDigest = $chain['proof_digest']; // Native Auto uses the same Premium entitlement, never a second license.
        } else {
            $key = base64_decode((string) config('ai.core_premium_issuer_key'), true);
            abort_unless(is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && hash_equals((string) config('ai.core_premium_issuer_sha256'), hash('sha256', $key)), 403, 'core_auto_issuer_required');
            $grantPath = config('ai.core_premium_grant_path');
            if ($preview) {
                $grantPath = config('ai.core_auto_preview_grants', [])[$project] ?? $grantPath;
            }
            $envelope = json_decode($this->file($grantPath), true);
            abort_unless(is_array($envelope) && is_string($envelope['payload'] ?? null) && is_string($envelope['signature'] ?? null), 403, 'core_auto_grant_invalid');
            $bytes = base64_decode($envelope['payload'], true);
            $signature = base64_decode($envelope['signature'], true);
            abort_unless(is_string($bytes) && is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($signature, $bytes, $key), 403, 'core_auto_grant_invalid');
            $grant = json_decode($bytes, true);
            abort_unless(is_array($grant) && ($grant['schema_version'] ?? null) === 1 && ($grant['product'] ?? null) === 'core-premium' && ($grant['installation_id'] ?? null) === config('ai.installation_id') && is_string(config('ai.installation_id')) && config('ai.installation_id') !== '' && ($grant['tenant_id'] ?? null) === app(TenantContext::class)->tenantId() && ($grant['workspace_id'] ?? null) === $w && ($grant['project_id'] ?? null) === $project && ($grant['core_sha256'] ?? null) === $core['sha256'] && is_array($grant['users'] ?? null) && in_array(app(TenantContext::class)->userId(), $grant['users'], true) && is_int($grant['not_before'] ?? null) && is_int($grant['expires_at'] ?? null) && $grant['not_before'] <= time() && $grant['expires_at'] > time(), 403, 'core_auto_grant_invalid');
            $grantDigest = hash('sha256', $bytes); // Compatibility for historical synthetic evaluation routing tests only.
        }
        $policyPath = $preview ? config('ai.core_auto_preview_policy_path') ?? config('ai.core_auto_policy_path') : config('ai.core_auto_policy_path');
        $raw = $this->file($policyPath);
        $policy = Validator::make(json_decode($raw, true) ?? [], ['schema_version' => ['required', 'in:1'], 'version' => ['required', 'integer', 'min:1'], 'expires_at' => ['required', 'integer', 'gt:'.time()], 'allowed_models' => ['required', 'array', 'min:1', 'max:8'], 'allowed_models.*.provider' => ['required', 'in:openai,anthropic,gemini,xai'], 'allowed_models.*.model' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'], 'allowed_models.*.priority' => ['required', 'integer', 'min:0', 'max:1000'], 'allowed_models.*.quality_priority' => ['required', 'integer', 'min:0', 'max:1000']])->validate();

        return ['grant_sha256' => $grantDigest, 'policy_sha256' => hash('sha256', $raw), 'policy' => $policy, 'core_binding_id' => $core['binding_id']];
    }

    /** @return array{available:bool,reason:?string} */
    public function status(string $w, string $project): array
    {
        try {
            $this->load($w, $project);

            return ['available' => true, 'reason' => null];
        } catch (HttpException $e) {
            return ['available' => false, 'reason' => str_starts_with($e->getMessage(), 'core_auto_') ? $e->getMessage() : 'core_auto_configuration_required'];
        } catch (\Throwable) {
            return ['available' => false, 'reason' => 'core_auto_configuration_required'];
        }
    }
}
