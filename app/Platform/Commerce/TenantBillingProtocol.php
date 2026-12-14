<?php

namespace App\Platform\Commerce;

use App\Platform\AI\Scope;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleMetadata;
use App\Platform\Modules\ModuleRights;
use Ramsey\Uuid\Uuid;

/** Versioned installation channel. A request key provides uniqueness, never authority. */
final class TenantBillingProtocol
{
    public const PATH = '/official-store/tenant-billing/v1';

    public const PURPOSE = 'aiblue-tenant-billing-v1';

    public const FIRST_DELIVERY_OFFER = 'aiblue.billing.paid-first-delivery-offer.v1';

    /**
     * Signed Central admission of a deliverable paid offer, scoped to one buyer.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $response
     */
    public static function assertFirstDeliveryOffer(array $scope, array $response): void
    {
        $offer = $response['first_delivery_offer'] ?? null;
        abort_unless(is_string($offer) && $offer !== '' && strlen($offer) <= 65536, 409, 'tenant_billing_delivery_unavailable');
        $claims = app(ModuleRights::class)->verifiedPayload($offer);
        $expected = array_intersect_key($scope, array_flip(['installation', 'tenant', 'workspace', 'buyer_subject', 'mode', 'order']));
        $expected['purpose'] = self::FIRST_DELIVERY_OFFER;
        $expected['product'] = BillingPurchase::PRODUCT;
        $expected['version'] = ModuleMetadata::BILLING_VERSION;
        $key = app(CommunityDeliveryIdentity::class)->key();
        try {
            $expected['delivery_key_sha256'] = hash('sha256', sodium_crypto_sign_publickey_from_secretkey($key));
        } finally {
            sodium_memzero($key);
        }
        foreach ($expected as $field => $value) {
            abort_unless(array_key_exists($field, $claims) && $claims[$field] === $value, 409, 'tenant_billing_delivery_binding_mismatch');
        }

        if ($scope['order'] === null) {
            abort_unless(($response['order'] ?? null) === null && is_string($response['offer_id'] ?? null) && is_string($response['terms_sha256'] ?? null)
                && ($scope['offer'] === null || $scope['offer'] === $response['offer_id'])
                && ($scope['terms_sha256'] === null || $scope['terms_sha256'] === $response['terms_sha256'])
                && ($claims['offer'] ?? null) === $response['offer_id']
                && ($claims['terms_sha256'] ?? null) === $response['terms_sha256'], 409, 'tenant_billing_delivery_binding_mismatch');
        } else {
            abort_unless(($response['order']['id'] ?? null) === $scope['order']
                && ($scope['offer'] === null || ($claims['offer'] ?? null) === $scope['offer'])
                && ($scope['terms_sha256'] === null || ($claims['terms_sha256'] ?? null) === $scope['terms_sha256']),
                409, 'tenant_billing_delivery_binding_mismatch');
        }

        $now = time();
        abort_unless(is_string($claims['offer'] ?? null) && CommunityCommerceProtocol::installationId($claims['offer'])
            && is_int($claims['not_before'] ?? null) && is_int($claims['expires_at'] ?? null)
            && $claims['not_before'] <= $now && $claims['expires_at'] > $now
            && $claims['not_before'] > 0 && $claims['expires_at'] - $claims['not_before'] <= 300
            && is_string($claims['source_sha'] ?? null) && preg_match('/\A[a-f0-9]{40}\z/', $claims['source_sha']),
            409, 'tenant_billing_delivery_offer_invalid');

        foreach (['terms_sha256', 'manifest_sha256', 'payload_sha256', 'platform_package_sha256'] as $field) {
            abort_unless(is_string($claims[$field] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $claims[$field]), 409, 'tenant_billing_delivery_offer_invalid');
        }
    }

    public static function key(string $installation, string $mode, string $tenant): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::PURPOSE.':'.Scope::json([$installation, $mode, $tenant, BillingPurchase::PRODUCT]))->toString();
    }

    /** @param  array<string, mixed>  $body */
    public static function message(array $body, string $time, string $nonce): string
    {
        ksort($body, SORT_STRING);

        return implode("\n", [self::PURPOSE, 'POST', self::PATH, Scope::json($body), $time, $nonce]);
    }
}
