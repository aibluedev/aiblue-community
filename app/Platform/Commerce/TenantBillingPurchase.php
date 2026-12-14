<?php

namespace App\Platform\Commerce;

use App\Platform\Modules\BillingLicenseDelivery;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleRights;
use App\Platform\Modules\TenantBillingLicense;
use App\Platform\Modules\TenantModuleLicenses;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Updates\HostUpdates;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Public client only. The installation never creates a price, license or payment proof. */
final class TenantBillingPurchase
{
    /** @return array<string, mixed> */
    public function request(string $workspace, string $action, ?string $order = null, ?string $offer = null, ?string $terms = null): array
    {
        TenantBillingLicense::authorizeAdministrator($workspace);
        $changesOrder = in_array($action, ['start', 'checkout', 'token'], true);
        $firstDelivery = false;
        if ($changesOrder) {
            app(Storefront::class)->assertIndependentBilling();
            $firstDelivery = TenantBillingLicense::needsFirstDelivery();
            if (! $firstDelivery) {
                TenantBillingLicense::assertHostReady();
            }
        }
        $context = app(TenantContext::class);
        $installation = config('ai.installation_id');
        $origin = config('official_modules.commerce_origin');
        $mode = config('official_modules.commerce_catalog_mode');
        abort_unless(is_string($installation) && Str::isUuid($installation) && is_string($origin)
            && BillingLicenseDelivery::validOrigin($origin) && in_array($mode, ['sandbox', 'live'], true), 503, 'tenant_billing_store_unavailable');
        abort_unless(in_array($action, ['review', 'start', 'status', 'checkout', 'token', 'proof'], true)
            && ($order === null || Str::isUuid($order)) && ($offer === null || Str::isUuid($offer))
            && ($terms === null || preg_match('/\A[a-f0-9]{64}\z/', $terms)), 422);
        $subject = hash('sha256', TenantBillingProtocol::PURPOSE.':'.$installation.':'.$context->tenantId().':'.$context->userId());
        $body = ['installation' => $installation, 'tenant' => $context->tenantId(), 'workspace' => $workspace,
            'buyer_subject' => $subject, 'mode' => $mode, 'action' => $action, 'order' => $order,
            'offer' => $offer, 'terms_sha256' => $terms,
            'request_key' => TenantBillingProtocol::key($installation, $mode, $context->tenantId())];
        $existingOrder = $firstDelivery ? $this->admitFirstDelivery($origin, $body) : null;
        $data = $existingOrder ?? $this->exchange($origin, $body);

        if ($action === 'review' && ($data['order'] ?? null) === null) {
            app(Storefront::class)->assertIndependentBilling();
            if (TenantBillingLicense::needsFirstDelivery()) {
                TenantBillingProtocol::assertFirstDeliveryOffer($body, $data);
            } else {
                TenantBillingLicense::assertHostReady();
            }
        }

        if (is_array($data['order'] ?? null) && app(Storefront::class)->hostedTier() !== null) {
            $data['order']['checkout_url'] = null;
            $data['order']['embedded_checkout'] = false;
            $data['order']['checkout_delivery_unavailable'] = in_array($data['order']['state'] ?? null, ['queued', 'checkout_open'], true);
        }

        unset($data['first_delivery_offer']);
        if ($action !== 'proof') {
            unset($data['proof'], $data['installation_approval'], $data['independent_artifacts']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function admitFirstDelivery(string $origin, array $body): ?array
    {
        $starting = $body['action'] === 'start';
        abort_unless(($starting && $body['order'] === null && $body['offer'] !== null && $body['terms_sha256'] !== null)
            || (! $starting && $body['order'] !== null), 422);

        $read = [...$body, 'action' => $starting ? 'review' : 'status', 'offer' => null, 'terms_sha256' => null];
        $response = $this->exchange($origin, $read);
        if ($starting && ($response['order'] ?? null) !== null) {
            // A retry can recover a queued order using its own signed admission.
            // The pre-order admission is intentionally unavailable after creation.
            $order = $response['order']['id'] ?? null;
            abort_unless(is_string($order) && Str::isUuid($order), 409, 'tenant_billing_delivery_binding_mismatch');
            $status = $this->exchange($origin, [...$read, 'action' => 'status', 'order' => $order]);
            TenantBillingProtocol::assertFirstDeliveryOffer([...$body, 'order' => $order], $status);

            return $status;
        }

        TenantBillingProtocol::assertFirstDeliveryOffer($body, $response);

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function exchange(string $origin, array $body): array
    {
        $key = app(CommunityDeliveryIdentity::class)->key();
        try {
            $time = (string) time();
            $nonce = bin2hex(random_bytes(16));
            $signature = base64_encode(sodium_crypto_sign_detached(TenantBillingProtocol::message($body, $time, $nonce), $key));
        } finally {
            sodium_memzero($key);
        }
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(15)->withOptions(['allow_redirects' => false])
                ->withHeaders(['X-AiBlue-Time' => $time, 'X-AiBlue-Nonce' => $nonce, 'X-AiBlue-Signature' => $signature])
                ->post($origin.TenantBillingProtocol::PATH, $body);
        } catch (ConnectionException) {
            // The central operation remains authoritative. A later status read must recover it.
            abort(503, 'tenant_billing_operation_pending_review');
        }
        abort_unless($response->successful(), in_array($response->status(), [403, 404, 409, 422, 503], true) ? $response->status() : 502,
            'tenant_billing_store_unavailable');
        $data = $response->json();
        abort_unless(is_array($data), 502, 'tenant_billing_store_unavailable');

        return $data;
    }

    public function claim(string $workspace, string $order, bool $renewal = false): string
    {
        $result = $this->request($workspace, 'proof', $order);
        $proof = $result['proof'] ?? null;
        abort_unless($proof === null || (is_string($proof) && strlen($proof) <= 65536), 502);

        if ($proof === null) {
            return 'pending';
        }
        $licenses = app(TenantModuleLicenses::class);
        if ($renewal) {
            $current = $licenses->billingIdentity();
            abort_unless($current['order_id'] === $order && ! $current['revoked']
                && $current['not_before'] <= time() && TenantBillingLicense::needsFirstDelivery()
                && app(ModuleRights::class)->verifiedPayload($proof) == $current
                && isset($result['installation_approval'], $result['independent_artifacts']),
                409, 'billing_delivery_renewal_binding_invalid');
            app(BillingDeliveryOutbox::class)->publish($result, $order, $workspace, renewal: true);

            return 'renewed';
        }
        $status = $licenses->receive($proof, BillingPurchase::PRODUCT, $order);
        if ($status === 'imported' && isset($result['installation_approval'], $result['independent_artifacts'])) {
            app(BillingDeliveryOutbox::class)->publish($result, $order, $workspace);
            if (auth()->user()?->is_operator) {
                app(HostUpdates::class)->request('check', app(TenantContext::class)->userId());
            }
        }

        return $status;
    }
}
