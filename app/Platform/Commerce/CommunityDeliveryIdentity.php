<?php

namespace App\Platform\Commerce;

use RuntimeException;

final class CommunityDeliveryIdentity
{
    /** Called by the browser installer while it owns the bootstrap lock. */
    public function prepare(): void
    {
        $path = config('installer.path').'/commerce-delivery.key';
        if (config('official_modules.delivery_key_file') !== $path) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            $key = $this->key();
            sodium_memzero($key);

            return;
        }
        $pair = sodium_crypto_sign_keypair();
        $private = sodium_crypto_sign_secretkey($pair);
        sodium_memzero($pair);
        $encoded = base64_encode($private);
        sodium_memzero($private);
        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $stream = fopen($temporary, 'x');
        if ($stream === false) {
            throw new RuntimeException('commerce_delivery_identity_unavailable');
        }
        try {
            if (! chmod($temporary, 0600) || fwrite($stream, $encoded) !== strlen($encoded)
                || ! fflush($stream) || ! fsync($stream) || ! rename($temporary, $path)) {
                throw new RuntimeException('commerce_delivery_identity_unavailable');
            }
        } finally {
            sodium_memzero($encoded);
            fclose($stream);
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @return non-empty-string */
    public function key(string $unavailable = 'commerce_delivery_identity_unavailable'): string
    {
        $file = config('official_modules.delivery_key_file');
        abort_unless(is_string($file), 503, $unavailable);
        $path = realpath($file);
        abort_unless($path && ! is_link($file) && is_file($path)
            && ! str_starts_with($path, realpath(public_path()).'/')
            && (! str_starts_with($path, realpath(base_path()).'/') || $path === realpath(storage_path()).'/app/installer/commerce-delivery.key')
            && (fileperms($path) & 0077) === 0 && filesize($path) <= 128, 503, $unavailable);
        $key = base64_decode(trim((string) file_get_contents($path)), true);
        abort_unless(is_string($key) && $key !== '' && strlen($key) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 503, $unavailable);

        return $key;
    }
}
