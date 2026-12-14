<?php

namespace App\Http\Controllers\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Platform\Commerce\CommunityCommerceProtocol;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use App\Platform\Commerce\CorePremiumRequests;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class CorePremiumRequestController
{
    public function local(Request $request, string $tenant, string $workspace, CorePremiumRequests $requests, CommunityDeliveryIdentity $identity): JsonResponse
    {
        AuthenticationSettings::authorize();
        abort_unless(CorePremiumRequests::independentInstallation(), 403);
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);
        abort_unless($context->tenantId() === $tenant && $context->canManage(), 403);
        abort_if($request->except('_token') !== [], 422);

        return response()->json($requests->contact($tenant, $workspace, $request->isMethod('post'), $identity))->header('Cache-Control', 'private, no-store');
    }

    public function receive(Request $request, CommunityCommerceProtocol $protocol, CorePremiumRequests $requests): JsonResponse
    {
        abort_unless(app()->bound(CommunityCommerceAuthority::class), 404);
        abort_unless($request->isJson() && strlen($request->getContent()) <= 512 && $request->server('QUERY_STRING', '') === '', 422);
        $data = $request->validate(['action' => 'required|in:status,submit', 'installation' => 'required|uuid', 'tenant' => 'required|uuid', 'workspace' => 'required|uuid']);
        abort_unless(count($request->json()->all()) === 4, 422);
        ['action' => $action, 'installation' => $installation, 'tenant' => $tenant, 'workspace' => $workspace] = $data;
        $key = app(CommunityCommerceAuthority::class)->verifiedDeliveryKey($installation);
        if ($key === null) {
            return response()->json(['status' => 'pairing_required'], 409)->header('Cache-Control', 'private, no-store');
        }
        $time = (string) $request->header('X-AiBlue-Time');
        $nonce = (string) $request->header('X-AiBlue-Nonce');
        $protocol->authenticate('core-premium-request', $installation, $time, $nonce, (string) $request->header('X-AiBlue-Signature'), $key,
            CorePremiumRequests::message($action, $installation, $tenant, $workspace, $time, $nonce));

        return response()->json(['status' => $requests->record($installation, $tenant, $workspace, $key, $action === 'submit')])->header('Cache-Control', 'private, no-store');
    }

    public function index(): Response
    {
        AuthenticationSettings::authorize();
        abort_unless(CorePremiumRequests::canReview(), 403);

        return Inertia::render('ai/core-premium-requests', ['requests' => DB::table('central_core_premium_requests')
            ->select('id', 'installation', 'tenant', 'workspace', 'status', 'created_at')->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderBy('created_at')->orderBy('id')->paginate(30)]);
    }

    public function decide(Request $request, string $id, CorePremiumRequests $requests): JsonResponse
    {
        AuthenticationSettings::authorize();
        abort_unless(CorePremiumRequests::canReview(), 403);
        $decision = $request->validate(['status' => 'required|in:approved,declined']);
        $requests->decide($id, $decision['status'], (int) $request->user()->id);

        return response()->json(['status' => $decision['status']]);
    }
}
