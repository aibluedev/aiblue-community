<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Modules\BillingLicenseDelivery;
use App\Platform\Modules\CounselPurchase;
use App\Platform\Modules\ExtensionsCenter;
use App\Platform\Modules\HostedProSelections;
use App\Platform\Modules\LifetimeModuleProducts;
use App\Platform\Modules\ModuleRights;
use App\Platform\Modules\PurchasedLicenseDelivery;
use App\Platform\Participation\Participation;
use App\Platform\Products\ProductCatalog;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ExtensionsController extends Controller
{
    public function index(Request $request, ExtensionsCenter $center): Response|RedirectResponse
    {
        $scope = $request->validate(['view' => ['sometimes', 'string', Rule::in(['discover', 'owned', 'access'])], 'tenant_id' => 'required_with:workspace_id,project_id,billing_order,core_order,module_order|uuid', 'workspace_id' => 'required_with:tenant_id,project_id,billing_order,core_order,module_order|uuid', 'project_id' => 'required_with:billing_order,module_order|uuid', 'billing_order' => 'sometimes|uuid|prohibits:core_order', 'core_order' => 'required_with:core_plan|uuid', 'core_plan' => 'required_with:core_order|in:core.basic,core.plus', 'module_order' => 'required_with:module_product|uuid|prohibits:billing_order,core_order', 'module_product' => ['required_with:module_order', Rule::in(array_keys(LifetimeModuleProducts::PRODUCTS))]]);
        if (! isset($scope['tenant_id'])) {
            $listing = $center->listing();
            $listing['view'] = $scope['view'] ?? 'discover';

            return Inertia::render('extensions/index', ['extensionCenter' => $listing]);
        }

        $context = app(TenantContext::class);

        return $context->run((int) $request->user()->id, $scope['tenant_id'], function () use ($scope, $center, $context, $request) {
            $workspace = $scope['workspace_id'];
            $project = $scope['project_id'] ?? null;
            $context->authorizeWorkspace($workspace);
            if ($project !== null) {
                app(Participation::class)->authorize($workspace, $project);
            }
            $storefront = app(Storefront::class);
            $navigation = $storefront->navigation($request->user(), $workspace);
            if ($storefront->hostedTier() !== null) {
                $selection = app(HostedProSelections::class)->listing();

                return Inertia::render('extensions/hosted', [
                    'workspace' => ['id' => $workspace, 'tenant_id' => $context->tenantId()],
                    'project' => $project === null ? null : ['id' => $project],
                    'plans' => array_values(array_filter(ProductCatalog::drafts(), fn ($plan) => $plan['domain'] === 'hosted')),
                    'commerceNavigation' => $navigation,
                    'activeTier' => $storefront->activeHostedTier(),
                    'hostedPro' => $selection,
                    'includedProducts' => array_map(fn ($id) => ['id' => $id, 'name' => config('official_modules.compiled')[$id]['name'] ?? $id], $selection['eligible'] ?? []),
                ]);
            }
            abort_unless($navigation['marketplace'] !== null, 403);
            $listing = $center->listing($project === null ? null : $workspace, $project);
            $listing['view'] = $scope['view'] ?? 'discover';

            $listing['billingClaim'] = isset($scope['billing_order']) && $listing['canManage']
                ? '/tenants/'.$scope['tenant_id'].'/workspaces/'.$workspace.'/projects/'.$project.'/extensions/billing-license/'.$scope['billing_order'] : null;

            if ((isset($scope['core_order']) || isset($scope['module_order'])) && session('auth.password_confirmed_at', 0) < time() - (int) config('auth.password_timeout', 10800)) {
                $request->session()->put('url.intended', $request->fullUrl());

                return redirect()->route('password.confirm');
            }
            if (isset($scope['core_order']) && $listing['canManage']) {
                $workspaceUrl = '/tenants/'.$scope['tenant_id'].'/workspaces/'.$workspace;
                $listing['coreClaim'] = $workspaceUrl.'/extensions/core-license/'.$scope['core_plan'].'/'.$scope['core_order'];
                $listing['coreRightsUrl'] = $workspaceUrl.'/core-rights';
            }

            $listing['moduleClaim'] = isset($scope['module_order']) && $listing['canManage']
                ? '/tenants/'.$scope['tenant_id'].'/workspaces/'.$workspace.'/projects/'.$project.'/extensions/module-license/'.$scope['module_product'].'/'.$scope['module_order'] : null;

            return Inertia::render('extensions/index', ['extensionCenter' => $listing, 'workspace' => $listing['workspace'], 'project' => $listing['project'], 'commerceNavigation' => $navigation]);
        });
    }

    public function changeHostedPro(Request $request, HostedProSelections $selections): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'slot' => ['required', 'integer', 'in:1,2'],
            'action' => ['required', 'in:claim,schedule,keep'],
            'product' => ['required_unless:action,keep', 'prohibited_if:action,keep', 'string', 'max:100'],
        ]);
        $selections->change($data['period'], (int) $data['slot'], $data['action'], $data['product'] ?? null);

        return response()->json(['saved' => true])->header('Cache-Control', 'private, no-store');
    }

    public function claimBillingLicense(string $tenant, string $workspace, string $project, string $order, BillingLicenseDelivery $delivery): JsonResponse
    {
        $imported = $delivery->claim($order, $workspace, $project);

        return response()->json(['imported' => $imported], $imported ? 200 : 202)->header('Cache-Control', 'private, no-store');
    }

    public function claimBillingMaintenance(string $tenant, string $workspace, string $project, string $order, BillingLicenseDelivery $delivery): JsonResponse
    {
        $imported = $delivery->claimMaintenance($order, $workspace, $project);

        return response()->json(['imported' => $imported], $imported ? 200 : 202)->header('Cache-Control', 'private, no-store');
    }

    public function claimCoreLicense(string $tenant, string $workspace, string $plan, string $order, PurchasedLicenseDelivery $delivery): JsonResponse
    {
        $imported = $delivery->claimCore($order, $plan, $workspace);

        return response()->json(['imported' => $imported], $imported ? 200 : 202)->header('Cache-Control', 'private, no-store');
    }

    public function claimModuleLicense(string $tenant, string $workspace, string $project, string $product, string $order, PurchasedLicenseDelivery $delivery): JsonResponse
    {
        $imported = $delivery->claimModule($order, $product, $workspace, $project);

        return response()->json(['imported' => $imported], $imported ? 200 : 202)->header('Cache-Control', 'private, no-store');
    }

    public function import(Request $request, string $tenant, string $workspace, string $project, ModuleRights $rights): JsonResponse
    {
        $d = $request->validate(['envelope' => 'required|string|max:65536', 'revocation' => 'sometimes|boolean', 'product' => 'required|string|max:100', 'version' => ['required', 'regex:/\A[0-9]+\.[0-9]+\.[0-9]+\z/']]);
        if ($d['product'] === CounselPurchase::MAINTENANCE) {
            abort_if($d['revocation'] ?? false, 422, 'counsel_maintenance_revocation_requires_central');
            $rights->importCounselMaintenance($d['envelope'], $d['version'], $workspace, $project);
        } elseif ($d['revocation'] ?? false) {
            $rights->importRevocation($d['envelope'], $d['product'], $d['version'], $workspace, $project);
        } else {
            $rights->import($d['envelope'], $d['product'], $d['version'], $workspace, $project);
        }

        return response()->json(['imported' => true])->header('Cache-Control', 'private, no-store');
    }
}
