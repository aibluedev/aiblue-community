<?php

namespace App\Platform\Commerce;

use App\Contracts\AffiliatePaymentAuthority;
use App\Platform\AI\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AffiliateConversions
{
    public function __construct(private AffiliateScope $scope, private Affiliates $affiliates, private AffiliateRules $rules) {}

    /** Trusted future Billing bridge, under the caller's existing authorized scope.
     * No route exposes this operation. Report-only PaymentEvents are not proof.
     *
     * @param array<string,mixed> $event */
    public function authenticated(?string $w, array $event): string
    {
        $authority = app(AffiliatePaymentAuthority::class)->verify($event);
        abort_unless(strlen($authority) >= 8 && strlen($authority) <= 120, 422, 'affiliate_invalid_payment_authority');

        return $this->scope->managed($w, fn () => $this->record($w, $event, 'real', $authority));
    }

    /** Explicit admin-only synthetic fixture. Never enters real financial totals.
     * @param array<string,mixed> $event */
    public function simulate(?string $w, array $event): string
    {
        return $this->scope->managed($w, fn () => $this->record($w, $event, 'simulated', 'SIMULATED administrator fixture'), true);
    }

    /** @param array<string,mixed> $event */
    private function record(?string $w, array $event, string $classification, string $authority): string
    {
        $fields = [
            'schema_version' => ['required', 'in:1'], 'program_id' => ['required', 'uuid'],
            'provider' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_-]{1,59}\z/'],
            'payment_account' => ['required', 'string', 'max:120'], 'external_id' => ['required', 'string', 'max:120'],
            'type' => ['required', 'in:purchase.confirmed,purchase.refunded,purchase.cancelled'],
            'purchase_id' => ['required', 'string', 'max:120'], 'customer_user_id' => ['required', 'integer', 'min:1'],
            'customer_reference' => ['required', 'string', 'max:120'], 'product' => ['required', 'string', 'max:120'],
            'currency' => ['required', Rule::in(array_keys(Currencies::MINOR_UNITS))],
            'amount_minor' => ['required', 'string', 'regex:/\A(?:0|[1-9]\d{0,29})\z/'],
            'eligible_minor' => ['required', 'string', 'regex:/\A(?:0|[1-9]\d{0,29})\z/'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
            'subscription_reference' => ['nullable', 'string', 'max:120'], 'period_reference' => ['nullable', 'string', 'max:120'],
        ];
        abort_unless(array_diff(array_keys($event), array_keys($fields)) === [], 422, 'affiliate_unknown_payment_field');
        $d = Validator::make($event, $fields)->validate();
        $d = [...$d, 'schema_version' => 1, 'customer_user_id' => (int) $d['customer_user_id'], 'occurred_at' => CarbonImmutable::parse($d['occurred_at'])->utc()->toIso8601String(), 'subscription_reference' => $d['subscription_reference'] ?? null, 'period_reference' => $d['period_reference'] ?? null];
        ksort($d);
        $p = $this->affiliates->program($w, $d['program_id'], true);
        abort_unless($p->payment_account === $d['payment_account'], 422, 'affiliate_payment_account_mismatch');
        $hash = hash('sha256', Scope::json([$classification, $d]));
        $events = $this->scope->table('affiliate_payment_events', $w)->where('program_id', $p->id)->where('provider', $d['provider'])->where('payment_account', $d['payment_account'])->where('classification', $classification);
        if ($old = (clone $events)->where('external_id', $d['external_id'])->first()) {
            abort_unless(hash_equals($old->request_hash, $hash), 409, 'affiliate_payment_event_conflict');

            return $old->conversion_id;
        }
        if ($d['type'] === 'purchase.confirmed') {
            abort_unless($this->affiliates->isEnabled($w), 422, 'affiliate_scope_disabled');
        }
        abort_unless(bccomp($d['amount_minor'], '0', 0) > 0 && bccomp($d['eligible_minor'], $d['amount_minor'], 0) <= 0, 422, 'affiliate_invalid_purchase_amount');
        Money::fromMinor($d['amount_minor'], $d['currency']);
        $conversions = $this->scope->table('affiliate_conversions', $w)->where('program_id', $p->id)->where('provider', $d['provider'])->where('payment_account', $d['payment_account'])->where('classification', $classification);
        $existing = (clone $conversions)->where('purchase_id', $d['purchase_id'])->first();
        $eventId = (string) Str::uuid();
        if ($d['type'] === 'purchase.confirmed') {
            abort_if($existing !== null, 409, 'affiliate_purchase_already_recorded');
            $signup = $this->scope->table('affiliate_signups', $w)->where('program_id', $p->id)->where('customer_user_id', $d['customer_user_id'])->firstOrFail();
            $rule = Scope::decode($signup->rule_snapshot);
            $a = $this->scope->table('affiliates', $w)->where('program_id', $p->id)->where('id', $signup->affiliate_id)->firstOrFail();
            abort_unless(($p->status === 'active' && $a->status === 'active') || $rule['deactivation_policy'] === 'honor_registered', 422, 'affiliate_inactive_conversion_policy');
            $occurred = strtotime($d['occurred_at']);
            abort_unless($occurred >= strtotime($signup->created_at) && $occurred <= strtotime($signup->expires_at), 422, 'affiliate_attribution_expired');
            abort_unless($rule['currency'] === $d['currency'] && in_array($d['product'], $rule['products'], true), 422, 'affiliate_ineligible_product_currency');
            $basis = $rule['basis'] === 'purchase_amount' ? $d['amount_minor'] : $d['eligible_minor'];
            $eligible = bccomp($basis, '0', 0) > 0;
            $same = $this->scope->table('affiliate_conversions', $w)->where('program_id', $p->id)->where('signup_id', $signup->id)->where('product', $d['product'])->where('classification', $classification)->where('commission_eligible', true);
            if ($rule['eligibility'] === 'one_time') {
                $eligible = $eligible && ! $same->exists();
            } else {
                abort_unless($d['subscription_reference'] && $d['period_reference'], 422, 'affiliate_recurring_period_required');
                $eligible = $eligible && ! $same->where('subscription_reference', $d['subscription_reference'])->where('period_reference', $d['period_reference'])->exists();
            }
            $id = $this->scope->insert('affiliate_conversions', $w, ['program_id' => $p->id, 'affiliate_id' => $signup->affiliate_id, 'signup_id' => $signup->id, 'provider' => $d['provider'], 'payment_account' => $d['payment_account'], 'purchase_id' => $d['purchase_id'], 'customer_reference' => $d['customer_reference'], 'product' => $d['product'], 'currency' => $d['currency'], 'amount_minor' => $d['amount_minor'], 'basis_minor' => $basis, 'classification' => $classification, 'rule_snapshot' => $signup->rule_snapshot, 'commission_eligible' => $eligible, 'subscription_reference' => $d['subscription_reference'], 'period_reference' => $d['period_reference']]);
            $commission = $eligible ? $this->rules->commission($rule, $basis) : '0';
            if (bccomp($commission, '0', 0) > 0) {
                $this->scope->insert('affiliate_commissions', $w, ['program_id' => $p->id, 'affiliate_id' => $signup->affiliate_id, 'conversion_id' => $id, 'cause_id' => $eventId, 'amount_minor' => $commission, 'currency' => $d['currency'], 'classification' => $classification]);
            }
            $affiliate = $signup->affiliate_id;
        } else {
            abort_unless($existing !== null, 422, 'affiliate_original_purchase_required');
            $id = $existing->id;
            $affiliate = $existing->affiliate_id;
            $signup = $this->scope->table('affiliate_signups', $w)->where('id', $existing->signup_id)->firstOrFail();
            abort_unless($signup->customer_user_id === $d['customer_user_id'] && $existing->customer_reference === $d['customer_reference'] && $existing->product === $d['product'] && $existing->currency === $d['currency'], 422, 'affiliate_refund_scope_mismatch');
            $rule = Scope::decode($existing->rule_snapshot);
            $gross = bcadd($existing->refunded_minor, $d['amount_minor'], 0);
            $refundedBasis = bcadd($existing->refunded_basis_minor, $rule['basis'] === 'purchase_amount' ? $d['amount_minor'] : $d['eligible_minor'], 0);
            abort_unless(bccomp($gross, $existing->amount_minor, 0) <= 0 && bccomp($refundedBasis, $existing->basis_minor, 0) <= 0, 422, 'affiliate_refund_exceeds_purchase');
            if ($d['type'] === 'purchase.cancelled') {
                abort_unless($gross === $existing->amount_minor && $refundedBasis === $existing->basis_minor, 422, 'affiliate_cancellation_amount_required');
            }
            $this->scope->table('affiliate_conversions', $w)->where('id', $id)->update(['refunded_minor' => $gross, 'refunded_basis_minor' => $refundedBasis, 'updated_at' => now()]);
            $original = $this->scope->table('affiliate_commissions', $w)->where('conversion_id', $id)->whereNull('original_commission_id')->first();
            if ($rule['refund_policy'] === 'reverse' && $original && bccomp($existing->basis_minor, '0', 0) > 0) {
                $total = $this->rules->round(bcdiv(bcmul($original->amount_minor, $refundedBasis, 0), $existing->basis_minor, 8), $rule['rounding']);
                $prior = $this->scope->table('affiliate_commissions', $w)->where('original_commission_id', $original->id)->selectRaw('COALESCE(SUM(amount_minor::numeric),0)::text AS amount')->first()->amount;
                $delta = bcadd($total, $prior, 0);
                if (bccomp($delta, '0', 0) > 0) {
                    $this->scope->insert('affiliate_commissions', $w, ['program_id' => $p->id, 'affiliate_id' => $affiliate, 'conversion_id' => $id, 'cause_id' => $eventId, 'original_commission_id' => $original->id, 'amount_minor' => bcsub('0', $delta, 0), 'currency' => $d['currency'], 'classification' => $classification]);
                }
            }
        }
        $this->scope->insert('affiliate_payment_events', $w, ['id' => $eventId, 'program_id' => $p->id, 'affiliate_id' => $affiliate, 'conversion_id' => $id, 'provider' => $d['provider'], 'payment_account' => $d['payment_account'], 'external_id' => $d['external_id'], 'type' => $d['type'], 'request_hash' => $hash, 'authority' => $authority, 'classification' => $classification]);
        $this->affiliates->event($w, $p->id, $d['type'], ['conversion_id' => $id, 'event_id' => $eventId, 'classification' => $classification, 'funds_transferred' => false], $affiliate);

        return $id;
    }
}
