<?php

namespace App\Platform\Modules;

use App\Platform\AI\CoreEntitlements;
use App\Platform\AI\Operator;
use App\Platform\AI\ProjectAccess;
use App\Platform\Commerce\CommunityCommerceEnrollment;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Products\ProductCatalog;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Receives existing signed rights; never creates a payment, installs code or activates a project. */
final class PurchasedLicenseDelivery
{
    public static function message(string $installation, string $order, string $product, int $time, string $nonce): string
    {
        return "aiblue-purchased-license-v1:$installation:$order:$product:$time:$nonce";
    }

    public static function sign(string $message): ?string
    {
        try {
            $key = app(CommunityDeliveryIdentity::class)->key();
        } catch (HttpException) {
            return null;
        }

        try {
            return base64_encode(sodium_crypto_sign_detached($message, $key));
        } finally {
            sodium_memzero($key);
        }
    }

    public function claimCore(string $order, string $plan, string $workspace): bool
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($workspace);
        abort_if(app(Storefront::class)->hostedTier() !== null, 403);
        abort_unless(in_array($plan, ProductCatalog::CORE, true), 404);

        $proof = $this->fetch($order, $plan);
        if ($proof === null) {
            return false;
        }
        app(CoreEntitlements::class)->importPurchased($workspace, $proof, $plan);

        return true;
    }

    public function claimModule(string $order, string $product, string $workspace, string $project): bool
    {
        AuthenticationSettings::authorize();
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        abort_if(app(Storefront::class)->hostedTier() !== null, 403);
        $version = LifetimeModuleProducts::PRODUCTS[$product]['version'] ?? null;
        abort_unless($version !== null, 404);
        $proof = $this->fetch($order, $product);
        if ($proof === null) {
            return false;
        }
        if ((app(ModuleRights::class)->verifiedPayload($proof)['product'] ?? null) === TenantModuleLicenses::PURPOSE) {
            return app(TenantModuleLicenses::class)->receive($proof, $product, $order) === 'imported';
        }
        app(ModuleRights::class)->import($proof, $product, $version, $workspace, $project, purchasedLifetime: true);

        return true;
    }

    /** A null product preserves the existing sandbox Billing protocol. */
    public function fetch(string $order, ?string $product = null): ?string
    {
        abort_unless($product === null || in_array($product, ProductCatalog::CORE, true) || $product === BillingPurchase::MAINTENANCE || isset(LifetimeModuleProducts::PRODUCTS[$product]), 404);
        $unavailable = $product === null ? 'billing_license_delivery_unavailable' : 'purchased_license_delivery_unavailable';
        $origin = app(CommunityCommerceEnrollment::class)->origin();
        $installation = config('ai.installation_id');
        abort_unless($origin !== null && is_string($installation)
            && Str::isUuid($installation) && Str::isUuid($order), 503, $unavailable);
        $time = time();
        $nonce = bin2hex(random_bytes(16));
        $message = $product === null ? BillingLicenseDelivery::message($installation, $order, $time, $nonce)
            : self::message($installation, $order, $product, $time, $nonce);
        $signature = self::sign($message);
        abort_unless($signature !== null, 503, $unavailable);

        $path = match (true) {
            $product === null => '/official-store/delivery/billing',
            $product === BillingPurchase::MAINTENANCE => '/official-store/delivery/billing-maintenance',
            in_array($product, ProductCatalog::CORE, true) => '/official-store/delivery/core/'.$product,
            default => '/official-store/delivery/module/'.$product,
        };
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(8)->withOptions(['allow_redirects' => false])
                ->post($origin.$path, [
                    'installation' => $installation, 'order' => $order, 'time' => $time,
                    'nonce' => $nonce, 'signature' => $signature,
                ]);
        } catch (ConnectionException) {
            abort(503, $unavailable);
        }
        if ($response->status() === 202) {
            return null;
        }
        $proof = $response->json('proof');
        abort_unless($response->ok() && is_string($proof) && strlen($proof) <= 65536, 502, $unavailable);

        return $proof;
    }
}
