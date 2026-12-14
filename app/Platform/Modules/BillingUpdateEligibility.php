<?php

namespace App\Platform\Modules;

/** Consumes a descriptor only after the host verifies its signed payload binding. */
final class BillingUpdateEligibility
{
    /** @param array<string,mixed> $descriptor */
    public function assertAllowed(array $descriptor): void
    {
        abort_unless(count($descriptor) === 4
            && array_diff(array_keys($descriptor), ['sku', 'version', 'published_at', 'payload_sha256']) === []
            && ($descriptor['sku'] ?? null) === BillingPurchase::PRODUCT
            && is_string($descriptor['version'] ?? null) && strlen($descriptor['version']) <= 64
            && preg_match('/\A(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\z/', $descriptor['version'])
            && is_int($descriptor['published_at'] ?? null) && $descriptor['published_at'] > 0 && $descriptor['published_at'] <= time()
            && is_string($descriptor['payload_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $descriptor['payload_sha256']),
            403, 'billing_update_descriptor_invalid');

        $evidence = app(ModuleRights::class)->billingUpdateEvidence();
        $base = $evidence['grant'];
        // Every new payload identity requires a paid publication window, even
        // when the module version is unchanged. Only the host's retained signed
        // recovery record may identify an already accepted original package.
        abort_unless($base['schema_version'] === 3, 403, 'billing_update_not_licensed');
        $published = $descriptor['published_at'];
        if ($published >= $base['not_before'] && $published < $base['updates_until']) {
            return;
        }
        foreach ($evidence['maintenance'] as $window) {
            if ($published >= $window['starts_at'] && $published < $window['expires_at']) {
                return;
            }
        }
        abort(403, 'billing_update_outside_window');
    }
}
