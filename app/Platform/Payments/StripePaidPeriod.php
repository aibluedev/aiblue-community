<?php

namespace App\Platform\Payments;

/** Canonical fixed-price invoice line and exclusive paid-through boundary. */
final class StripePaidPeriod
{
    public static function contains(int $start, int $end, int $timestamp): bool
    {
        return $timestamp >= $start && $timestamp < $end;
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @param  array<string, mixed>  $sub
     * @return array{start:int,end:int}|null
     */
    public static function window(array $invoice, array $sub, string $customer, string $price, string $currency, int $minor): ?array
    {
        abort_unless(($invoice['parent']['subscription_details']['subscription'] ?? null) === $sub['id'] && ($invoice['customer'] ?? null) === $customer && ($invoice['livemode'] ?? null) === ($sub['livemode'] ?? null) && ($invoice['currency'] ?? null) === $currency && ($invoice['test_clock'] ?? null) === ($sub['test_clock'] ?? null), 422, 'billing_invoice_scope_invalid');
        if (($invoice['status'] ?? null) !== 'paid') {
            return null;
        }
        $lines = $invoice['lines']['data'] ?? [];
        abort_unless(($invoice['lines']['has_more'] ?? true) === false && count($lines) === 1, 422, 'billing_paid_period_shape_unsupported');
        $line = $lines[0];
        $item = $sub['items']['data'][0];
        abort_unless(($line['pricing']['price_details']['price'] ?? null) === $price && ($line['parent']['subscription_item_details']['subscription_item'] ?? null) === $item['id'] && ($line['parent']['subscription_item_details']['proration'] ?? true) === false && ($line['quantity'] ?? null) === 1 && ($line['currency'] ?? null) === $currency && ($line['amount'] ?? null) === $minor && ($invoice['amount_paid'] ?? -1) >= $minor && is_int($line['period']['start'] ?? null) && is_int($line['period']['end'] ?? null) && $line['period']['end'] > $line['period']['start'], 422, 'billing_paid_period_unproven');

        return ['start' => $line['period']['start'], 'end' => $line['period']['end']];
    }
}
