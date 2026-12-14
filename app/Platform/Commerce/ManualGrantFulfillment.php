<?php

namespace App\Platform\Commerce;

/** Safe discovery projection. It conveys no entitlement proof, package URL or install authority. */
final class ManualGrantFulfillment
{
    public const PATH = '/official-store/manual-fulfillment/v1';

    public const PROOF_PATH = self::PATH.'/proof';

    public const SCHEMA = 'aiblue.community-manual-fulfillment.v1';

    public static function query(string $installation, string $tenant, string $workspace): string
    {
        return 'installation='.$installation.'&tenant='.$tenant.'&workspace='.$workspace;
    }

    public static function message(string $query, string $time, string $nonce): string
    {
        return implode("\n", [self::SCHEMA, 'GET', self::PATH, $query, $time, $nonce]);
    }

    public static function proofMessage(string $query, string $time, string $nonce): string
    {
        return implode("\n", [self::SCHEMA, 'GET', self::PROOF_PATH, $query, $time, $nonce]);
    }

    /**
     * @param  list<mixed>  $grants
     * @return list<array<string, mixed>>
     */
    public static function project(array $grants, string $installation, string $tenant, string $workspace, int $now): array
    {
        $visible = [];
        foreach ($grants as $grant) {
            if (! is_array($grant) || ($grant['installation_id'] ?? null) !== $installation
                || ($grant['tenant_id'] ?? null) !== $tenant || ($grant['workspace_id'] ?? null) !== $workspace
                || ! is_string($id = $grant['grant_id'] ?? null) || ! CommunityCommerceProtocol::installationId($id)
                || ! is_string($sku = $grant['product_id'] ?? null) || ! preg_match('/\Aofficial\.[a-z0-9._-]{1,100}\z/', $sku)
                || ! is_string($version = $grant['version'] ?? null) || ! preg_match('/\A[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}\z/', $version)
                || ! in_array($state = $grant['state'] ?? null, ['issued', 'revocation_pending', 'revoked'], true)
                || ! is_int($start = $grant['not_before'] ?? null) || $start <= 0 || ! array_key_exists('expires_at', $grant)
                || (($end = $grant['expires_at']) !== null && (! is_int($end) || $end <= $start))) {
                continue;
            }

            $subject = ['grant_id' => $id, 'installation_id' => $installation, 'tenant_id' => $tenant,
                'workspace_id' => $workspace, 'product_id' => $sku, 'version' => $version];
            $binding = $grant['first_delivery'] ?? null;
            $delivery = 'pending';
            $activation = 'unobserved';
            if ($state === 'issued' && $start <= $now && ($end === null || $end > $now)
                && in_array($observedDelivery = $grant['delivery_status'] ?? null, ['available', 'delivered'], true)
                && self::completeBinding($binding, $subject)) {
                $delivery = $observedDelivery;
                if ($delivery === 'delivered' && in_array($grant['activation_status'] ?? null, ['inactive', 'active'], true)) {
                    $activation = $grant['activation_status'];
                }
            }

            $visible[] = [...$subject, 'state' => $state,
                'not_before' => $start, 'expires_at' => $end,
                'updates_until' => is_int($updates = $grant['updates_until'] ?? null) && $updates >= $start ? $updates : null,
                'delivery_status' => $delivery,
                'activation_status' => $activation, 'first_delivery' => $delivery === 'pending' ? null : [...$subject,
                    'manifest_sha256' => $binding['manifest_sha256'], 'payload_sha256' => $binding['payload_sha256'],
                    'authorization_sha256' => $binding['authorization_sha256'],
                ]];
        }

        return $visible;
    }

    /**
     * @param  array<string, string>  $subject
     *
     * @phpstan-assert-if-true array{manifest_sha256: string, payload_sha256: string, authorization_sha256: string} $binding
     */
    private static function completeBinding(mixed $binding, array $subject): bool
    {
        if (! is_array($binding)) {
            return false;
        }
        foreach ($subject as $key => $value) {
            if (($binding[$key] ?? null) !== $value) {
                return false;
            }
        }
        foreach (['manifest_sha256', 'payload_sha256', 'authorization_sha256'] as $key) {
            if (! is_string($binding[$key] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $binding[$key])) {
                return false;
            }
        }

        return true;
    }
}
