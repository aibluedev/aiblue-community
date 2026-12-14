<?php

namespace App\Http\Controllers\Settings;

use App\Contracts\CommunityCommerceAuthority;
use App\Platform\Commerce\CommunityManualGrantDiscovery;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleRights;
use App\Platform\Modules\PurchasedLicenseDelivery;
use App\Platform\Modules\TenantModuleLicenses;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class TenantModuleAssignmentController
{
    public function claim(string $tenant, string $product, string $order, PurchasedLicenseDelivery $delivery, TenantModuleLicenses $licenses): JsonResponse
    {
        app(TenantContext::class)->authorizeAdmin();
        abort_if(app(Storefront::class)->hostedTier() !== null, 403);
        abort_unless(TenantModuleLicenses::supportsPurchase($product), 404);
        abort_if($product === BillingPurchase::PRODUCT, 403, 'tenant_billing_workspace_claim_required');
        $proof = $delivery->fetch($order, $product);
        $status = $proof === null ? 'pending' : $licenses->receive($proof, $product, $order);

        return response()->json(['status' => $status], $proof === null ? 202 : 200)->header('Cache-Control', 'private, no-store');
    }

    public function manualFulfillment(string $tenant, string $workspace, CommunityManualGrantDiscovery $discovery): JsonResponse
    {
        $this->authorizeManualScope($workspace);

        return response()->json($discovery->lookup($tenant, $workspace))->header('Cache-Control', 'private, no-store');
    }

    public function receiveManualBilling(Request $request, string $tenant, string $workspace, string $grant, CommunityManualGrantDiscovery $discovery, ModuleRights $rights): JsonResponse
    {
        $this->authorizeManualScope($workspace);
        abort_unless($request->all() === [], 422);
        $delivery = $discovery->billingProof($tenant, $workspace, $grant);
        if ($delivery === null) {
            return response()->json(['status' => 'pending'], 202)->header('Cache-Control', 'private, no-store');
        }
        $rights->receiveManualBilling($delivery['proof'], $workspace, $grant, $delivery['not_before'], $delivery['expires_at']);

        return response()->json(['status' => 'recorded'])->header('Cache-Control', 'private, no-store');
    }

    public function index(string $tenant, string $workspace, TenantModuleLicenses $licenses): \Inertia\Response
    {
        $rows = $licenses->listing($workspace);
        $scope = ['tenant_id' => $tenant, 'workspace_id' => $workspace];

        return Inertia::render('extensions/access', [
            'licenses' => $rows,
            'manualFulfillmentHref' => app(TenantContext::class)->canManage() && ! app()->bound(CommunityCommerceAuthority::class)
                ? route('extensions.manual-fulfillment', ['tenant' => $tenant, 'workspace' => $workspace], false) : null,
            'workspace' => DB::table('workspaces')->where(['id' => $workspace, 'tenant_id' => $tenant])->firstOrFail(['id', 'name', 'tenant_id']),
            'projects' => DB::table('ai_projects')->where($scope)
                ->whereRaw('public.platform_project_role(tenant_id,workspace_id,id) is not null')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function __invoke(Request $request, string $tenant, string $workspace, string $product, TenantModuleLicenses $licenses): Response
    {
        $data = $request->validate(['enabled' => 'required|boolean', 'project_id' => 'present|nullable|uuid']);
        $licenses->assign($product, $workspace, $data['project_id'], (bool) $data['enabled']);

        return response()->noContent();
    }

    private function authorizeManualScope(string $workspace): void
    {
        AuthenticationSettings::authorize();
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);
        $context->authorizeAdmin();
        abort_if(app(Storefront::class)->hostedTier() !== null || app()->bound(CommunityCommerceAuthority::class), 404);
    }
}
