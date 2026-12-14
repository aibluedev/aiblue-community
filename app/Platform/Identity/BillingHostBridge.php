<?php

namespace App\Platform\Identity;

use App\Contracts\BillingHost;
use App\Contracts\CustomerSubscriptionAccess;
use App\Models\User;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\TenantModuleLicenses;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class BillingHostBridge implements BillingHost, CustomerSubscriptionAccess
{
    public function authorize(string $workspace, bool $administrator = false): void
    {
        $c = app(TenantContext::class);
        $c->authorizeWorkspace($workspace);
        if ($administrator) {
            $c->authorizeAdmin();
            $licenses = app(TenantModuleLicenses::class);
            if ($licenses->hasPurchase(BillingPurchase::PRODUCT)) {
                $licenses->billingIdentity();
            } else {
                AuthenticationSettings::authorize();
            }
        }
    }

    public function customer(string $workspace, int $user): array
    {
        $this->authorize($workspace);
        $c = app(TenantContext::class);
        abort_unless($user === $c->userId() || $c->canManage(), 403);
        abort_unless(DB::table('workspace_memberships')->where('tenant_id', $c->tenantId())->where('workspace_id', $workspace)->where('user_id', $user)->where('access_status', 'active')->exists(), 404);
        $member = User::findOrFail($user);
        abort_unless($member->isActive(), 403);

        return ['id' => $member->id, 'email' => $member->email];
    }

    public function plan(string $workspace, ?string $id): array
    {
        $this->authorize($workspace);
        if ($id === null) {
            return app(PlanFoundation::class)->free();
        }
        $this->authorize($workspace, true);
        foreach (app(PlanFoundation::class)->billingCatalog($workspace) as $plan) {
            if ($plan['id'] === $id) {
                return $plan;
            }
        }
        abort(404);
    }

    public function catalog(string $workspace): array
    {
        $this->authorize($workspace, true);

        return app(PlanFoundation::class)->billingCatalog($workspace);
    }

    public function capabilities(int $user, string $workspace): ?array
    {
        return null;
    }
}
