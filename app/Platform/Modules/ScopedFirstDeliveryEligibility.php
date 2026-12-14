<?php

namespace App\Platform\Modules;

use App\Platform\AI\ProjectAccess;
use App\Platform\Commerce\CommunityCommerceProtocol;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use App\Platform\Tenancy\TenantContext;

/** Read-only native admission for one previously issued, scoped extension right. */
final class ScopedFirstDeliveryEligibility
{
    /** @param array<string,mixed> $request */
    public function assertAllowed(
        array $request,
        string $sku,
        string $version,
        string $purpose,
        string $ownerAuthorization,
    ): void {
        $fields = ['installation_id', 'plan_sha256', 'source_sha', 'platform_package_sha256',
            'sku', 'version', 'manifest_sha256', 'payload_sha256', 'rights_sha256', 'approval'];
        abort_unless(count($request) === count($fields) && array_diff($fields, array_keys($request)) === [],
            403, 'extension_first_delivery_subject_invalid');
        abort_unless($request['sku'] === $sku && $request['version'] === $version
            && $request['installation_id'] === config('ai.installation_id')
            && is_string($request['installation_id']) && CommunityCommerceProtocol::installationId($request['installation_id'])
            && self::hex($request['source_sha'], 40)
            && is_string($request['approval']) && strlen($request['approval']) <= 65536,
            403, 'extension_first_delivery_subject_invalid');
        foreach (['plan_sha256', 'platform_package_sha256', 'manifest_sha256', 'payload_sha256', 'rights_sha256'] as $field) {
            abort_unless(self::hex($request[$field], 64), 403, 'extension_first_delivery_subject_invalid');
        }

        $rights = app(ModuleRights::class);
        $approval = $rights->verifiedPayload($request['approval']);
        unset($request['approval']);
        $required = [...array_keys($request), 'purpose', 'owner_authorization_sha256', 'delivery_key_sha256',
            'actor_id', 'tenant_id', 'workspace_id', 'project_id', 'grant_scope', 'grant_id', 'grant_not_before',
            'grant_expires_at', 'authorization_not_before', 'authorization_expires_at'];
        abort_unless(count($approval) === count($required) && array_diff($required, array_keys($approval)) === []
            && $approval['purpose'] === $purpose
            && $approval['owner_authorization_sha256'] === $ownerAuthorization,
            403, 'extension_first_delivery_authority_invalid');
        foreach ($request as $field => $expected) {
            abort_unless($approval[$field] === $expected, 403, 'extension_first_delivery_binding_invalid');
        }
        $key = app(CommunityDeliveryIdentity::class)->key();
        try {
            $recipient = hash('sha256', sodium_crypto_sign_publickey_from_secretkey($key));
        } finally {
            sodium_memzero($key);
        }
        abort_unless(is_string($approval['delivery_key_sha256'])
            && hash_equals($recipient, $approval['delivery_key_sha256']), 403, 'extension_first_delivery_recipient_invalid');
        foreach (['tenant_id', 'workspace_id', 'project_id', 'grant_id'] as $field) {
            abort_unless(is_string($approval[$field]) && CommunityCommerceProtocol::installationId($approval[$field]),
                403, 'extension_first_delivery_scope_invalid');
        }
        $now = time();
        abort_unless(is_int($approval['actor_id']) && $approval['actor_id'] > 0
            && is_array($approval['grant_scope'])
            && is_int($approval['authorization_not_before']) && $approval['authorization_not_before'] > 0
            && $approval['authorization_not_before'] <= $now
            && is_int($approval['authorization_expires_at']) && $approval['authorization_expires_at'] > $now
            && $approval['authorization_expires_at'] - $approval['authorization_not_before'] <= 300
            && is_int($approval['grant_not_before']) && $approval['grant_not_before'] <= $now
            && is_int($approval['grant_expires_at']) && $approval['authorization_expires_at'] <= $approval['grant_expires_at'],
            403, 'extension_first_delivery_expired');

        // A signed identifier is not a live membership or project-management grant.
        app(TenantContext::class)->run($approval['actor_id'], $approval['tenant_id'], function () use ($rights, $approval, $sku, $version): void {
            app(ProjectAccess::class)->authorizeManage($approval['workspace_id'], $approval['project_id']);
            $rights->assertScopedFirstDeliveryGrant($sku, $version, $approval['workspace_id'], $approval['project_id'],
                $approval['grant_id'], $approval['grant_not_before'], $approval['grant_expires_at'], $approval['grant_scope']);
        });
    }

    private static function hex(mixed $value, int $length): bool
    {
        return is_string($value) && strlen($value) === $length && preg_match('/\A[a-f0-9]+\z/', $value) === 1;
    }
}
