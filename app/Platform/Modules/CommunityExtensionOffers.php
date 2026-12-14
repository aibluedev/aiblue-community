<?php

namespace App\Platform\Modules;

use App\Platform\Commerce\CommunityCommerceEnrollment;
use App\Platform\Commerce\CommunityCommerceProtocol;
use App\Platform\Commerce\OfferActionProjection;
use App\Platform\Products\ProductCatalog;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** @phpstan-type CommunityOffer array{url:string,mode:string,amount:int,currency:string,months:int|null,price_reference?:mixed,offer_id?:string,product_id?:string,expires_at?:int,purchase_action?:array<string,mixed>} */
final class CommunityExtensionOffers
{
    /** @return array<string,CommunityOffer>|false|null */
    public function available(): array|false|null
    {
        $catalog = $this->catalog();

        return is_array($catalog) ? $catalog['offers'] : $catalog;
    }

    /** @return array{offers:array<string,CommunityOffer>,listed:list<string>}|false|null */
    public function catalog(): array|false|null
    {
        $origin = app(CommunityCommerceEnrollment::class)->origin();
        $mode = config('official_modules.commerce_catalog_mode');
        $installation = config('ai.installation_id');
        if ($origin === null
            || ! in_array($mode, ['sandbox', 'live'], true)
            || ! is_string($installation) || ! CommunityCommerceProtocol::installationId($installation)) {
            return null;
        }

        $now = now()->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $message = CommunityCommerceProtocol::catalogMessage($installation, (string) $now, $nonce);
        $signature = PurchasedLicenseDelivery::sign($message);
        if ($signature === null) {
            return null;
        }

        try {
            $response = Http::acceptJson()->withHeaders([
                'X-AiBlue-Time' => (string) $now,
                'X-AiBlue-Nonce' => $nonce,
                'X-AiBlue-Signature' => $signature,
            ])->connectTimeout(2)->timeout(4)
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'read_timeout' => 2])
                ->get($origin.CommunityCommerceProtocol::CATALOG, ['installation' => $installation]);
            $body = $response->toPsrResponse()->getBody();
            try {
                if ($response->forbidden()) {
                    return false;
                }
                $data = $response->ok() ? json_decode(Utils::copyToString($body, 65537), true, 16) : null;
                if (! $body->eof() || $body->tell() > 65536) {
                    return null;
                }
            } finally {
                $body->close();
            }
        } catch (ConnectionException|RuntimeException) {
            return null;
        }

        if (! is_array($data) || ($data['schema'] ?? null) !== 'aiblue.community-offers.v1'
            || ($data['installation'] ?? null) !== $installation || ($data['mode'] ?? null) !== $mode
            || ! is_array($data['offers'] ?? null) || ! array_is_list($data['offers']) || count($data['offers']) > 50) {
            return null;
        }

        $offers = [];
        $duplicates = [];
        $now = now()->getTimestamp();
        foreach ($data['offers'] as $offer) {
            if (! is_array($offer)
                || ! is_string($id = $offer['offer_id'] ?? null) || ! CommunityCommerceProtocol::installationId($id)
                || ! is_string($product = $offer['product_id'] ?? null)
                || preg_match('/\A[a-z][a-z0-9._-]{2,99}\z/', $product) !== 1
                || ! is_string($currency = $offer['currency'] ?? null)
                || ! CommunityCommerceProtocol::offerCurrency($offer, $mode, $now)
                || ! is_int($amount = $offer['amount'] ?? null) || $amount < 1 || $amount > 100000000
                || ! in_array($cadence = $offer['cadence'] ?? null, ['one_time', 'annual'], true)
                || (in_array($product, ProductCatalog::CORE, true) && $cadence !== 'annual')
                || ! is_int($expiry = $offer['expires_at'] ?? null) || $expiry <= $now) {
                continue;
            }
            if (isset($offers[$product]) || isset($duplicates[$product])) {
                unset($offers[$product]);
                $duplicates[$product] = true;

                continue;
            }
            $url = $origin.'/official-store/offers/'.$id.'?installation='.$installation;
            $action = OfferActionProjection::admit([...$offer, 'checkout_url' => $url], $mode, $now);
            $offers[$product] = [
                'url' => $url,
                'mode' => $mode,
                'amount' => $amount,
                'currency' => $currency,
                'months' => $cadence === 'annual' ? 12 : null,
                ...(isset($offer['price_reference']) ? ['price_reference' => $offer['price_reference']] : []),
                ...($action !== null ? ['offer_id' => $id, 'product_id' => $product, 'expires_at' => $expiry, 'purchase_action' => $action] : []),
            ];
        }

        return ['offers' => $offers, 'listed' => $this->displayProducts($data['products'] ?? null)];
    }

    /** @return list<string> */
    private function displayProducts(mixed $rows): array
    {
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 50) {
            return [];
        }

        $expected = ['product_id' => 'official.academy', ...ProductCatalog::ACADEMY_EXTENSION];
        $matches = array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row)
            && ($row['product_id'] ?? null) === $expected['product_id']));

        return count($matches) === 1 && count($matches[0]) === count($expected)
            && array_replace($expected, $matches[0]) === $expected ? ['official.academy'] : [];
    }
}
