<?php

namespace App\Platform\Modules;

use App\Platform\Commerce\CommunityCommerceProtocol;
use App\Platform\Commerce\CommunityDeliveryIdentity;

/** Read-only consumption of the existing licensing authority's independent-install approval. */
final class BillingFirstDeliveryEligibility
{
    public const PURPOSE = 'aiblue.billing.independent-first-delivery.v1';

    public const PAID_PURPOSE = 'aiblue.billing.independent-paid-first-delivery.v1';

    /** @param array<string, mixed> $request */
    public function assertAllowed(array $request): void
    {
        $fields = ['installation_id', 'plan_sha256', 'source_sha', 'platform_package_sha256',
            'sku', 'version', 'manifest_sha256', 'payload_sha256', 'approval'];
        abort_unless(count($request) === count($fields) && array_diff($fields, array_keys($request)) === [],
            403, 'billing_first_delivery_subject_invalid');
        abort_unless(is_string($request['installation_id']) && CommunityCommerceProtocol::installationId($request['installation_id'])
            && $request['installation_id'] === config('ai.installation_id')
            && $request['sku'] === BillingPurchase::PRODUCT && $request['version'] === ModuleMetadata::BILLING_VERSION
            && self::hex($request['source_sha'], 40)
            && is_string($request['approval']) && strlen($request['approval']) <= 65536, 403, 'billing_first_delivery_subject_invalid');
        foreach (['plan_sha256', 'platform_package_sha256', 'manifest_sha256', 'payload_sha256'] as $key) {
            abort_unless(self::hex($request[$key], 64), 403, 'billing_first_delivery_subject_invalid');
        }

        $rights = app(ModuleRights::class);
        $approval = $rights->verifiedPayload($request['approval']);
        unset($request['approval']);
        $key = app(CommunityDeliveryIdentity::class)->key();
        try {
            $recipient = hash('sha256', sodium_crypto_sign_publickey_from_secretkey($key));
        } finally {
            sodium_memzero($key);
        }
        $required = [...array_keys($request), 'purpose', 'delivery_key_sha256', 'grant_id', 'grant_not_before',
            'grant_expires_at', 'authorization_not_before', 'authorization_expires_at'];
        $paid = ($approval['purpose'] ?? null) === self::PAID_PURPOSE;
        if ($paid) {
            $required = [...$required, 'tenant_id', 'workspace_id', 'order_id', 'purchase_proof'];
        }
        abort_unless(count($approval) === count($required) && array_diff($required, array_keys($approval)) === []
            && in_array($approval['purpose'], [self::PURPOSE, self::PAID_PURPOSE], true)
            && $approval['delivery_key_sha256'] === $recipient, 403, 'billing_first_delivery_authority_invalid');
        foreach ($request as $name => $expected) {
            abort_unless($approval[$name] === $expected, 403, 'billing_first_delivery_binding_invalid');
        }
        $now = time();
        $expires = $approval['authorization_expires_at'];
        abort_unless(is_int($approval['authorization_not_before']) && $approval['authorization_not_before'] > 0
            && $approval['authorization_not_before'] <= $now && is_int($expires) && $expires > $now
            && is_string($approval['grant_id']) && CommunityCommerceProtocol::installationId($approval['grant_id'])
            && is_int($approval['grant_not_before']) && ($approval['grant_expires_at'] === null || is_int($approval['grant_expires_at']))
            && ($approval['grant_expires_at'] === null || $expires <= $approval['grant_expires_at']),
            403, 'billing_first_delivery_expired');

        if (! $paid) {
            $rights->assertBillingFirstDeliveryGrant($approval['grant_id'], $approval['grant_not_before'], $approval['grant_expires_at']);

            return;
        }

        foreach (['tenant_id', 'workspace_id', 'order_id'] as $field) {
            abort_unless(is_string($approval[$field]) && CommunityCommerceProtocol::installationId($approval[$field]),
                403, 'billing_first_delivery_authority_invalid');
        }
        abort_unless($approval['grant_expires_at'] === null
            && $expires - $approval['authorization_not_before'] <= 300
            && is_string($proof = $approval['purchase_proof']) && $proof !== '' && strlen($proof) <= 32768,
            403, 'billing_first_delivery_purchase_invalid');
        app(TenantModuleLicenses::class)->assertPaidBillingDelivery($proof, $approval['tenant_id'],
            $approval['order_id'], $approval['grant_id'], $approval['grant_not_before']);
    }

    private static function hex(mixed $value, int $length): bool
    {
        return is_string($value) && strlen($value) === $length && preg_match('/\A[a-f0-9]+\z/', $value) === 1;
    }
}
