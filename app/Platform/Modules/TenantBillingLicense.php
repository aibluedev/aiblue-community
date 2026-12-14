<?php

namespace App\Platform\Modules;

use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Public verification/authorization profile; it cannot issue a commercial right. */
final class TenantBillingLicense
{
    public const PURPOSE = 'tenant-module-purchase-v2';

    public const CONTRACT = 'aiblue.qualified-billing-tenant.v1';

    public static function assertHostReady(): void
    {
        $module = config('official_modules.compiled', [])[BillingPurchase::PRODUCT] ?? [];
        $installed = DB::table('official_module_states')->where('id', BillingPurchase::PRODUCT)->first();
        abort_unless(config('official_modules.tenant_billing_enabled') === true
            && ($module['id'] ?? null) === BillingPurchase::PRODUCT && ($module['version'] ?? null) === ModuleMetadata::BILLING_VERSION
            && $installed?->version === ModuleMetadata::BILLING_VERSION, 409, 'tenant_billing_host_not_ready');
    }

    /** The independent updater can add Billing to an enabled, clean host. */
    public static function needsFirstDelivery(): bool
    {
        return config('official_modules.tenant_billing_enabled') === true
            && ! isset(config('official_modules.compiled', [])[BillingPurchase::PRODUCT])
            && ! DB::table('official_module_states')->where('id', BillingPurchase::PRODUCT)->exists();
    }

    public static function authorizeAdministrator(?string $workspace = null): void
    {
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        if ($workspace !== null) {
            $context->authorizeWorkspace($workspace);
        }
        $user = auth()->user();
        abort_unless($user?->isActive() && $user->id === $context->userId()
            && $user->two_factor_confirmed_at !== null, 403, 'tenant_billing_authentication_required');
        AuthenticationSettings::recent();
    }
}
