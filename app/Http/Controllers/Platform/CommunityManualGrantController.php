<?php

namespace App\Http\Controllers\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Contracts\CommunityManualGrantAuthority;
use App\Platform\Commerce\CommunityCommerceProtocol as Protocol;
use App\Platform\Commerce\ManualGrantFulfillment;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CommunityManualGrantController
{
    public function __invoke(Request $request, Protocol $protocol): JsonResponse
    {
        [$authority, $installation, $tenant, $workspace, $key] = $this->authenticate($request, $protocol, null);
        $grants = $authority->manualGrantFulfillment($installation, $key, $tenant, $workspace);
        abort_unless($grants !== null, 403);

        return response()->json(['schema' => ManualGrantFulfillment::SCHEMA, 'installation_id' => $installation,
            'tenant_id' => $tenant, 'workspace_id' => $workspace,
            'grants' => ManualGrantFulfillment::project($grants, $installation, $tenant, $workspace, time()),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function proof(Request $request, Protocol $protocol): JsonResponse
    {
        $grant = $request->query('grant');
        abort_unless(is_string($grant), 403);
        [$authority, $installation, $tenant, $workspace, $key] = $this->authenticate($request, $protocol, $grant);
        $grants = $authority->manualGrantFulfillment($installation, $key, $tenant, $workspace);
        abort_unless($grants !== null, 403);
        $now = time();
        $eligible = array_values(array_filter(ManualGrantFulfillment::project($grants, $installation, $tenant, $workspace, $now),
            static fn (array $row): bool => $row['grant_id'] === $grant && $row['product_id'] === BillingPurchase::PRODUCT
                && $row['version'] === ModuleMetadata::BILLING_VERSION && $row['state'] === 'issued'
                && $row['not_before'] <= $now && ($row['expires_at'] === null || $row['expires_at'] > $now)));
        abort_unless(count($eligible) === 1, 403);

        $proof = $authority->existingManualGrantProof($installation, $key, $tenant, $workspace, $grant);
        abort_unless($proof !== null && $proof !== '' && strlen($proof) <= 65536, 404);
        $right = $eligible[0];

        return response()->json(['schema' => ManualGrantFulfillment::SCHEMA, 'installation_id' => $installation,
            'tenant_id' => $tenant, 'workspace_id' => $workspace, 'grant_id' => $grant,
            'not_before' => $right['not_before'], 'expires_at' => $right['expires_at'], 'proof' => $proof,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** @return array{CommunityManualGrantAuthority, string, string, string, string} */
    private function authenticate(Request $request, Protocol $protocol, ?string $grant): array
    {
        abort_unless(app()->bound(CommunityCommerceAuthority::class), 404);
        $authority = app(CommunityCommerceAuthority::class);
        abort_unless($authority instanceof CommunityManualGrantAuthority, 404);
        $installation = $request->query('installation');
        $tenant = $request->query('tenant');
        $workspace = $request->query('workspace');
        abort_unless($request->getMethod() === 'GET' && is_string($installation) && Protocol::installationId($installation)
            && is_string($tenant) && Protocol::installationId($tenant)
            && is_string($workspace) && Protocol::installationId($workspace), 403);
        $query = ManualGrantFulfillment::query($installation, $tenant, $workspace);
        if ($grant !== null) {
            abort_unless(Protocol::installationId($grant), 403);
            $query .= '&grant='.$grant;
        }
        abort_unless($request->server('QUERY_STRING') === $query, 403);
        [$time, $nonce, $signature] = array_map(function (string $header) use ($request): string {
            $values = $request->headers->all($header);
            abort_unless(count($values) === 1, 403);

            return $values[0];
        }, ['X-AiBlue-Time', 'X-AiBlue-Nonce', 'X-AiBlue-Signature']);
        $key = $authority->verifiedDeliveryKey($installation);
        abort_unless($key !== null, 403);
        $purpose = $grant === null ? 'manual-fulfillment' : 'manual-proof';
        $message = $grant === null
            ? ManualGrantFulfillment::message($query, $time, $nonce)
            : ManualGrantFulfillment::proofMessage($query, $time, $nonce);
        $protocol->authenticate($purpose, $installation, $time, $nonce, $signature, $key, $message);

        return [$authority, $installation, $tenant, $workspace, $key];
    }
}
