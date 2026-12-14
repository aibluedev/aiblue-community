<?php

namespace App\Platform\Commerce;

use App\Contracts\CommunityCommerceAuthority;
use App\Platform\Modules\BillingLicenseDelivery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class CommunityCommerceEnrollment
{
    private const OFFICIAL_CENTRAL = 'https://platform.aiblue.dev';

    public function origin(): ?string
    {
        $configured = config('official_modules.commerce_origin');
        if ($configured !== null) {
            return is_string($configured) && BillingLicenseDelivery::validOrigin($configured)
                ? $configured : null;
        }

        // Earlier clean installers provisioned the identity but did not pin a store.
        // Apply may upgrade that runtime without editing its private configuration.
        $directory = config('installer.path');
        $installation = config('ai.installation_id');
        $site = config('app.url');
        if (! app()->environment('production')
            || (defined('AIBLUE_FULL_PACKAGED_RUNTIME') && AIBLUE_FULL_PACKAGED_RUNTIME === true)
            || app()->bound(CommunityCommerceAuthority::class)
            || ! is_string($installation) || ! CommunityCommerceProtocol::installationId($installation)
            || ! is_string($site) || ! str_starts_with($site, 'https://') || ! CommunityCommerceProtocol::installationOrigin($site)
            || ! is_string($directory) || ! is_file($directory.'/sealed') || is_link($directory.'/sealed')
            || config('official_modules.delivery_key_file') !== $directory.'/commerce-delivery.key') {
            return null;
        }

        return self::OFFICIAL_CENTRAL;
    }

    /** @return array{status:'pending'|'verified',enrollment_id:string,pairing_available?:bool} */
    public function stage(CommunityDeliveryIdentity $identity, ?string $store = null): array
    {
        $store ??= $this->origin();
        $installation = config('ai.installation_id');
        $origin = config('app.url');
        abort_unless(is_string($store) && BillingLicenseDelivery::validOrigin($store)
            && is_string($installation) && CommunityCommerceProtocol::installationId($installation)
            && is_string($origin) && CommunityCommerceProtocol::installationOrigin($origin), 503, 'commerce_enrollment_unavailable');

        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $key = $identity->key();
        try {
            $publicKey = base64_encode(sodium_crypto_sign_publickey_from_secretkey($key));
            $message = CommunityCommerceProtocol::enrollmentMessage($installation, $origin, $publicKey, $time, $nonce);
            $signature = base64_encode(sodium_crypto_sign_detached($message, $key));
        } finally {
            sodium_memzero($key);
        }

        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(8)->withOptions(['allow_redirects' => false])
                ->withHeaders(['X-AiBlue-Time' => $time, 'X-AiBlue-Nonce' => $nonce, 'X-AiBlue-Signature' => $signature])
                ->post($store.CommunityCommerceProtocol::ENROLLMENT, ['installation' => $installation, 'origin' => $origin, 'delivery_key' => $publicKey]);
        } catch (ConnectionException) {
            abort(503, 'commerce_enrollment_unavailable');
        }
        $status = match ($response->status()) {
            200 => 'verified',
            202 => 'pending',
            default => null,
        };
        abort_unless($status !== null && $response->json('status') === $status
            && is_string($id = $response->json('enrollment_id')) && CommunityCommerceProtocol::installationId($id), 503, 'commerce_enrollment_unavailable');

        return ['status' => $status, 'enrollment_id' => $id]
            + ($response->json('pairing_available', true) === true ? [] : ['pairing_available' => false]);
    }
}
