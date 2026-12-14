<?php

namespace App\Contracts;

/** Economic evidence returned only by the bound trusted canonical verifier. */
final readonly class VerifiedCreditPayment
{
    /**
     * @param  array<string, mixed>  $identity
     */
    private function __construct(public array $identity, public string $line, public string $intent, public string $charge, public int $notBefore, public int $confirmedBefore, public string $eventId, public string $evidenceSha256) {}

    /**
     * @param  array<array-key, mixed>  $value
     */
    public static function digest(array $value): string
    {
        $sort = function (mixed $item) use (&$sort): mixed {
            if (! is_array($item)) {
                return $item;
            }
            if (! array_is_list($item)) {
                ksort($item, SORT_STRING);
            }

            return array_map($sort, $item);
        };

        return hash('sha256', json_encode($sort($value), JSON_THROW_ON_ERROR));
    }

    /**
     * Called by the trusted adapter after real canonical reads, not with browser arrays.
     *
     * @param  array<string, mixed>  $account
     * @param  array<string, mixed>  $charge
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $identity
     * @param  array<string, mixed>  $intent
     * @param  array<array-key, mixed>  $lines
     * @param  array<string, mixed>  $session
     */
    public static function fromCanonical(array $identity, array $account, array $session, array $lines, array $intent, array $charge, array $event): self
    {
        abort_unless(($account['id'] ?? null) === $identity['account'] && $identity['livemode'] === false && ($session['livemode'] ?? null) === false && ($intent['livemode'] ?? null) === false && ($charge['livemode'] ?? null) === false, 422, 'credit_purchase_account_or_mode_invalid');
        abort_unless(($session['id'] ?? null) === $identity['checkout'] && ($session['client_reference_id'] ?? null) === $identity['purchase'] && ($session['customer'] ?? null) === $identity['customer'] && ($session['mode'] ?? null) === 'payment' && ($session['status'] ?? null) === 'complete' && ($session['payment_status'] ?? null) === 'paid', 409, 'credit_purchase_not_verified_paid');
        abort_unless(($session['payment_intent'] ?? null) === ($intent['id'] ?? null) && ($intent['latest_charge'] ?? null) === ($charge['id'] ?? null) && ($charge['payment_intent'] ?? null) === $intent['id'] && ($intent['customer'] ?? null) === $identity['customer'] && ($charge['customer'] ?? null) === $identity['customer'] && ($intent['status'] ?? null) === 'succeeded' && ($charge['status'] ?? null) === 'succeeded' && ($charge['paid'] ?? null) === true && ($charge['captured'] ?? null) === true && ($charge['refunded'] ?? null) === false && ($charge['amount_refunded'] ?? null) === 0 && ($charge['payment_method_details']['type'] ?? null) === 'card' && ($charge['disputed'] ?? null) === false && ($intent['capture_method'] ?? null) === 'automatic', 422, 'credit_purchase_payment_evidence_invalid');
        $amount = $identity['amount_minor'];
        $currency = strtolower($identity['currency']);
        abort_unless(is_int($amount) && $amount > 0 && ($session['amount_total'] ?? null) === $amount && ($session['amount_subtotal'] ?? null) === $amount && ($intent['amount'] ?? null) === $amount && ($intent['amount_received'] ?? null) === $amount && ($charge['amount'] ?? null) === $amount && ($charge['amount_captured'] ?? null) === $amount && ($session['currency'] ?? null) === $currency && ($intent['currency'] ?? null) === $currency && ($charge['currency'] ?? null) === $currency && ($session['total_details']['amount_tax'] ?? 0) === 0 && ($session['total_details']['amount_discount'] ?? 0) === 0 && ($session['total_details']['amount_shipping'] ?? 0) === 0, 422, 'credit_purchase_amount_invalid');
        abort_unless(($lines['has_more'] ?? true) === false && count($lines['data'] ?? []) === 1, 422, 'credit_purchase_line_invalid');
        $line = $lines['data'][0];
        abort_unless(preg_match('/\Ali_[A-Za-z0-9]+\z/', $line['id'] ?? '') && ($line['price']['id'] ?? null) === $identity['price'] && ($line['quantity'] ?? null) === 1 && ($line['currency'] ?? null) === $currency && ($line['amount_total'] ?? null) === $amount && ($line['amount_subtotal'] ?? null) === $amount, 422, 'credit_purchase_line_invalid');
        $terms = $identity['terms'];
        // Creation is only a lower bound, never an exact payment instant.
        // The paid completion snapshot supplies an upper bound at seconds resolution.
        $snapshot = $event['data']['object'] ?? [];
        abort_unless(preg_match('/\Aevt_[A-Za-z0-9]+\z/', $event['id'] ?? '') && ($event['type'] ?? null) === 'checkout.session.completed' && ($event['api_version'] ?? null) === $identity['api_version'] && ($event['livemode'] ?? null) === false && empty($event['account']) && ($snapshot['id'] ?? null) === $identity['checkout'] && ($snapshot['client_reference_id'] ?? null) === $identity['purchase'] && ($snapshot['customer'] ?? null) === $identity['customer'] && ($snapshot['livemode'] ?? null) === false && ($snapshot['mode'] ?? null) === 'payment' && ($snapshot['status'] ?? null) === 'complete' && ($snapshot['payment_status'] ?? null) === 'paid' && ($snapshot['payment_intent'] ?? null) === $intent['id'] && ($snapshot['amount_total'] ?? null) === $amount && ($snapshot['amount_subtotal'] ?? null) === $amount && ($snapshot['currency'] ?? null) === $currency, 409, 'credit_purchase_completion_event_unproven');
        abort_unless(is_int($identity['accepted_at']) && $identity['accepted_at'] >= $terms['effective_from'] && $identity['accepted_at'] < $terms['effective_until'] && is_int($charge['created'] ?? null) && is_int($event['created'] ?? null) && $charge['created'] >= $identity['accepted_at'] && $event['created'] >= $charge['created'] && $terms['effective_until'] >= $event['created'] + 1, 409, 'credit_purchase_frozen_window_unverified');

        return new self($identity, $line['id'], $intent['id'], $charge['id'], $charge['created'], $event['created'] + 1, $event['id'], self::digest([$identity, $session['id'], $line['id'], $intent['id'], $charge['id'], $charge['created'], $event['created'] + 1, $amount, $currency]));
    }
}
