<?php

namespace App\Http\Controllers\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Contracts\HostedStorefront;
use App\Platform\Commerce\CommunityCommerceEnrollment;
use App\Platform\Commerce\CommunityCommerceProtocol as Protocol;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use App\Platform\Commerce\OfferActionProjection;
use App\Platform\Identity\AuthenticationSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CommunityCommerceController
{
    public function catalog(Request $request, Protocol $proof): JsonResponse
    {
        $authority = $this->authority();
        $installation = $request->query('installation');
        abort_unless($request->getMethod() === 'GET' && is_string($installation) && Protocol::installationId($installation)
            && $request->server('QUERY_STRING') === 'installation='.$installation, 403);
        [$time, $nonce, $signature] = $this->headers($request);
        $publicKey = $authority->verifiedDeliveryKey($installation);
        abort_unless($publicKey !== null, 403);
        $proof->authenticate('catalog', $installation, $time, $nonce, $signature, $publicKey, Protocol::catalogMessage($installation, $time, $nonce));

        $catalog = $authority->catalog($installation, $publicKey);
        abort_unless($catalog !== null, 403);
        $offers = [];
        foreach ($catalog['offers'] as $offer) {
            if (! Protocol::installationId($offer['offer_id'])
                || ! preg_match('/\A[a-z0-9][a-z0-9._-]{0,127}\z/', $offer['product_id'])
                || ! is_int($amount = data_get($offer, 'amount')) || $amount <= 0 || ! Protocol::offerCurrency($offer, $catalog['mode'], time())
                || ! in_array($offer['cadence'], ['one_time', 'annual'], true) || $offer['expires_at'] <= time()) {
                continue;
            }
            $projected = array_intersect_key($offer, array_flip(['offer_id', 'product_id', 'amount', 'currency', 'cadence', 'expires_at', 'price_reference']));
            // Optional existing-authority receipt metadata, never inferred from publication or price.
            $target = $offer['checkout_url'] ?? rtrim((string) config('app.url'), '/').'/official-store/offers/'.$offer['offer_id'].'?installation='.$installation;
            $action = OfferActionProjection::admit([...$offer, 'checkout_url' => $target], $catalog['mode'], time());
            if ($action !== null) {
                $projected['purchase_action'] = $action;
            }
            $offers[] = $projected;
        }

        return $this->privateJson(['schema' => 'aiblue.community-offers.v1', 'installation' => $installation, 'mode' => $catalog['mode'], 'offers' => $offers]);
    }

    public function enroll(Request $request, Protocol $proof): JsonResponse
    {
        $authority = $this->authority();
        abort_unless($request->isJson() && $request->server('QUERY_STRING', '') === ''
            && strlen($request->getContent()) <= 1024, 403);
        $fields = $request->validate(['installation' => 'required|string|size:36', 'origin' => 'required|string|max:260', 'delivery_key' => 'required|string|size:44']);
        abort_unless(count($request->json()->all()) === count($fields) && Protocol::installationOrigin($fields['origin']), 403);
        [$time, $nonce, $signature] = $this->headers($request);
        $installation = $fields['installation'];
        $origin = $fields['origin'];
        $key = $fields['delivery_key'];
        $proof->authenticate('enrollment', $installation, $time, $nonce, $signature, $key, Protocol::enrollmentMessage($installation, $origin, $key, $time, $nonce));
        $result = $authority->stageEnrollment($installation, $origin, $key);
        abort_unless(Protocol::installationId($result['enrollment_id']), 403);

        $response = ['status' => $result['status'], 'enrollment_id' => $result['enrollment_id']];
        if ($result['status'] === 'pending' && ($result['pairing_available'] ?? true) !== true) {
            $response['pairing_available'] = false;
        }

        return $this->privateJson($response, $result['status'] === 'pending' ? 202 : 200);
    }

    public function startEnrollment(Request $request, CommunityCommerceEnrollment $enrollment, CommunityDeliveryIdentity $identity): JsonResponse
    {
        AuthenticationSettings::authorize();
        abort_if(app()->bound(HostedStorefront::class) || app()->bound(CommunityCommerceAuthority::class), 403);
        abort_if($request->except('_token') !== [], 422);
        $origin = $enrollment->origin();
        abort_if($origin === null, 503, 'commerce_enrollment_unavailable');
        $result = $enrollment->stage($identity, $origin);
        if ($result['status'] === 'pending' && ($result['pairing_available'] ?? true)) {
            $result['pairing_url'] = $origin.'/official-store/community-enroll#'.$result['enrollment_id'];
        }

        return $this->privateJson($result, $result['status'] === 'pending' ? 202 : 200);
    }

    private function authority(): CommunityCommerceAuthority
    {
        abort_unless(app()->bound(CommunityCommerceAuthority::class), 404);

        return app(CommunityCommerceAuthority::class);
    }

    /** @return array{string,string,string} */
    private function headers(Request $request): array
    {
        return array_map(function (string $name) use ($request): string {
            $values = $request->headers->all($name);
            abort_unless(count($values) === 1, 403);

            return $values[0];
        }, ['X-AiBlue-Time', 'X-AiBlue-Nonce', 'X-AiBlue-Signature']);
    }

    /** @param  array<string, mixed>  $payload */
    private function privateJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store']);
    }
}
