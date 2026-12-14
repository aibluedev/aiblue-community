<?php

namespace App\Platform\Products;

use App\Contracts\HostedProductAccess;
use App\Contracts\HostedStorefront;
use App\Models\User;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Route;

final class Storefront
{
    public function hostedTier(): ?string
    {
        $tenant = app(TenantContext::class)->tenantId();

        return app()->bound(HostedStorefront::class)
            ? app(HostedStorefront::class)->tierForTenant($tenant)
            : null;
    }

    public function activeHostedTier(): ?string
    {
        return app()->bound(HostedProductAccess::class)
            ? app(HostedProductAccess::class)->activePlanForTenant(app(TenantContext::class)->tenantId())
            : null;
    }

    public function installationOperator(?User $user): bool
    {
        return (bool) ($user?->isActive() && $user->is_operator && $user->two_factor_confirmed_at);
    }

    /** @return array{marketplace:?string,plans:?string} */
    public function navigation(?User $user, ?string $workspace = null): array
    {
        $operator = $this->installationOperator($user);
        if ($workspace === null) {
            return ['marketplace' => $operator ? '/extensions' : null, 'plans' => null];
        }

        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);
        $tenant = $context->tenantId();
        if ($this->hostedTier() !== null) {
            return ['marketplace' => null, 'plans' => '/extensions?'.http_build_query(['tenant_id' => $tenant, 'workspace_id' => $workspace])];
        }

        return [
            'marketplace' => $operator && $context->canManage() ? '/extensions' : null,
            'plans' => Route::has('operator-billing.home') ? '/tenants/'.$tenant.'/workspaces/'.$workspace.'/billing/plan' : null,
        ];
    }

    public function assertIndependentBilling(): void
    {
        abort_if($this->hostedTier() !== null, 403, 'operator_billing_not_available_for_hosted_workspace');
    }
}
