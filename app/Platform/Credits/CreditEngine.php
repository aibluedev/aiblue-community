<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerExecutionPolicy;
use App\Contracts\HostedAllowanceFunding;
use App\Contracts\HostedGatewayPolicy;
use App\Models\User;
use App\Platform\AI\NativeSearchLimit;
use App\Platform\AI\Operator;
use App\Platform\AI\Scope;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Additive accounting. Legacy executions without a frozen credit record are never back-billed. */
final class CreditEngine
{
    public function __construct(private Scope $s, private CreditSettings $settings, private Pricing $pricing, private UsageNormalizer $normalizer) {}

    /**
     * @param array<string,mixed> $metadata
     * @return array<string,mixed> */
    public function freeze(string $w, string $provider, string $api, string $model, array $metadata = [], ?bool $managed = null): array
    {
        // Preserve the existing enrollment path where Hosted Billing is installed independently.
        $managed ??= ! app()->bound(HostedGatewayPolicy::class);
        $f = $this->settings->freeze($w, $provider, $api, $model, $managed);
        if (! $managed) {
            $f['customer_managed_provider'] = true;
        }
        $f['web_search'] = (bool) ($metadata['web_search'] ?? false);
        $f['native_search_max_calls'] = NativeSearchLimit::freeze($provider, $f['web_search']);
        $f['account_id'] = null;
        $f['subsidized_free'] = false;
        $principal = app(TenantContext::class)->userId();
        $this->assertPublicChatFunding($w, $principal, $f);
        $hosted = $managed && app()->bound(HostedAllowanceFunding::class) ? app(HostedAllowanceFunding::class)->freeze($w, $principal, $provider) : null;
        if ($hosted !== null) {
            abort_unless($api === UsageNormalizer::api($provider) && $f['debit_enabled']
                && ($f['rate']['synthetic'] ?? null) === app()->environment('testing')
                && $f['policy']['kind'] === 'licensed_hosted', 422, 'hosted_execution_pricing_required');
            $f['hosted_allowance'] = $hosted;
            $f['account_id'] = $hosted['period'];
            $f['customer_execution_policy'] = null;

            return $f;
        }
        if ($f['debit_enabled']) {
            $account = app(PlanFoundation::class)->executionAccount($f['policy']['account_scope'], $w);
            $f['account_id'] = $account->id;
            $plan = Scope::decode($account->plan_snapshot);
            $f['plan_reference'] = ['id' => $plan['id'], 'version' => $plan['version'], 'manual_entitlement' => true, 'payment_received' => false];
            $f['subsidized_free'] = (bool) $f['policy']['waive_free'] && $account->plan_id === app(PlanFoundation::class)->free()['id'];
        }

        // Manual plan provenance and waiver above remain independent of Billing.
        $f['customer_execution_policy'] = app(CustomerExecutionPolicy::class)->freeze($w, $principal);

        return $f;
    }

