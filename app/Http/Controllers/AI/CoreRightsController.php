<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\CoreEntitlements;
use App\Platform\Commerce\CorePremiumRequests;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CoreRightsController extends Controller
{
    public function show(string $tenant, string $workspace, CoreEntitlements $rights): Response
    {
        return Inertia::render('ai/core-rights', ['canRequestPremium' => CorePremiumRequests::independentInstallation() && app(TenantContext::class)->canManage(), 'workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'rights' => $rights->metadata($workspace), 'production' => app()->isProduction()]);
    }

    public function update(Request $request, string $tenant, string $workspace, CoreEntitlements $rights): JsonResponse
    {
        $d = $request->validate(['action' => ['required', 'in:import_from_host,evaluation,owner_evaluation,workspace,revoke'], 'entitlement_id' => ['required_if:action,workspace,revoke', 'uuid'], 'enabled' => ['required_if:action,workspace', 'boolean']]);
        $id = match ($d['action']) {
            'import_from_host' => $rights->importFromHost($workspace),'evaluation' => $rights->registerEvaluation($workspace),'owner_evaluation' => $rights->registerOwnerEvaluation($workspace),
            'workspace' => $rights->configureWorkspace($workspace, $d['entitlement_id'], $d['enabled']),
            default => (function () use ($rights, $workspace, $d) {
                $rights->revoke($workspace, $d['entitlement_id']);

                return $d['entitlement_id'];
            })(),
        };

        return response()->json(['id' => $id, 'status' => $rights->metadata($workspace)])->header('Cache-Control', 'no-store');
    }
}
