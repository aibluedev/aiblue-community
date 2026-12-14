<?php

namespace App\Platform\Commerce;

use App\Platform\Modules\BillingFirstDeliveryEligibility;
use App\Platform\Modules\ModuleRights;
use App\Platform\Tenancy\TenantContext;
use RuntimeException;

/** Private transfer to the host updater, before its independent installation guards. */
final class BillingDeliveryOutbox
{
    private const MAX_BYTES = 245760;

    private const DELIVERY = 'pending.json';

    private const RENEWAL = 'renewal.json';

    /** @param  array<string, mixed>  $delivery */
    public function publish(array $delivery, string $order, string $workspace, bool $renewal = false): void
    {
        $approval = $delivery['installation_approval'] ?? null;
        $artifacts = $delivery['independent_artifacts'] ?? null;
        abort_unless(is_string($approval) && strlen($approval) <= 8192 && is_array($artifacts), 502,
            'tenant_billing_delivery_unavailable');
        $rights = app(ModuleRights::class);
        $claims = $rights->verifiedPayload($approval);
        $now = time();
        abort_unless(($claims['purpose'] ?? null) === BillingFirstDeliveryEligibility::PAID_PURPOSE
            && ($claims['installation_id'] ?? null) === config('ai.installation_id')
            && ($claims['tenant_id'] ?? null) === app(TenantContext::class)->tenantId()
            && ($claims['workspace_id'] ?? null) === $workspace
            && ($claims['order_id'] ?? null) === $order
            && ($claims['purchase_proof'] ?? null) === $delivery['proof']
            && is_int($claims['authorization_not_before'] ?? null)
            && is_int($claims['authorization_expires_at'] ?? null)
            && $claims['authorization_not_before'] > 0 && $claims['authorization_not_before'] <= $now
            && $claims['authorization_expires_at'] > $now
            && $claims['authorization_expires_at'] - $claims['authorization_not_before'] <= 300,
            502, 'tenant_billing_delivery_unavailable');

        $body = json_encode(['installation_approval' => $approval, 'independent_artifacts' => $artifacts], JSON_THROW_ON_ERROR);
        abort_unless(strlen($body) <= self::MAX_BYTES, 502, 'tenant_billing_delivery_unavailable');

        $directory = $this->directory();
        if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException('billing_delivery_outbox_unavailable');
        }
        $this->assertPrivateDirectory($directory);
        if ($renewal) {
            $this->publishRenewal($directory, $body, $artifacts, $claims, $rights);
        } else {
            $this->write($directory, self::DELIVERY, $body);
        }
    }

    /** @param array<string, mixed> $artifacts
     * @param  array<string, mixed>  $claims
     */
    private function publishRenewal(string $directory, string $body, array $artifacts, array $claims, ModuleRights $rights): void
    {
        $path = $directory.'/.renewal.lock';
        $lock = is_link($path) ? false : @fopen($path, 'c+b');
        if (! is_resource($lock)) {
            throw new RuntimeException('billing_delivery_outbox_unavailable');
        }
        try {
            if (! chmod($path, 0600) || ! flock($lock, LOCK_EX)) {
                throw new RuntimeException('billing_delivery_outbox_unavailable');
            }
            $prior = $this->read();
            $original = $prior === null ? null : json_decode($prior, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(is_array($original) && is_string($original['installation_approval'] ?? null)
                && ($original['independent_artifacts'] ?? null) === $artifacts,
                409, 'billing_delivery_renewal_binding_invalid');
            $old = $rights->verifiedPayload($original['installation_approval']);
            abort_unless($this->sameApproval($old, $claims) && $this->newerWindow($old, $claims),
                409, 'billing_delivery_renewal_binding_invalid');

            $latest = $this->read(true);
            if ($latest !== null) {
                $stored = json_decode($latest, true, flags: JSON_THROW_ON_ERROR);
                $previous = $rights->verifiedPayload($stored['installation_approval']);
                if ($this->sameApproval($previous, $claims) && ($stored['independent_artifacts'] ?? null) === $artifacts) {
                    abort_unless($this->newerWindow($previous, $claims), 409, 'billing_delivery_renewal_binding_invalid');
                }
            }
            $this->write($directory, self::RENEWAL, $body);
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function sameApproval(array $left, array $right): bool
    {
        foreach (['authorization_not_before', 'authorization_expires_at'] as $key) {
            unset($left[$key], $right[$key]);
        }
        ksort($left);
        ksort($right);

        return $left === $right;
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $claims
     */
    private function newerWindow(array $old, array $claims): bool
    {
        return is_int($old['authorization_not_before'] ?? null)
            && is_int($old['authorization_expires_at'] ?? null)
            && $claims['authorization_not_before'] >= $old['authorization_not_before']
            && $claims['authorization_expires_at'] >= $old['authorization_expires_at'];
    }

    private function write(string $directory, string $filename, string $body): void
    {
        $pending = $directory.'/.'.bin2hex(random_bytes(16));
        $stream = @fopen($pending, 'xb');
        if (! is_resource($stream)) {
            throw new RuntimeException('billing_delivery_outbox_unavailable');
        }
        try {
            if (! chmod($pending, 0600) || fwrite($stream, $body) !== strlen($body) || ! fflush($stream) || ! fsync($stream)
                || ! @rename($pending, $directory.'/'.$filename)) {
                throw new RuntimeException('billing_delivery_outbox_unavailable');
            }
        } finally {
            fclose($stream);
            if (is_file($pending)) {
                unlink($pending);
            }
        }
    }

    public function read(bool $renewal = false): ?string
    {
        $directory = $this->directory();
        if (! file_exists($directory) && ! is_link($directory)) {
            return null;
        }
        $this->assertPrivateDirectory($directory);
        $path = $directory.'/'.($renewal ? self::RENEWAL : self::DELIVERY);
        if (! file_exists($path) && ! is_link($path)) {
            return null;
        }
        $stat = lstat($path);
        if (! is_array($stat) || ($stat['mode'] & 0170077) !== 0100000
            || $stat['size'] > self::MAX_BYTES || $stat['size'] < 1) {
            throw new RuntimeException('billing_delivery_outbox_invalid');
        }
        $stream = @fopen($path, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('billing_delivery_outbox_invalid');
        }
        try {
            $opened = fstat($stream);
            $body = stream_get_contents($stream, self::MAX_BYTES + 1);
            if (! is_array($opened) || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']
                || ! is_string($body) || strlen($body) !== $stat['size']) {
                throw new RuntimeException('billing_delivery_outbox_invalid');
            }

            return $body;
        } finally {
            fclose($stream);
        }
    }

    private function directory(): string
    {
        return storage_path('app/installer/billing-first-delivery');
    }

    private function assertPrivateDirectory(string $directory): void
    {
        $stat = lstat($directory);
        if (! is_array($stat) || ($stat['mode'] & 0170077) !== 0040000) {
            throw new RuntimeException('billing_delivery_outbox_invalid');
        }
    }
}