    /**
     * @param  array<string,mixed>  $f
     */
    public function record(string $w, string $project, string $subject, string $kind, array $f): string
    {
        abort_unless(in_array($kind, ['run', 'operation'], true), 422);
        $table = $kind === 'run' ? 'ai_runs' : 'ai_processing_operations';
        $r = $this->s->get($table, $w, $subject);
        abort_unless($r->project_id === $project && $r->principal_id === app(TenantContext::class)->userId(), 404);
        $id = (string) Str::uuid();
        $json = Scope::json($f);
        DB::table('credit_executions')->insert(['id' => $id, 'tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $w, 'principal_id' => $r->principal_id, 'project_id' => $project, $kind.'_id' => $subject, 'snapshot' => $json, 'digest' => hash('sha256', self::canonical($f)), 'created_at' => now()]);

        return $id;
    }

    public function forRun(string $w, string $run): ?\stdClass
    {
        return app(CreditAccountingScope::class)->table('credit_executions', $w)->where('run_id', $run)->first();
    }

    /** @param array<string,mixed> $funding */
    private function assertPublicChatFunding(string $workspace, int $principal, array $funding, bool $dispatch = false): void
    {
        $user = User::findOrFail($principal);
        if ($user->public_chat_workspace_id !== $workspace) {
            return;
        }
        abort_unless($user->hasEnabledTwoFactorAuthentication(), 403, 'public_chat_mfa_required');
        abort_unless(PublicChatOnboarding::isBounded($funding), 422, 'public_chat_credit_policy_required');
        if ($dispatch) {
            $live = $this->settings->freeze($workspace, $funding['provider'], $funding['api'], $funding['model'], false);
            abort_unless(PublicChatOnboarding::isBounded($live) && $live['policy']['id'] === $funding['policy']['id'], 403, 'public_chat_credit_policy_changed');
        }
    }

    /** Verified frozen descriptor plus live policy at the final paid transport boundary. */
    public function assertRunPolicy(string $w, string $run, ?string $fundingMode = null): void
    {
        app(TenantContext::class)->authorizeWorkspace($w);
        $record = $this->forRun($w, $run);
        $frozen = $record ? Scope::decode($this->execution($w, $record->id)->snapshot) : [];
        if ($fundingMode !== null) {
            $expected = isset($frozen['hosted_allowance']) ? 'hosted_allowance'
                : (($frozen['debit_enabled'] ?? false) ? 'installation_credits' : 'provider_direct');
            abort_unless($fundingMode === $expected, 403, 'execution_funding_changed');
        }
        $principal = app(TenantContext::class)->userId();
        $this->assertPublicChatFunding($w, $principal, $frozen, true);
        $this->assertHosted($w, $principal, $frozen);
        if (! isset($frozen['hosted_allowance'])) {
            app(CustomerExecutionPolicy::class)->assertCanExecute($w, $principal, $frozen['customer_execution_policy'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>  $frozen
     */
    private function assertHosted(string $w, int $principal, array $frozen): void
    {
        if (($frozen['customer_managed_provider'] ?? false) === true) {
            abort_if(isset($frozen['hosted_allowance']), 422, 'hosted_execution_funding_changed');

            return;
        }
        if (! isset($frozen['hosted_allowance']) && app()->bound(HostedGatewayPolicy::class)) {
            // Predecessor BYOK snapshots have no marker. A later enrollment does not change their funding.
            return;
        }
        if (app()->bound(HostedAllowanceFunding::class)) {
            app(HostedAllowanceFunding::class)->assertActive($w, $principal, $frozen['hosted_allowance'] ?? null);
        } else {
            abort_if(isset($frozen['hosted_allowance']), 422, 'hosted_execution_funding_unavailable');
        }
    }

    /**
     * The frozen account identity is sufficient for incurred accounting across periods.
     *
     * @param  array<string, mixed>  $frozen
     */
    private function fundingAccount(string $id, int $principal, array $frozen): Builder
    {
        $account = DB::table('plan_accounts')->where('id', $id);
        $hosted = $frozen['hosted_allowance'] ?? null;
        if ($hosted === null) {
            return $account->where('user_id', $principal);
        }
        abort_unless($id === $hosted['period'] && $id === $frozen['account_id'], 409, 'credit_funding_identity_conflict');

        return $account->where('user_id', $hosted['beneficiary'])->where('tenant_id', $hosted['tenant'])
            ->whereNull('workspace_id')->where('scope_key', HostedAllowanceWallets::scopeKey($id));
    }

    public function forOperation(string $w, string $operation): ?\stdClass
    {
        return app(CreditAccountingScope::class)->table('credit_executions', $w)->where('operation_id', $operation)->first();
    }

    /**
     * @param  array<string, mixed>|null  $origin
     */
    private function execution(string $w, string $id, bool $incurred = false, ?array $origin = null): \stdClass
    {
        $e = app(CreditAccountingScope::class)->table('credit_executions', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($e->principal_id !== app(TenantContext::class)->userId()) {
            if ($incurred) {
                abort_unless($origin !== null, 403, 'captured_receipt_recovery_required');
                app(CreditAccountingScope::class)->assertOperatorOrigin($w, $e, $origin['kind'], $origin['id']);
            } else {
                Operator::authorize();
            }
        }
        abort_unless(hash_equals($e->digest, hash('sha256', self::canonical(Scope::decode($e->snapshot)))), 409, 'credit_snapshot_integrity_failed');

        return $e;
    }

    /** Canonicalize decoded JSON maps: PostgreSQL jsonb does not preserve input key order. */
    private static function canonical(mixed $value): string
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

        return Scope::json($sort($value));
    }

    private function key(\stdClass $e, string $step): string
    {
        return $e->id.':'.$step;
    }

    /**
     * @param array<string,mixed> $data */
    private function event(\stdClass $e, string $type, string $key, array $data = [], bool $captured = false): void
    {
        $write = fn () => ManagementEvents::record($type, $e->principal_id, ['schema_version' => 1, 'execution_id' => $e->id, ...$data], $e->tenant_id, $e->workspace_id, 'credit:'.hash('sha256', $type.':'.$key));
        if (! $captured) {
            $write();

            return;
        }
        try {
            DB::transaction($write);
        } catch (\Throwable) {
            // Receipt/settlement/release evidence is the recoverable source of truth.
        }
    }

    /**
     * The envelope preholds this estimate on the same account used by ordinary runs.
     * A provider-direct run still needs an explicit price to establish a bound.
     *
     * @param  array<string,mixed>  $funding
     * @return array{credits:int,currency:string,cost_nanos:string}
     */
    public function envelopeQuote(array $funding, int $units, int $output): array
    {
        abort_unless(isset($funding['rate'], $funding['policy']) && ! isset($funding['hosted_allowance']), 422, 'scoped_execution_pricing_required');
        $quote = $this->pricing->reserve($funding, $units, $output, false, false, $funding['api']);
        $credits = $funding['debit_enabled'] && ! $funding['subsidized_free'] ? $quote['credits'] : 0;
        abort_unless($credits <= $funding['policy']['max_credits_per_attempt'], 422, 'credit_request_exceeds_policy_cap');

        return ['credits' => $credits, 'currency' => $quote['currency'], 'cost_nanos' => $quote['cost_nanos']];
    }

    /** @param array<string,mixed> $funding */
    public function adjustEnvelopeHold(string $w, array $funding, int $delta): void
    {
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($w);
        if ($delta === 0) {
            return;
        }
        $account = $this->fundingAccount($funding['account_id'], $context->userId(), $funding)->lockForUpdate()->firstOrFail();
        abort_if($delta > max(0, $account->credit_balance - $account->credit_reserved), 422, 'credit_balance_insufficient');
        abort_if($account->credit_reserved + $delta < 0, 409, 'credit_reservation_integrity_failed');
        DB::table('plan_accounts')->where('id', $account->id)->increment('credit_reserved', $delta);
    }

    /** Must run in the same tenant transaction as attempt creation, before any paid dispatch. */
    public function reserve(string $w, string $id, string $step, int $units, int $output, bool $counted, ?string $attempt = null, ?int $envelopeCredits = null): void
    {
        app(TenantContext::class)->authorizeWorkspace($w); // Accounting capability cannot admit new work.
        $e = $this->execution($w, $id);
        $f = Scope::decode($e->snapshot);
        $this->assertHosted($w, $e->principal_id, $f);
        $key = $this->key($e, $step);
        $q = app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('attempt_key', $key);
        $old = $q->lockForUpdate()->first();
        if ($old && in_array($old->state, ['settled', 'released'], true)) {
            abort(409, 'credit_attempt_already_closed');
        }
        $needed = 0;
        if ($f['debit_enabled']) {
            abort_unless(now()->greaterThanOrEqualTo($f['policy']['effective_from']) && now()->lessThan($f['policy']['effective_until']) && now()->lessThan($f['rate']['effective_until']), 422, 'credit_pricing_expired_before_dispatch');
            $quote = $this->pricing->reserve($f, $units, $output, $counted, $f['web_search'], $f['api']);
            $needed = $f['subsidized_free'] ? 0 : $quote['credits'];
            abort_unless($needed <= $f['policy']['max_credits_per_attempt'], 422, 'credit_request_exceeds_policy_cap');
            $account = $this->fundingAccount($f['account_id'], $e->principal_id, $f)->lockForUpdate()->firstOrFail();
            if ($envelopeCredits !== null) {
                abort_unless($old === null && $attempt === null && $envelopeCredits === $needed && $account->credit_reserved >= $needed, 409, 'credit_reservation_integrity_failed');
            } else {
                $extra = $needed - ($old->units ?? 0);
                abort_if($extra > max(0, $account->credit_balance - $account->credit_reserved), 422, 'credit_balance_insufficient');
                DB::table('plan_accounts')->where('id', $account->id)->increment('credit_reserved', $extra);
            }
        }
        if ($old) {
            abort_if($old->attempt_id !== null && $old->attempt_id !== $attempt, 409, 'credit_attempt_binding_conflict');
            $q->update(['attempt_id' => $attempt, 'units' => $needed, 'updated_at' => now()]);
        } else {
            $this->s->insert('credit_reservations', $w, ['execution_id' => $id, 'attempt_key' => $key, 'account_id' => $f['account_id'], 'attempt_id' => $attempt, 'units' => $needed]);
        }
        if (! isset($f['hosted_allowance'])) {
            app(CustomerExecutionPolicy::class)->reserve($w, $e->principal_id, $key, $f['customer_execution_policy'] ?? null);
        }
        $this->event($e, 'credit.reserved', $key.':'.($attempt ?? 'admission'), ['reservation_units' => $needed, 'estimated' => true, 'step' => $step]);
    }

    /** @return array<string,mixed> */
    public function scopedRunAccounting(string $w, \stdClass $run, string $currency): array
    {
        abort_unless((int) $run->principal_id === app(TenantContext::class)->userId(), 404);
        $execution = $this->forRun($w, $run->id);
        $accounting = app(CreditAccountingScope::class);
        $hold = $accounting->table('credit_reservations', $w)->where('execution_id', $execution->id)->firstOrFail();
        $settlement = $accounting->table('credit_settlements', $w)->where('execution_id', $execution->id)->first();
        $receipts = $accounting->table('credit_usage_receipts', $w)->where('execution_id', $execution->id);
        $receipt = $settlement ? $receipts->where('id', $settlement->receipt_id)->first() : $receipts->orderByDesc('created_at')->orderByDesc('id')->first();
        $reported = $receipt ? Scope::decode($receipt->normalized)['reported_model'] ?? null : null;
        $heldUnits = (int) $this->s->table('ai_holds', $w)->where('run_id', $run->id)->where('state', 'held')->value('units');

        return [
            'held_units' => $heldUnits,
            'held_credits' => (int) $hold->units,
            'usage_units' => (int) $this->s->table('ai_usage', $w)->where('run_id', $run->id)->sum('units'),
            'settled_credits' => $settlement ? (int) $settlement->credits : null,
            'cost_nanos' => $settlement ? (string) $settlement->cost_nanos : null,
            'currency' => $settlement->currency ?? $currency,
            'financial_state' => $hold->state === 'held' ? 'reserved' : $hold->state,
            'receipt' => $receipt?->id,
            'reported_model' => is_string($reported) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,159}\z/', $reported) === 1 ? $reported : null,
        ];
    }

    /** Funding preview only. Actual holds remain atomic at admission/dispatch.
     * @return array{pricing_sha256:string} */
    public function previewFunding(string $w, string $provider, string $model, int $units, int $output, bool $counted, bool $web): array
    {
        $f = $this->freeze($w, $provider, UsageNormalizer::api($provider), $model, ['web_search' => $web]);
        $principal = app(TenantContext::class)->userId();
        if (! isset($f['hosted_allowance'])) {
            app(CustomerExecutionPolicy::class)->assertCanExecute($w, $principal, $f['customer_execution_policy']);
        }
        if ($f['debit_enabled']) {
            $quote = $this->pricing->reserve($f, $units, $output, $counted, $web, $f['api']);
            $credits = $f['subsidized_free'] ? 0 : $quote['credits'];
            $account = $this->fundingAccount($f['account_id'], $principal, $f)->firstOrFail();
            abort_unless($credits <= $f['policy']['max_credits_per_attempt'] && $credits <= $account->credit_balance - $account->credit_reserved, 422, 'credit_balance_insufficient');
        }
        unset($f['frozen_at']);

        return ['pricing_sha256' => hash('sha256', Scope::json($f))];
    }

    /**
     * @param array<string,mixed> $usage
     * @return array<string,mixed> */
    public function receive(string $w, string $id, string $step, array $usage, string $basis, ?string $reference = null): array
    {
        $e = $this->execution($w, $id, true);
        $f = Scope::decode($e->snapshot);
        $key = $this->key($e, $step);
        // Bind capture to an admitted attempt, before any optional callback.
        $hold = app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $id)->where('attempt_key', $key)->firstOrFail();
        abort_unless($hold->account_id === $f['account_id'], 409, 'credit_funding_identity_conflict');
        $n = $this->normalizer->normalize($f['provider'], $f['api'], $f['model'], $usage, ['web_search' => $f['web_search'], 'basis' => $basis]);
        $hash = hash('sha256', self::canonical($n));
        $settled = app(CreditAccountingScope::class)->table('credit_settlements', $w)->where('attempt_key', $key)->first();
        if ($settled) {
            $receipt = app(CreditAccountingScope::class)->get('credit_usage_receipts', $w, $settled->receipt_id);
            abort_unless(hash_equals($receipt->receipt_hash, $hash), 409, 'credit_settlement_receipt_conflict');
        } else {
            $quote = $this->pricing->quote($n, $f);
            $receipt = app(CreditAccountingScope::class)->table('credit_usage_receipts', $w)->where('attempt_key', $key)->where('receipt_hash', $hash)->first();
            if (! $receipt) {
                $receiptId = (string) Str::uuid();
                DB::table('credit_usage_receipts')->insert(['id' => $receiptId, 'tenant_id' => $e->tenant_id, 'workspace_id' => $w, 'execution_id' => $id, 'attempt_key' => $key, 'receipt_hash' => $hash, 'normalized' => Scope::json($n), 'quote' => Scope::json($quote), 'basis' => $basis, 'reference' => $reference, 'created_at' => now()]);
                $receipt = app(CreditAccountingScope::class)->get('credit_usage_receipts', $w, $receiptId);
            }
        }

        return $this->settleKnown($w, $e, $receipt);
    }

    /**
     * Pure captured-evidence recovery: no new usage, rates, period or provider dispatch.
     *
     * @return array<string, mixed>
     */
    public function reconcileReceipt(string $w, string $receipt): array
    {
        $scope = app(CreditAccountingScope::class);

        return $scope->withOrigin($w, 'receipt', $receipt, function () use ($w, $receipt, $scope) {
            $r = $scope->get('credit_usage_receipts', $w, $receipt);

            return $this->settleKnown($w, $this->execution($w, $r->execution_id, true, ['kind' => 'receipt', 'id' => $receipt]), $r);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function settleKnown(string $w, \stdClass $e, \stdClass $receipt): array
    {
        try {
            return DB::transaction(fn () => $this->settleCaptured($w, $e, $receipt));
        } catch (\Throwable) {
            // Capture is outside this savepoint. Its immutable lineage remains
            // pending even if authorization or the mutable hold update fails too.
            try {
                DB::transaction(fn () => app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $e->id)->where('attempt_key', $receipt->attempt_key)->whereNotIn('state', ['settled', 'released'])->update(['state' => 'unresolved', 'reason' => 'accounting_review_required', 'updated_at' => now()]));
            } catch (\Throwable) {
                // No settlement for a captured receipt is itself a durable pending disposition.
            }

            return ['status' => 'unresolved', 'issues' => ['accounting_review_required'], 'receipt_id' => $receipt->id];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function settleCaptured(string $w, \stdClass $e, \stdClass $receipt): array
    {
        $f = Scope::decode($e->snapshot);
        $key = $receipt->attempt_key;
        $quote = Scope::decode($receipt->quote);
        $hold = app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $e->id)->where('attempt_key', $key)->lockForUpdate()->firstOrFail();
        abort_unless($hold->account_id === $f['account_id'], 409, 'credit_funding_identity_conflict');
        $account = $f['debit_enabled'] ? $this->fundingAccount($f['account_id'], $e->principal_id, $f)->lockForUpdate()->firstOrFail() : null;
        // Account lock precedes callback locks, including those retained after its savepoint.
        if (($f['customer_execution_policy'] ?? null) !== null) {
            app(ExecutionPolicyAccounting::class)->knownReceipt($w, $receipt->id);
        }
        $settled = app(CreditAccountingScope::class)->table('credit_settlements', $w)->where('attempt_key', $key)->first();
        if ($settled) {
            abort_unless($settled->receipt_id === $receipt->id, 409, 'credit_settlement_receipt_conflict');
            $this->settlementEvents($e, $settled);

            return ['status' => 'settled', 'id' => $settled->id, 'credits' => $settled->credits];
        }
        if ($quote['status'] !== 'priced') {
            app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('id', $hold->id)->update(['state' => $f['debit_enabled'] ? 'unresolved' : 'unpriced_byok', 'reason' => 'usage_or_pricing_incomplete', 'updated_at' => now()]);
            $this->event($e, 'credit.unresolved', $receipt->id, ['reason' => 'usage_or_pricing_incomplete', 'funds_retained' => (bool) $f['debit_enabled']], true);

            return ['status' => $f['debit_enabled'] ? 'unresolved' : 'unpriced_byok', 'issues' => $quote['issues']];
        }
        $charge = $f['debit_enabled'] && ! $f['subsidized_free'] ? $quote['credits'] : 0;
        if ($account && ($charge > $f['policy']['max_credits_per_attempt'] || $charge > $account->credit_balance - $account->credit_reserved + $hold->units)) {
            app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('id', $hold->id)->update(['state' => 'unresolved', 'reason' => 'funding_shortfall_or_policy_cap', 'updated_at' => now()]);
            $this->event($e, 'credit.unresolved', $receipt->id.':funding', ['reason' => 'funding_shortfall_or_policy_cap', 'funds_retained' => true], true);

            return ['status' => 'unresolved', 'issues' => ['funding_shortfall_or_policy_cap']];
        }
        $settlement = (string) Str::uuid();
        $entry = null;
        if ($charge > 0) {
            $entry = (string) Str::uuid();
            DB::table('credit_entries')->insert(['id' => $entry, 'account_id' => $account->id, 'tenant_id' => $account->tenant_id, 'workspace_id' => $account->workspace_id, 'delta' => -$charge, 'balance_after' => $account->credit_balance - $charge, 'reason' => 'Provider usage settlement / '.$settlement, 'idempotency_key' => 'usage:'.$settlement, 'request_hash' => $receipt->receipt_hash, 'actor_id' => app(TenantContext::class)->userId(), 'kind' => 'provider_usage', 'created_at' => now()]);
        }
        if ($account) {
            DB::table('plan_accounts')->where('id', $account->id)->update(['credit_balance' => $account->credit_balance - $charge, 'credit_reserved' => $account->credit_reserved - $hold->units]);
        }
        $events = ['settled' => ['settlement_id' => $settlement, 'credits' => $charge, 'currency' => $quote['currency'], 'covered_cost_nanos' => $quote['cost_nanos'], 'sale_value_nanos' => $quote['sale_nanos'], 'payment_received' => false], 'released' => ['released_units' => max(0, $hold->units - $charge), 'basis' => 'known_usage_settlement']];
        DB::table('credit_settlements')->insert(['id' => $settlement, 'tenant_id' => $e->tenant_id, 'workspace_id' => $w, 'execution_id' => $e->id, 'attempt_key' => $key, 'receipt_id' => $receipt->id, 'entry_id' => $entry, 'currency' => $quote['currency'], 'cost_nanos' => $quote['cost_nanos'], 'sale_nanos' => $quote['sale_nanos'], 'credits' => $charge, 'debit_enabled' => $f['debit_enabled'], 'outbox_evidence' => Scope::json($events), 'created_at' => now()]);
        app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('id', $hold->id)->update(['units' => 0, 'state' => 'settled', 'reason' => null, 'updated_at' => now()]);
        $this->settlementEvents($e, app(CreditAccountingScope::class)->get('credit_settlements', $w, $settlement));

        return ['status' => 'settled', 'id' => $settlement, 'credits' => $charge];
    }

    private function settlementEvents(\stdClass $e, \stdClass $settlement): void
    {
        if ($settlement->outbox_evidence === null) {
            return;
        } // No invented legacy events.
        $events = Scope::decode($settlement->outbox_evidence);
        $this->event($e, 'credit.settled', $settlement->attempt_key, $events['settled'], true);
        $this->event($e, 'credit.released', $settlement->attempt_key, $events['released'], true);
    }

    /** An unknown provider outcome never becomes an assumed zero-cost receipt. */
    public function unresolved(string $w, string $id, string $reason = 'provider_outcome_unknown'): void
    {
        $e = $this->execution($w, $id);
        app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $id)->where('state', 'held')->update(['state' => 'unresolved', 'reason' => $reason, 'updated_at' => now()]);
        $this->event($e, 'credit.unresolved', $id.':'.$reason, ['reason' => $reason, 'funds_retained' => (bool) Scope::decode($e->snapshot)['debit_enabled']]);
    }

    public function close(string $w, string $id): void
    {
        $e = $this->execution($w, $id, true);
        $holds = app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $id)->where('state', 'held')->whereNull('attempt_id')->orderBy('id')->lockForUpdate()->get();
        $f = Scope::decode($e->snapshot);
        foreach ($holds->pluck('account_id')->filter()->unique()->sort()->values() as $accountId) {
            $this->fundingAccount($accountId, $e->principal_id, $f)->lockForUpdate()->firstOrFail();
        }
        foreach ($holds as $hold) {
            if ($hold->account_id) {
                DB::table('plan_accounts')->where('id', $hold->account_id)->decrement('credit_reserved', $hold->units);
            }
            $evidence = ['kind' => 'admission_unsent', 'reservation_id' => $hold->id, 'execution_id' => $e->id];
            app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('id', $hold->id)->update(['state' => 'released', 'units' => 0, 'reason' => 'not_dispatched', 'policy_release_evidence' => Scope::json($evidence), 'updated_at' => now()]);
            if (($f['customer_execution_policy'] ?? null) !== null) {
                app(ExecutionPolicyAccounting::class)->releasedReservation($w, $hold->id);
            }
            $this->event($e, 'credit.released', $hold->attempt_key.':unsent', ['released_units' => $hold->units, 'basis' => 'not_dispatched'], true);
        }
    }

    /** Release only this newly proven-unsent attempt; accepted/uncertain work fails closed. */
    public function releaseNotDispatched(string $w, string $run, string $attempt): void
    {
        $e = $this->forRun($w, $run);
        if (! $e) {
            return;
        }
        $e = $this->execution($w, $e->id, true);
        $a = $this->s->get('ai_attempts', $w, $attempt);
        abort_unless($a->run_id === $run && in_array($a->state, ['cancelled_before_dispatch', 'not_dispatched'], true) && $a->response_id === null, 409, 'credit_dispatch_evidence_required');
        $hold = app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $e->id)->where('attempt_id', $attempt)->lockForUpdate()->first();
        if (! $hold || $hold->state === 'released') {
            return;
        }
        abort_unless($hold->state === 'held', 409, 'credit_dispatch_evidence_required');
        $f = Scope::decode($e->snapshot);
        if ($hold->account_id) {
            $account = $this->fundingAccount($hold->account_id, $e->principal_id, $f)->lockForUpdate()->firstOrFail();
            abort_unless($account->credit_reserved >= $hold->units, 409, 'credit_reservation_integrity_failed');
            DB::table('plan_accounts')->where('id', $account->id)->decrement('credit_reserved', $hold->units);
        }
        app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('id', $hold->id)->update(['state' => 'released', 'units' => 0, 'reason' => $a->state, 'policy_release_evidence' => Scope::json(['kind' => 'attempt_unsent', 'attempt_id' => $a->id, 'state' => $a->state]), 'updated_at' => now()]);
        if (($f['customer_execution_policy'] ?? null) !== null) {
            app(ExecutionPolicyAccounting::class)->releasedReservation($w, $hold->id);
        }
        $this->event($e, 'credit.released', $hold->attempt_key.':before-dispatch', ['released_units' => $hold->units, 'basis' => 'trusted_adapter_not_dispatched'], true);
    }

    /**
     * @param array<string,mixed> $usage
     * @return array<string,mixed>|null */
    public function receiveRun(string $w, string $run, string $attempt, array $usage, string $basis, ?string $reference = null): ?array
    {
        $e = $this->forRun($w, $run);
        if (! $e) {
            return null;
        }
        $a = $this->s->get('ai_attempts', $w, $attempt);
        abort_unless($a->run_id === $run, 404);
        $original = $this->s->table('ai_usage', $w)->where('attempt_id', $attempt)->first();
        $f = Scope::decode($e->snapshot);
        $n = $this->normalizer->normalize($f['provider'], $f['api'], $f['model'], $usage, ['web_search' => $f['web_search'], 'basis' => $basis]);
        if ($original && $n['total_tokens'] !== null) {
            abort_unless($n['total_tokens'] === $original->units, 409, 'credit_receipt_cannot_rewrite_token_usage');
        }

        return $this->receive($w, $e->id, (string) $a->step, $usage, $basis, $reference);
    }

    /**
     * @param array<string,mixed> $result */
    public function operationFinished(string $w, \stdClass $op, array $result): void
    {
        $e = $this->forOperation($w, $op->id);
        if (! $e) {
            return;
        }
        if ($op->state !== 'sending') {
            $this->close($w, $e->id);

            return;
        }
        if ($result['state'] === 'reconciling') {
            $this->unresolved($w, $e->id);

            return;
        }
        $basis = preg_match('/_(?:400|401|403|404|413|422|429)\z/', $result['error'] ?? '') === 1 ? 'provider_rejected' : 'provider_reported';
        $this->receive($w, $e->id, 'operation', $result['usage'] ?? [], $basis);
    }

    /** @param array<string,mixed> $result */
    public function processingReceipt(string $w, \stdClass $op, array $result): void
    {
        $e = $this->forOperation($w, $op->id);
        if (! $e) {
            return;
        }
        try {
            DB::transaction(fn () => $this->operationFinished($w, $op, $result));
        } catch (\Throwable) {
            $this->unresolved($w, $e->id, 'accounting_review_required');
        }
    }

    public function canContinue(string $w, string $run): bool
    {
        $e = $this->forRun($w, $run);
        if (! $e) {
            return true;
        }
        $f = Scope::decode($e->snapshot);

        return ! $f['debit_enabled'] || (! app(CreditAccountingScope::class)->table('credit_reservations', $w)->where('execution_id', $e->id)->where('state', 'unresolved')->exists()
            && ! app(CreditAccountingScope::class)->table('credit_usage_receipts', $w)->where('execution_id', $e->id)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('credit_settlements')->whereColumn('credit_settlements.attempt_key', 'credit_usage_receipts.attempt_key')->whereColumn('credit_settlements.execution_id', 'credit_usage_receipts.execution_id'))->exists());
    }
}
