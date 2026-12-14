<?php

namespace App\Platform\Credits;

use App\Contracts\BillingHost;
use App\Contracts\CustomerCreditPurchases;
use App\Contracts\CustomerPaymentVerification;
use App\Contracts\VerifiedCreditPayment;
use App\Models\User;
use App\Platform\Commerce\Money;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Host owns the existing journal and account locks. Commercial code cannot mutate them. */
final class CreditPurchaseBridge implements CustomerCreditPurchases
{
    public function authorizePaymentReview(string $workspace): void
    {
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        $context->authorizeWorkspace($workspace);
        $actor = User::findOrFail($context->userId());
        abort_unless($actor->isActive() && $actor->is_operator && $actor->two_factor_confirmed_at, 403);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function terms(string $workspace, int $user): ?array
    {
        app(BillingHost::class)->customer($workspace, $user);
        if (! app(CustomerPaymentVerification::class)->available($workspace)) {
            return null;
        }
        $binding = DB::table('credit_policy_bindings')->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $workspace)->first();
        $p = $binding?->policy_id ? app(CreditSettings::class)->policy($binding->policy_id) : null;
        // Initial support has one real workspace wallet and no free-waiver ambiguity.
        if (! $p || ! $p['debit_enabled'] || $p['account_scope'] !== 'workspace' || $p['waive_free'] || strtotime($p['effective_from']) > time() || strtotime($p['effective_until']) < time() + 1860) {
            return null;
        }

        return ['schema' => 'customer-credit-conversion.v1', 'policy_id' => $p['id'], 'version' => $p['version'], 'currency' => $p['currency'], 'credit_value_nanos' => $p['credit_value_nanos'], 'account_scope' => 'workspace', 'effective_from' => strtotime($p['effective_from']), 'effective_until' => strtotime($p['effective_until']), 'expiry' => 'none', 'reversal' => 'manual_review_only'];
    }

    /**
     * @return array<string, mixed>
     */
    public function prepare(string $workspace, int $user): array
    {
        abort_unless($user === app(TenantContext::class)->userId() && DB::transactionLevel() > 0, 403);
        $terms = $this->terms($workspace, $user);
        abort_unless($terms !== null, 409, 'credit_purchase_policy_prerequisite');
        $account = app(PlanFoundation::class)->customerFundingAccount($workspace, $user);

        return ['terms' => $terms, 'funding_account' => $account->id];
    }

    public function lockFunding(string $workspace, int $user, string $account): void
    {
        abort_unless(DB::transactionLevel() > 0, 409, 'credit_purchase_transaction_required');
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);
        if ($user === $context->userId()) {
            app(BillingHost::class)->customer($workspace, $user);
        } else {
            $this->authorizePaymentReview($workspace);
        }
        // A lock conveys no buyer access, balance, new account or grant authorization.
        // Exclude identity changes without blocking the wallet FK's KEY SHARE.
        DB::table('users')->where('id', $user)->lock('FOR NO KEY UPDATE')->firstOrFail();
        DB::table('plan_accounts')->where('id', $account)->where('user_id', $user)
            ->where('tenant_id', $context->tenantId())->where('workspace_id', $workspace)
            ->where('scope_key', 'workspace:'.$workspace)->lockForUpdate()->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(string $workspace, int $user): array
    {
        app(BillingHost::class)->customer($workspace, $user);
        $summary = app(PlanFoundation::class)->summary($user, $workspace);

        return ['unit' => 'internal_credit', 'debit_enabled' => $summary['automatically_debits_ai_usage'], 'accounts' => array_map(fn ($a) => ['scope' => $a['scope'], 'balance' => $a['credits'], 'reserved' => $a['reserved'], 'available' => $a['available']], $summary['accounts']), 'usage_url' => '/settings/usage'];
    }

