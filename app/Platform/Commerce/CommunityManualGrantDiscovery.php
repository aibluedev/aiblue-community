<?php

namespace App\Platform\Commerce;

use App\Contracts\CommunityCommerceAuthority;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleMetadata;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Server-side read of the existing Central authority. No payment or grant creation. */
final class CommunityManualGrantDiscovery
{
    public function __construct(
        private CommunityCommerceEnrollment $enrollment,
        private CommunityDeliveryIdentity $identity,
    ) {}

    /** @return array{status: 'unavailable'|'verified', grants: list<array<string, mixed>>, auto_receive_grant: ?string} */
    public function lookup(string $tenant, string $workspace): array
    {
        $response = $this->retrieve($tenant, $workspace);
        if ($response === null || ! is_array($grants = $response['grants'] ?? null) || ! array_is_list($grants)) {
            return ['status' => 'unavailable', 'grants' => [], 'auto_receive_grant' => null];
        }

        $now = time();
        $projected = ManualGrantFulfillment::project($grants, $response['installation_id'], $tenant, $workspace, $now);
        $billing = array_values(array_filter($projected, static fn (array $row): bool => $row['product_id'] === BillingPurchase::PRODUCT
            && $row['version'] === ModuleMetadata::BILLING_VERSION && $row['state'] === 'issued' && $row['not_before'] <= $now
            && ($row['expires_at'] === null || $row['expires_at'] > $now)));

        $grantId = count($billing) === 1 ? $billing[0]['grant_id'] : null;

        return ['status' => 'verified', 'grants' => $projected, 'auto_receive_grant' => is_string($grantId) ? $grantId : null];
    }

    /** @return array{proof: string, not_before: int, expires_at: ?int}|null */
    public function billingProof(string $tenant, string $workspace, string $grant): ?array
    {
        $data = $this->retrieve($tenant, $workspace, $grant);
        if ($data === null || ($data['grant_id'] ?? null) !== $grant || ! is_string($proof = $data['proof'] ?? null)
            || $proof === '' || strlen($proof) > 65536 || ! is_int($start = $data['not_before'] ?? null)
            || ! array_key_exists('expires_at', $data) || (($end = $data['expires_at']) !== null && ! is_int($end))) {
            return null;
        }

        return ['proof' => $proof, 'not_before' => $start, 'expires_at' => $end];
    }

    /** @return array<string, mixed>|null */
    private function retrieve(string $tenant, string $workspace, ?string $grant = null): ?array
    {
        $installation = config('ai.installation_id');
        $origin = $this->enrollment->origin();
        if (app()->bound(CommunityCommerceAuthority::class) || $origin === null
            || ! is_string($installation) || ! CommunityCommerceProtocol::installationId($installation)
            || ! CommunityCommerceProtocol::installationId($tenant) || ! CommunityCommerceProtocol::installationId($workspace)) {
            return null;
        }

        $path = ManualGrantFulfillment::PATH;
        $query = ManualGrantFulfillment::query($installation, $tenant, $workspace);
        if ($grant !== null) {
            if (! CommunityCommerceProtocol::installationId($grant)) {
                return null;
            }
            $query .= '&grant='.$grant;
            $path = ManualGrantFulfillment::PROOF_PATH;
        }
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        try {
            $key = $this->identity->key();
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 503) {
                throw $error;
            }

            return null;
        }
        try {
            $message = $grant === null
                ? ManualGrantFulfillment::message($query, $time, $nonce)
                : ManualGrantFulfillment::proofMessage($query, $time, $nonce);
            $signature = base64_encode(sodium_crypto_sign_detached($message, $key));
        } finally {
            sodium_memzero($key);
        }

        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(4)->withOptions(['allow_redirects' => false])
                ->withHeaders(['X-AiBlue-Time' => $time, 'X-AiBlue-Nonce' => $nonce, 'X-AiBlue-Signature' => $signature])
                ->get($origin.$path.'?'.$query);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->ok() || strlen($response->body()) > 262144
            || $response->json('schema') !== ManualGrantFulfillment::SCHEMA
            || $response->json('installation_id') !== $installation || $response->json('tenant_id') !== $tenant
            || $response->json('workspace_id') !== $workspace) {
            return null;
        }

        return $response->json();
    }
}
