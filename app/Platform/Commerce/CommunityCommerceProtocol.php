<?php

namespace App\Platform\Commerce;

use Illuminate\Support\Facades\Cache;

final class CommunityCommerceProtocol
{
    public const CATALOG = '/official-store/catalog/v1';

    public const ENROLLMENT = '/official-store/enrollment/v1';

    private const CLOCK_WINDOW = 90;

    /** Approved native prices in centavos. Presence here does not publish an offer. */
    private const NATIVE_BRL = [
        'core.basic' => 499000,
        'core.plus' => 1499000,
        'official.vertical-crm' => 149000,
        'official.academy' => 249000,
        'official.skills' => 34900,
        'official.whatsapp' => 34900,
        'official.whatsapp-advanced' => 199000,
        'official.connector.google_calendar' => 19900,
        'official.meeting-intelligence' => 34900,
        'official.connector.gmail' => 34900,
        'official.connector.notion' => 34900,
        'official.connector.slack' => 34900,
    ];

    /** Catalog compatibility only; signed commercial authorization remains with the store. */
    /** @param  array<string, mixed>  $offer */
    public static function offerCurrency(array $offer, string $mode, int $at): bool
    {
        if (($offer['currency'] ?? null) === 'USD') {
            $sku = $offer['product_id'] ?? null;

            return ! array_key_exists('price_reference', $offer)
                && ($mode !== 'live' || (is_string($sku) && $sku !== 'official.billing' && ! isset(self::NATIVE_BRL[$sku])));
        }
        if (($offer['currency'] ?? null) === 'BRL' && ! array_key_exists('price_reference', $offer)) {
            $sku = $offer['product_id'] ?? null;

            return in_array($mode, ['live', 'sandbox'], true)
                && is_string($sku) && isset(self::NATIVE_BRL[$sku])
                && self::NATIVE_BRL[$sku] === ($offer['amount'] ?? null)
                && ($offer['cadence'] ?? null) === (str_starts_with($sku, 'core.') ? 'annual' : 'one_time');
        }
        $reference = $offer['price_reference'] ?? null;

        if (is_array($reference) && ($reference['fixed'] ?? false) === true) {
            return in_array($mode, ['live', 'sandbox'], true) && ($offer['product_id'] ?? null) === 'official.billing'
                && ($offer['cadence'] ?? null) === 'one_time' && ($offer['currency'] ?? null) === 'BRL'
                && ($offer['amount'] ?? null) === 59500 && count($reference) === 3
                && ($reference['currency'] ?? null) === 'USD' && ($reference['amount'] ?? null) === 11900;
        }

        return $mode === 'sandbox' && ($offer['product_id'] ?? null) === 'official.billing'
            && ($offer['currency'] ?? null) === 'BRL' && ($offer['cadence'] ?? null) === 'one_time'
            && is_int($offer['amount'] ?? null) && $offer['amount'] > 0 && $offer['amount'] <= 99999999
            && is_array($reference) && count($reference) === 4
            && ($reference['currency'] ?? null) === 'USD' && ($reference['amount'] ?? null) === 11900
            && is_int($reference['valid_until'] ?? null) && $reference['valid_until'] > $at
            && is_bool($reference['synthetic'] ?? null);
    }

    /** @param  array<string, mixed>  $offer */
    public static function matchesPublishedTerms(array $offer): bool
    {
        $sku = $offer['product_id'] ?? null;
        if (! is_string($sku) || ! isset(self::NATIVE_BRL[$sku])) {
            return true;
        }

        return ($offer['currency'] ?? null) === 'BRL' && ($offer['amount'] ?? null) === self::NATIVE_BRL[$sku]
            && ($offer['months'] ?? null) === (str_starts_with($sku, 'core.') ? 12 : null);
    }

    public static function installationId(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) === 1;
    }

    /** Installation metadata only. Never use it as an HTTP target or redirect. */
    public static function installationOrigin(string $value): bool
    {
        if (! preg_match('~\A(?:https://[a-zA-Z0-9.-]+|http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::[0-9]{1,5})?\z~', $value)) {
            return false;
        }
        $port = parse_url($value, PHP_URL_PORT);

        return $port === null || (is_int($port) && $port > 0);
    }

    public static function catalogMessage(string $installation, string $timestamp, string $nonce): string
    {
        return implode("\n", ['aiblue-community-catalog-v1', 'GET', self::CATALOG, $installation, $timestamp, $nonce]);
    }

    public static function enrollmentMessage(string $installation, string $origin, string $publicKey, string $timestamp, string $nonce): string
    {
        return implode("\n", ['aiblue-community-enrollment-v1', 'POST', self::ENROLLMENT, $installation, $origin, $publicKey, $timestamp, $nonce]);
    }

    public function authenticate(string $purpose, string $installation, string $timestamp, string $nonce, string $signature, string $publicKey, string $message): void
    {
        abort_unless(self::installationId($installation) && preg_match('/\A[1-9][0-9]{0,11}\z/', $timestamp)
            && abs(time() - (int) $timestamp) <= self::CLOCK_WINDOW
            && preg_match('/\A[a-f0-9]{32}\z/', $nonce), 403);
        $key = $this->decode($publicKey, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $proof = $this->decode($signature, SODIUM_CRYPTO_SIGN_BYTES);
        abort_unless(sodium_crypto_sign_verify_detached($proof, $message, $key), 403);

        // A future-edge request can remain valid for twice the accepted skew.
        $cacheKey = 'community-commerce:'.hash('sha256', "$purpose:$installation:$nonce");
        $store = Cache::store(app()->environment('testing') ? config('cache.default') : 'redis');
        abort_unless($store->add($cacheKey, true, self::CLOCK_WINDOW * 2 + 1), 403);
    }

    /** @return non-empty-string */
    private function decode(string $encoded, int $bytes): string
    {
        abort_unless(strlen($encoded) === 4 * intdiv($bytes + 2, 3), 403);
        $decoded = base64_decode($encoded, true);
        abort_unless(is_string($decoded) && $decoded !== '' && strlen($decoded) === $bytes && base64_encode($decoded) === $encoded, 403);

        return $decoded;
    }
}
