<?php

namespace App\Platform\Modules;

use App\Contracts\OfficialConnectorCatalog;
use App\Contracts\OfficialProductOffers;
use App\Platform\AI\ProjectAccess;
use App\Platform\Commerce\CommunityCommerceEnrollment;
use App\Platform\Commerce\CommunityCommerceProtocol;
use App\Platform\Commerce\OfferActionProjection;
use App\Platform\Connectors\Connectors;
use App\Platform\Products\ProductCatalog;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Discovery is Community code; purchase authority is an optional first-party implementation. */
final class ExtensionsCenter
{
    /** Public metadata only. The runtime registration remains the authority for code and dependencies. */
    private const OPTIONAL_CATALOG = [
        'official.academy' => ProductCatalog::ACADEMY_EXTENSION,
        LifetimeModuleProducts::SKILLS => ['name' => 'aiBlue Skills', 'category' => 'skill', 'version' => '1.0.0'],
        'official.whatsapp' => ['name' => 'aiBlue WhatsApp', 'category' => 'connector', 'version' => '0.1.0'],
        'official.vertical-crm' => ['name' => 'aiBlue Vertical CRM', 'category' => 'vertical', 'version' => '0.1.0'],
    ];

    /** Installation-wide rights/configuration are visible only to a verified local operator.
     * @return array<string,mixed> */
    public function listing(?string $workspace = null, ?string $project = null): array
    {
        $user = auth()->user();
        $operator = app(Storefront::class)->installationOperator($user);
        abort_unless($operator && ($workspace === null || app(TenantContext::class)->canManage()), 403);
        $recent = session('auth.password_confirmed_at', 0) >= time() - (int) config('auth.password_timeout', 10800);
        $manageProject = $workspace !== null && $project !== null ? app(ProjectAccess::class)->canManage($workspace, $project) : false;
        $states = $recent ? DB::table('official_module_states')->get()->keyBy('id') : collect();
        $offers = [];
        $purchases = [];
        $sandboxOffers = [];
        $purchasing = false;
        if (app()->bound(OfficialProductOffers::class)) {
            try {
                $catalogOffers = app(OfficialProductOffers::class);
                $offers = $catalogOffers->published();
                if ($recent) {
                    $purchases = $catalogOffers->purchases();
                }
                if ($workspace === null || $manageProject) {
                    $sandboxOffers = $catalogOffers->sandboxOffers();
                }
                $purchasing = true;
            } catch (HttpException) {
                // Missing central configuration cannot take away free discovery/use.
            }
        }
        foreach ($offers as &$offer) {
            $mode = $offer['mode'] ?? null;
            $action = in_array($mode, ['sandbox', 'live'], true) ? OfferActionProjection::admit($offer, $mode, time()) : null;
            unset($offer['purchase_action']);
            if ($action !== null) {
                $offer['purchase_action'] = $action;
            }
        }
        unset($offer);
        // Existing orders keep their frozen terms. New Billing purchases use the approved BRL offer.
        $currentBillingTerms = static fn (array $offer): bool => ($offer['amount'] ?? null) === 59500
            && ($offer['currency'] ?? null) === 'BRL' && ($offer['months'] ?? null) === null;
        $billingTermsMismatch = false;
        $offers = array_filter($offers, static function (array $offer) use ($currentBillingTerms, &$billingTermsMismatch): bool {
            if ($offer['product_id'] === 'official.billing' && ! $currentBillingTerms($offer)) {
                $billingTermsMismatch = true;

                return false;
            }

            return CommunityCommerceProtocol::matchesPublishedTerms($offer);
        });
        $products = [];
        $catalog = app(Connectors::class)->catalog();
        if ($workspace !== null && $project !== null && app()->bound(OfficialConnectorCatalog::class)) {
            foreach (app(OfficialConnectorCatalog::class)->entries($workspace, $project) as $entry) {
                $catalog = array_values(array_filter($catalog, fn ($c) => $c['id'] !== $entry['id']));
                $catalog[] = $entry;
            }
        }
        $root = $workspace !== null && $project !== null ? '/tenants/'.app(TenantContext::class)->tenantId().'/workspaces/'.$workspace.'/projects/'.$project : null;
        foreach ($catalog as $connector) {
            $id = $connector['module_id'] ?? ($connector['license'] === 'included' ? 'connector.' : 'official.connector.').$connector['id'];
            $projectRight = in_array($connector['entitlement'] ?? null, ['active', 'required'], true) ? $connector['entitlement'] : null;
            $connection = in_array($connector['connection_status'] ?? null, ['restricted', 'connected', 'active', 'not_connected', 'disconnected', 'authorization_pending', 'authorization_required', 'expired', 'reauthorization_required', 'refresh_uncertain', 'uncertain'], true) ? $connector['connection_status'] : null;
            $products[$id] = ['id' => $id, 'name' => $connector['name'], 'nameKey' => $connector['nameKey'] ?? null, 'category' => 'connector', 'description' => $connector['description'], 'included' => $connector['license'] === 'included', 'planned' => $connector['planned'], 'provider' => $connector['id'], 'project_entitlement' => $projectRight, 'configuration_available' => $manageProject && $projectRight === 'active' && isset($connector['href']) && $connection !== 'restricted', 'connection_status' => $connection, 'configuration' => $connector['href'] ?? ($root ? $root.'/connectors' : '/dashboard?entry=connectors')];
        }
        // Products are described here; no unsupported capability, price, bundle or license is implied.
        $products['official.billing'] = ['id' => 'official.billing', 'name' => 'aiBlue Billing for Stripe', 'category' => 'administration', 'included' => false, 'planned' => false, 'configuration' => null, 'preview' => true];
        $products['official.meeting-intelligence'] = ['id' => 'official.meeting-intelligence', 'name' => 'Meeting Intelligence', 'category' => 'skill', 'included' => false, 'planned' => true, 'preview' => true];
        foreach (self::OPTIONAL_CATALOG as $id => $entry) {
            if ($id === LifetimeModuleProducts::SKILLS && defined('AIBLUE_FULL_PACKAGED_RUNTIME') && AIBLUE_FULL_PACKAGED_RUNTIME === true) {
                continue;
            }
            $products[$id] = ['id' => $id, 'name' => $entry['name'], 'category' => $entry['category'], 'included' => false, 'planned' => false, 'configuration' => null];
        }
        if (isset($products[LifetimeModuleProducts::CALENDAR])) {
            $products[LifetimeModuleProducts::CALENDAR]['planned'] = false;
        }
        foreach (['basic' => 'Core Basic', 'plus' => 'Core Plus'] as $tier => $name) {
            $products['core.'.$tier] = ['id' => 'core.'.$tier, 'name' => $name, 'category' => 'core', 'included' => false, 'planned' => true, 'configuration' => null];
        }
        foreach ($offers as $offer) {
            if (! isset($products[$offer['product_id']])) {
                $products[$offer['product_id']] = ['id' => $offer['product_id'], 'name' => $offer['name'], 'category' => $offer['category'], 'included' => false, 'planned' => false, 'requires_core' => $offer['requires_core'], 'configuration' => null];
            }
        }
        foreach (config('official_modules.compiled', []) as $id => $module) {
            $products[$id] = [...($products[$id] ?? []), 'id' => $id, 'name' => $products[$id]['name'] ?? $module['name'] ?? $id, 'category' => ModuleMetadata::category($module), 'included' => ! ($module['commercial'] ?? true), 'requires_core' => ModuleMetadata::requiresCore($module), 'planned' => false];
        }
        $commerceOrigin = app(CommunityCommerceEnrollment::class)->origin();
        $community = ! app()->bound(OfficialProductOffers::class);
        $catalogMode = config('official_modules.commerce_catalog_mode');
        $canReviewBilling = $recent && ($workspace === null || $manageProject);
        $externalCatalog = $community && $canReviewBilling
            ? app(CommunityExtensionOffers::class)->catalog()
            : null;
        $catalogIssue = match (true) {
            ! $recent => 'confirm_identity',
            ! $canReviewBilling => 'project_access',
            $externalCatalog === false => 'verify_installation',
            ! $purchasing && $externalCatalog === null => 'catalog_unavailable',
            default => null,
        };
        $externalOffers = $externalCatalog['offers'] ?? [];
        $listedProducts = $externalCatalog['listed'] ?? [];
        $billing = $externalOffers['official.billing'] ?? null;
        if (($billing['mode'] ?? null) === 'live' && ! $currentBillingTerms($billing)) {
            unset($externalOffers['official.billing']);
            $billingTermsMismatch = true;
        }
        // Pairing is an operator action and does not require active catalog or checkout.
        $commerceEnrollmentUrl = $community && $canReviewBilling
            && ($externalCatalog === false || ! in_array($catalogMode, ['sandbox', 'live'], true))
            && $commerceOrigin !== null
            && Route::has('community-commerce.enrollment')
            ? route('community-commerce.enrollment', absolute: false)
            : null;
        $billingOrderClaimBase = $community && $recent && $manageProject && $root !== null
            && $catalogMode === 'sandbox' && $commerceOrigin !== null
            ? $root.'/extensions/billing-license/'
            : null;
        $previewPrices = ProductCatalog::extensionPreviewPrices();
        $tenantLicenses = $workspace === null ? collect() : DB::table('tenant_module_licenses')
            ->where('tenant_id', app(TenantContext::class)->tenantId())->get(['product', 'grant_id'])->keyBy('product');
        foreach ($products as $id => &$product) {
            $product['preview_price'] = $previewPrices[$id] ?? null;
            $product['sandbox_offer_links'] = array_column(array_filter($sandboxOffers, fn ($offer) => $offer['product_id'] === $id), 'review_url');
            if (! $product['included'] && isset($externalOffers[$id])) {
                $product['external_offer'] = $externalOffers[$id];
            }
            if (in_array($id, $listedProducts, true)) {
                $product['official_catalog_listed'] = true;
            }
            $module = config('official_modules.compiled', [])[$id] ?? null;
            $state = $states->get($id);
            $entitled = null;
            $right = null;
            $reason = null;
            // Discovery never implies the release of a compatible package or a checkout offer.
            $catalogVersion = LifetimeModuleProducts::PRODUCTS[$id]['version'] ?? self::OPTIONAL_CATALOG[$id]['version'] ?? null;
            if ($id === 'official.billing' && $billingTermsMismatch) {
                $product['price_revision_required'] = true;
                $product['preview_price'] = null;
            }
            $product['catalog_version'] = $catalogVersion;
            $rightVersion = $module['version'] ?? $catalogVersion ?? ($id === 'official.billing' ? ModuleMetadata::BILLING_VERSION : null);
            if ($recent && $rightVersion !== null && ($module['commercial'] ?? true)) {
                try {
                    $right = app(ModuleRights::class)->metadata($id, $rightVersion, $workspace, $project);
                    $entitled = true;
                } catch (HttpException $e) {
                    // Scope-specific rights must be checked in the existing scoped configuration flow.
                    $entitled = false;
                    $reason = $e->getMessage();
                }
            }
            if ($id === CounselPurchase::PRODUCT && $entitled === true && $right['expires_at'] === null
                && $workspace !== null && $project !== null && $manageProject) {
                try {
                    $product['counsel_coverage'] = app(ModuleRights::class)->counselCoverage($rightVersion, $workspace, $project);
                } catch (HttpException) {
                    $product['counsel_coverage_unavailable'] = true;
                }
            }
            $dependencies = ! ($product['requires_core'] ?? false);
            if ($module && ! $dependencies && $manageProject) {
                try {
                    app(ModuleDependencies::class)->assertAllowed($module, $workspace, $project);
                    $dependencies = true;
                } catch (HttpException) {
                }
            }
            if ($id === 'official.meeting-intelligence' && $module && $root && $manageProject && $entitled === true && ($state->active ?? false)) {
                $product['configuration'] = $root.'/meeting-intelligence';
                $product['configuration_available'] = true;
            }
            if ($id === 'official.billing' && $workspace !== null) {
                $product['configuration_available'] = $module !== null && $entitled === true && ($state->active ?? false)
                    && $state->version === $module['version'];
                $product['configuration'] = '/tenants/'.app(TenantContext::class)->tenantId().'/workspaces/'.$workspace.'/billing';
            }
            $product = [...$product, 'requires_core' => $product['requires_core'] ?? false, 'dependencies_satisfied' => $dependencies, 'code_available' => $product['included'] || $module !== null, 'version' => $module['version'] ?? null, 'activation_known' => (bool) $recent, 'registered' => $state !== null, 'installed_version' => $state->version ?? null, 'active' => $module !== null && (bool) ($state->active ?? false), 'revision' => $state->revision ?? null, 'entitled' => $entitled, 'right' => $right, 'entitlement_status' => $reason, 'purchases' => array_values(array_filter($purchases, fn ($o) => $o['product_id'] === $id)), 'offers' => ($id !== 'official.billing' || $canReviewBilling) ? array_values(array_filter($offers, fn ($o) => $o['product_id'] === $id)) : []];
            if ($tenantLicenses->has($id)) {
                $product['offers'] = [];
                $product['sandbox_offer_links'] = [];
                unset($product['external_offer']);
            }
        }
        unset($product);

        return ['catalogIssue' => $catalogIssue, 'products' => array_values($products), 'planPreviews' => array_map(fn ($plan) => array_intersect_key($plan, array_flip(['id', 'name', 'domain', 'capacity', 'monthly_credits', 'period_months', 'inference', 'currency', 'amount', 'draft_amount', 'proposed_minimum_amount'])), array_values(array_filter(ProductCatalog::drafts(), fn ($plan) => $plan['domain'] === 'self_hosted'))), 'canManage' => (bool) $recent && ($workspace === null || $manageProject), 'operator' => (bool) $operator, 'centralPurchasingAvailable' => $purchasing, 'commerceEnrollmentUrl' => $commerceEnrollmentUrl, 'billingOrderClaimBase' => $billingOrderClaimBase, 'manualGrantsUrl' => $recent && app()->bound(OfficialProductOffers::class) && in_array($user->id, config('commerce.administrator_ids', []), true) ? '/official-store/administration/grants' : null,
            'beneficiaryGrantsUrl' => $commerceOrigin === null ? null : ($workspace === null
                ? '/extensions?view=access'
                : '/tenants/'.app(TenantContext::class)->tenantId().'/workspaces/'.$workspace.'/extensions/access'),
            'scope' => $root ? ['tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $workspace, 'project_id' => $project] : null,
            'workspace' => $root ? DB::table('workspaces')->where('tenant_id', app(TenantContext::class)->tenantId())->where('id', $workspace)->first(['id', 'tenant_id', 'name']) : null,
            'project' => $root ? DB::table('ai_projects')->where('workspace_id', $workspace)->where('id', $project)->first(['id', 'name']) : null];
    }
}
