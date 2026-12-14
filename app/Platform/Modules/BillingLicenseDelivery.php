<?php

namespace App\Platform\Modules;

use App\Platform\AI\ProjectAccess;
use App\Platform\Identity\AuthenticationSettings;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A Commerce receipt can supply an existing signed right, never authority to install code. */
final class BillingLicenseDelivery
{
    public static function message(string $installation, string $order, int $time, string $nonce): string
    {
        return "aiblue-billing-license-v1:$installation:$order:$time:$nonce";
    }

    public function claim(string $order, string $workspace, string $project): bool
    {
        AuthenticationSettings::authorize();
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $rights = app(ModuleRights::class);
        $version = ModuleMetadata::BILLING_VERSION;
        try {
            $rights->assertAllowed('official.billing', $version, $workspace, $project);

            return true;
        } catch (HttpException $error) {
            abort_unless($error->getMessage() === 'module_license_required', $error->getStatusCode(), $error->getMessage());
        }

        $proof = app(PurchasedLicenseDelivery::class)->fetch($order);
        if ($proof === null) {
            return false;
        }
        $rights->import($proof, 'official.billing', $version, $workspace, $project, purchasedBilling: true);

        return true;
    }

    public function claimMaintenance(string $order, string $workspace, string $project): bool
    {
        AuthenticationSettings::authorize();
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $proof = app(PurchasedLicenseDelivery::class)->fetch($order, BillingPurchase::MAINTENANCE);
        if ($proof === null) {
            return false;
        }
        app(ModuleRights::class)->importBillingMaintenance($proof, $workspace, $project);

        return true;
    }

    public static function validOrigin(string $origin): bool
    {
        return preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $origin) === 1
            || (app()->environment('local', 'testing') && preg_match('~\Ahttp://localhost:[0-9]{1,5}\z~', $origin) === 1);
    }
}
