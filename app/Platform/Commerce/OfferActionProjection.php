<?php

namespace App\Platform\Commerce;

/** Read-only admission of OPTIONAL existing-authority metadata; never issues rights or qualifies a journey. */
final class OfferActionProjection
{
    private const ACTIONS = ['buy', 'subscribe', 'free_trial', 'contact_sales'];

    /** The existing authority must bind its independently accepted receipt to this exact subject.
     * @param  array<string,mixed>  $offer
     * @return array<string,mixed>|null
     */
    public static function admit(array $offer, string $mode, int $at): ?array
    {
        $record = $offer['purchase_action'] ?? null;
        if (! is_array($record) || ! self::keys($record, ['schema', 'subject', 'binding_sha256', 'qualification'])
            || $record['schema'] !== 'aiblue.offer-action.v1' || ! self::digest($record['binding_sha256'])) {
            return null;
        }
        $s = $record['subject'];
        $q = $record['qualification'];
        if (! is_array($s) || ! self::keys($s, ['offer_id', 'product_id', 'amount', 'currency', 'months', 'checkout_url', 'action', 'mode', 'expires_at'])
            || ! is_array($q) || ! self::keys($q, ['state', 'receipt_sha256'])
            || $q['state'] !== 'accepted' || ! self::digest($q['receipt_sha256'])
            || ! in_array($s['action'], self::ACTIONS, true) || ! in_array($mode, ['sandbox', 'live'], true)
            || $s['mode'] !== $mode || (isset($offer['mode']) && $offer['mode'] !== $mode)
            || ! is_int($s['expires_at']) || $s['expires_at'] <= $at
            || ! is_int($s['amount']) || $s['amount'] < 0 || $s['amount'] > 100000000
            || ! is_string($s['currency']) || preg_match('/\A[A-Z]{3}\z/', $s['currency']) !== 1
            || ($s['months'] !== null && (! is_int($s['months']) || $s['months'] < 1 || $s['months'] > 120))
            || ! self::url($s['checkout_url'], $mode)) {
            return null;
        }
        $id = $offer['id'] ?? $offer['offer_id'] ?? null;
        $months = array_key_exists('months', $offer) ? $offer['months'] : match ($offer['cadence'] ?? null) {
            'one_time' => null, 'annual' => 12, default => false,
        };
        foreach (['offer_id' => $id, 'product_id' => $offer['product_id'] ?? null, 'amount' => $offer['amount'] ?? null, 'currency' => $offer['currency'] ?? null, 'months' => $months, 'checkout_url' => $offer['checkout_url'] ?? $offer['url'] ?? null] as $field => $value) {
            if ($s[$field] !== $value) {
                return null;
            }
        }
        if (! is_string($id) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) !== 1
            || ! is_string($s['product_id']) || preg_match('/\A[a-z][a-z0-9._-]{2,99}\z/', $s['product_id']) !== 1
            || (isset($offer['expires_at']) && (! is_int($offer['expires_at']) || $s['expires_at'] > $offer['expires_at']))) {
            return null;
        }
        // Fixed ordered subject, ASCII identifiers/URL and bounded integers: same bytes across clients.
        $subject = array_combine(['offer_id', 'product_id', 'amount', 'currency', 'months', 'checkout_url', 'action', 'mode', 'expires_at'], array_map(fn ($key) => $s[$key], ['offer_id', 'product_id', 'amount', 'currency', 'months', 'checkout_url', 'action', 'mode', 'expires_at']));
        $bytes = json_encode($subject, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! hash_equals($record['binding_sha256'], hash('sha256', $bytes))) {
            return null;
        }

        return ['schema' => $record['schema'], 'subject' => $subject, 'binding_sha256' => $record['binding_sha256'], 'qualification' => ['state' => 'accepted', 'receipt_sha256' => $q['receipt_sha256']]];
    }

    /** URLs come only from the existing authority; no invented route, implicit mailto, or browser action. */
    public static function url(mixed $url, string $mode): bool
    {
        if (! is_string($url) || strlen($url) > 2048 || preg_match('/\A[\x21-\x7e]+\z/', $url) !== 1 || str_contains($url, '\\') || preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i', $url)) {
            return false;
        }
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return true;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || ! isset($parts['host'])) {
            return false;
        }

        return ($parts['scheme'] ?? null) === 'https'
            || ($mode === 'sandbox' && ($parts['scheme'] ?? null) === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true));
    }

    /** @param array<string,mixed> $record
     * @param list<string> $expected */
    private static function keys(array $record, array $expected): bool
    {
        $actual = array_keys($record);
        sort($actual);
        sort($expected);

        return $actual === $expected;
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
