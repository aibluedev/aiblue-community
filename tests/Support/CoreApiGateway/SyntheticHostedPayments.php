<?php

namespace Tests\Support\CoreApiGateway;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/** The candidate's canonical Stripe reads are served entirely in process. */
final class SyntheticHostedPayments
{
    public bool $renewed = false;

    public bool $renewalPaid = true;

    public readonly int $starts;

    public readonly int $renews;

    public readonly int $ends;

    public function __construct(private string $tenant, private bool $live = false, int $elapsedDays = 1)
    {
        $starts = now()->subDays($elapsedDays);
        $this->starts = $starts->timestamp;
        $this->renews = $starts->copy()->addMonthNoOverflow()->timestamp;
        $this->ends = $starts->copy()->addMonthsNoOverflow(2)->timestamp;
    }

    public function __invoke(Request $request)
    {
        if ($request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer '.($this->live ? 'rk_live_gatewayFixture' : 'sk_test_gatewayFixture'))) {
            throw new LogicException('Unexpected synthetic hosted payment request');
        }
        [$invoice, $payment, $from, $through, $reason] = $this->renewed
            ? ['in_renewed', 'pi_renewed', $this->renews, $this->ends, 'subscription_cycle']
            : ['in_first', 'pi_first', $this->starts, $this->renews, 'subscription_create'];

        $paid = ! $this->renewed || $this->renewalPaid;

        $checkout = $this->live ? 'cs_live_gateway' : 'cs_test_gateway';

        return Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
            '/v1/account' => ['id' => 'acct_gatewayFixture'],
            '/v1/checkout/sessions/'.$checkout => [
                'id' => $checkout, 'livemode' => $this->live, 'mode' => 'subscription', 'status' => 'complete',
                'payment_status' => 'paid', 'amount_total' => 100, 'currency' => 'usd', 'customer' => 'cus_gateway',
                'subscription' => 'sub_gateway', 'client_reference_id' => 'aiblue-hosted:gatewayFixture:'.$this->tenant,
            ],
            '/v1/subscriptions/sub_gateway' => [
                'id' => 'sub_gateway', 'customer' => 'cus_gateway', 'test_clock' => null, 'livemode' => $this->live,
                'collection_method' => 'charge_automatically', 'latest_invoice' => $invoice,
                'items' => ['has_more' => false, 'data' => [[
                    'id' => 'si_gateway', 'quantity' => 1, 'current_period_start' => $from, 'current_period_end' => $through,
                    'price' => ['id' => 'price_gateway', 'currency' => 'usd', 'unit_amount' => 100,
                        'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed']],
                ]]],
            ],
            '/v1/invoices/'.$invoice => [
                'id' => $invoice, 'parent' => ['subscription_details' => ['subscription' => 'sub_gateway']],
                'customer' => 'cus_gateway', 'currency' => 'usd', 'livemode' => $this->live, 'test_clock' => null,
                'status' => $paid ? 'paid' : 'open', 'billing_reason' => $reason,
                'amount_paid' => $paid ? 100 : 0, 'amount_remaining' => $paid ? 0 : 100,
                'lines' => ['has_more' => false, 'data' => [[
                    'amount' => 100, 'currency' => 'usd', 'quantity' => 1, 'period' => ['start' => $from, 'end' => $through],
                    'pricing' => ['price_details' => ['price' => 'price_gateway']],
                    'parent' => ['subscription_item_details' => ['subscription_item' => 'si_gateway', 'proration' => false]],
                ]]],
                'payments' => ['has_more' => false, 'data' => $paid ? [[
                    'invoice' => $invoice, 'livemode' => $this->live, 'currency' => 'usd', 'status' => 'paid', 'amount_paid' => 100,
                    'payment' => ['type' => 'payment_intent', 'payment_intent' => $payment],
                ]] : []],
            ],
            default => throw new LogicException('Unexpected synthetic hosted payment endpoint'),
        });
    }
}