    /**
     * @return array<string, mixed>
     */
    public function grant(string $workspace, int $user, string $purchase): array
    {
        $context = app(TenantContext::class);
        $this->authorizeGrant($workspace, $user);
        // Host enforces funding-first independently of module entry points.
        $funding = app(CustomerPaymentVerification::class)->funding($workspace, $user, $purchase);
        $this->lockFunding($workspace, $user, $funding);
        app(BillingHost::class)->customer($workspace, $user);
        // The verifier owns provider access and local associations. No caller DTO accepted.
        $verified = app(CustomerPaymentVerification::class)->verify($workspace, $user, $purchase);
        $this->authorizeGrant($workspace, $user);
        $i = $verified->identity;
        abort_unless($i['tenant'] === $context->tenantId() && $i['workspace'] === $workspace && $i['user'] === $user && $i['purchase'] === $purchase && $i['livemode'] === false && $i['funding_account'] === $funding, 403);
        $terms = $i['terms'];
        $policy = app(CreditSettings::class)->policy($terms['policy_id']);
        abort_unless($terms['schema'] === 'customer-credit-conversion.v1' && $terms['account_scope'] === 'workspace' && $terms['expiry'] === 'none' && $terms['reversal'] === 'manual_review_only' && $policy['version'] === $terms['version'] && $policy['currency'] === $terms['currency'] && $policy['credit_value_nanos'] === $terms['credit_value_nanos'] && $policy['account_scope'] === 'workspace' && $policy['debit_enabled'] && ! $policy['waive_free'] && strtotime($policy['effective_from']) === $terms['effective_from'] && strtotime($policy['effective_until']) === $terms['effective_until'], 409, 'credit_purchase_frozen_terms_invalid');
        abort_unless(is_int($i['units']) && $i['units'] > 0 && $i['units'] <= 1000000000 && $i['currency'] === $terms['currency'], 422);
        $nanos = Decimal::nanos(Money::fromMinor((string) $i['amount_minor'], $i['currency'])->decimal());
        abort_unless(bccomp($nanos, bcmul((string) $i['units'], $terms['credit_value_nanos'], 0), 0) === 0, 422, 'credit_purchase_conversion_mismatch');

        return DB::transaction(function () use ($workspace, $user, $purchase, $verified, $i, $terms, $context) {
            DB::table('users')->where('id', $user)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $account = DB::table('plan_accounts')->where('id', $i['funding_account'])->where('user_id', $user)->where('tenant_id', $context->tenantId())->where('workspace_id', $workspace)->where('scope_key', 'workspace:'.$workspace)->lockForUpdate()->firstOrFail();
            $economic = VerifiedCreditPayment::digest([$i['merchant'], $i['account'], $i['livemode'], $i['checkout'], $verified->line]);
            $entry = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'aiblue:customer-credit-entry:'.$economic);
            $binding = VerifiedCreditPayment::digest([$i, $verified->line, $verified->intent, $verified->charge, $verified->confirmedBefore, $verified->evidenceSha256]);
            $old = DB::table('credit_entries')->where('id', $entry)->first();
            if ($old) {
                abort_unless($old->account_id === $account->id && $old->request_hash === $binding, 409, 'credit_purchase_economic_identity_conflict');

                return ['id' => $entry, 'balance_after' => $old->balance_after];
            }
            $balance = $account->credit_balance + $i['units'];
            abort_unless($balance <= 1000000000000 && $balance >= $account->credit_reserved, 422, 'credit_balance_out_of_range');
            $this->authorizeGrant($workspace, $user);
            // Existing globally unique immutable outbox identity also serializes
            // competing beneficiaries; duplicate events cannot grant another wallet.
            ManagementEvents::record('credits.purchased', $user, ['schema' => 'customer-credit-purchase.v1', 'entry_id' => $entry, 'account_id' => $account->id, 'binding_sha256' => $binding, 'merchant_id' => $i['merchant'], 'stripe_account' => $i['account'], 'livemode' => $i['livemode'], 'checkout' => $i['checkout'], 'line' => $verified->line, 'payment_intent' => $verified->intent, 'charge' => $verified->charge, 'amount_minor' => $i['amount_minor'], 'currency' => $i['currency'], 'units' => $i['units'], 'terms' => $terms, 'payment_not_before' => $verified->notBefore, 'payment_confirmed_before' => $verified->confirmedBefore, 'time_resolution_seconds' => 1, 'evidence_sha256' => $verified->evidenceSha256], $context->tenantId(), $workspace, 'credit-purchase:'.$economic);
            DB::table('credit_entries')->insert(['id' => $entry, 'account_id' => $account->id, 'tenant_id' => $context->tenantId(), 'workspace_id' => $workspace, 'delta' => $i['units'], 'balance_after' => $balance, 'reason' => 'Verified sandbox credit purchase / '.$purchase, 'idempotency_key' => 'purchase:'.$economic, 'request_hash' => $binding, 'actor_id' => $context->userId(), 'kind' => 'purchase', 'created_at' => now()]);
            DB::table('plan_accounts')->where('id', $account->id)->update(['credit_balance' => $balance]);

            return ['id' => $entry, 'balance_after' => $balance];
        });
    }

    private function authorizeGrant(string $workspace, int $user): void
    {
        $this->authorizePaymentReview($workspace);
        app(BillingHost::class)->customer($workspace, $user);
        abort_unless(app(CustomerPaymentVerification::class)->available($workspace), 403);
    }
}
