<?php

namespace App\Http\Controllers\Settings;

use App\Platform\Commerce\TenantBillingPurchase;
use App\Platform\Modules\TenantBillingLicense;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class TenantBillingPurchaseController
{
    public function show(Request $request, string $tenant, string $workspace, TenantBillingPurchase $purchase): Response
    {
        TenantBillingLicense::authorizeAdministrator($workspace);
        $data = $request->validate(['order' => 'sometimes|required|uuid']);
        // The return is a read of the same operation, never a payment or license grant.
        $review = isset($data['order'])
            ? $purchase->request($workspace, 'status', $data['order'])
            : $purchase->request($workspace, 'review');

        $response = Inertia::render('extensions/tenant-billing-purchase', [
            'purchase' => $review, 'tenant' => $tenant, 'workspace' => $workspace,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function action(Request $request, string $tenant, string $workspace, TenantBillingPurchase $purchase): JsonResponse
    {
        $data = $request->validate(['action' => 'required|in:start,status,checkout,token,claim,renew',
            'order' => 'present|nullable|uuid', 'offer' => 'present|nullable|uuid',
            'terms_sha256' => 'present|nullable|regex:/\A[a-f0-9]{64}\z/']);
        if (in_array($data['action'], ['claim', 'renew'], true)) {
            abort_unless($data['order'] !== null, 422);
            $result = ['status' => $purchase->claim($workspace, $data['order'], renewal: $data['action'] === 'renew')];
        } else {
            $result = $purchase->request($workspace, $data['action'], $data['order'], $data['offer'], $data['terms_sha256']);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
