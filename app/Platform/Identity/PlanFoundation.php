<?php

namespace App\Platform\Identity;

use App\Contracts\BillingHost;
use App\Contracts\CustomerSubscriptionAccess;
use App\Models\User;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PlanFoundation
{
    public const CAPABILITIES = ['chat', 'documents', 'knowledge', 'voice', 'sharing'];

    /** @return array<string,mixed> */
    private function snapshot(\stdClass $plan): array
    {
        return ['id' => $plan->id, 'name' => $plan->name, 'version' => $plan->version, 'manual_paid' => (bool) $plan->manual_paid, 'capabilities' => json_decode($plan->capabilities, true), 'payment_received' => false];
    }

    /** @return array<string,mixed> */
    public function free(): array
    {
        return $this->snapshot(DB::table('foundation_plans')->where('is_free', true)->firstOrFail());
    }

    /** @return list<array<string,mixed>> */
    public function catalog(): array
    {
        AuthenticationSettings::authorize();

        return $this->catalogProjection();
    }

    /**
     * Read-only host templates for an authorized workspace Billing administrator.
     *
     * @return list<array<string, mixed>>
     */
    public function billingCatalog(string $workspace): array
    {
        app(BillingHost::class)->authorize($workspace, true);

        return $this->catalogProjection();
    }

    /** @return list<array<string, mixed>> */
    private function catalogProjection(): array
    {
        return array_values(DB::table('foundation_plans')->orderByDesc('is_free')->orderBy('name')->get()->map(fn ($p) => [...$this->snapshot($p), 'is_free' => (bool) $p->is_free])->all());
    }

    /** @param array<string,mixed> $data */
    public function savePlan(array $data): string
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['id' => ['nullable', 'uuid'], 'name' => ['required', 'string', 'max:80'], 'manual_paid' => ['required', 'boolean'], 'capabilities' => ['required', 'array:chat,documents,knowledge,voice,sharing'], 'capabilities.*' => ['boolean'], 'version' => ['nullable', 'integer', 'min:1']])->validate();
        $d['version'] = isset($d['version']) ? (int) $d['version'] : null;
        $d['manual_paid'] = (bool) $d['manual_paid'];
        $d['capabilities'] = array_map(fn ($v) => (bool) $v, $d['capabilities']);
        abort_unless(count($d['capabilities']) === count(self::CAPABILITIES), 422);

        return DB::transaction(function () use ($d) {
            $old = isset($d['id']) ? DB::table('foundation_plans')->where('id', $d['id'])->lockForUpdate()->firstOrFail() : null;
            abort_if($old?->is_free, 422, 'free_plan_protected');
            abort_unless(($old->version ?? null) === ($d['version'] ?? null), 409);
            $id = $old->id ?? (string) Str::uuid();
            DB::table('foundation_plans')->updateOrInsert(['id' => $id], ['name' => $d['name'], 'manual_paid' => $d['manual_paid'], 'capabilities' => json_encode($d['capabilities']), 'version' => ($old->version ?? 0) + 1]);
            ManagementEvents::record('plan.configured', null, ['plan_id' => $id]);

            return $id;
        });
    }

    /** Explicit scoped authorization, never inferred from an entitlement.
     * @return array{key:string,tenant:?string,workspace:?string} */
    public function scope(string $kind, ?string $workspace, int $user): array
    {
        if ($kind === 'installation') {
            abort_unless($workspace === null, 422);

            return ['key' => 'installation', 'tenant' => null, 'workspace' => null];
        }
        $context = app(TenantContext::class);
        abort_unless(in_array($kind, ['tenant', 'workspace'], true), 422);
        abort_unless(DB::table('tenant_memberships')->where('tenant_id', $context->tenantId())->where('user_id', $user)->exists(), 404);
        if ($kind === 'workspace') {
            abort_unless(is_string($workspace), 422);
            app(UserDirectory::class)->authorize($workspace);
            abort_unless(DB::table('workspace_memberships')->where('workspace_id', $workspace)->where('user_id', $user)->exists(), 404);
        } else {
            $context->authorizeAdmin();
            abort_unless($workspace === null, 422);
        }

        return ['key' => $kind.':'.($workspace ?? $context->tenantId()), 'tenant' => $context->tenantId(), 'workspace' => $workspace];
    }

    /** @param array{key:string,tenant:?string,workspace:?string} $scope */
    private function account(int $user, array $scope, bool $paymentLock = false): \stdClass
    {
        // New payment preparation must coexist with FK KEY SHARE during usage
        // settlement. Legacy callers retain their existing serialization mode.
        User::whereKey($user)->lock($paymentLock ? 'FOR NO KEY UPDATE' : 'FOR UPDATE')->firstOrFail();
        $account = DB::table('plan_accounts')->where('user_id', $user)->where('scope_key', $scope['key'])->lockForUpdate()->first();
        if (! $account) {
            $free = $this->free();
            DB::table('plan_accounts')->insert(['id' => (string) Str::uuid(), 'user_id' => $user, 'scope_key' => $scope['key'], 'tenant_id' => $scope['tenant'], 'workspace_id' => $scope['workspace'], 'plan_id' => $free['id'], 'plan_snapshot' => json_encode($free)]);
            $account = DB::table('plan_accounts')->where('user_id', $user)->where('scope_key', $scope['key'])->lockForUpdate()->firstOrFail();
        }

        return $account;
    }

    /** Own funding account only; this is not a grant and never creates a balance.
     * Caller holds a verified tenant transaction; the existing journal/account lock is reused. */
    public function executionAccount(string $kind, string $workspace): \stdClass
    {
        $c = app(TenantContext::class);
        $c->authorizeWorkspace($workspace);
        abort_unless(in_array($kind, ['installation', 'tenant', 'workspace'], true), 422);
        $scope = ['key' => $kind === 'installation' ? 'installation' : $kind.':'.($kind === 'tenant' ? $c->tenantId() : $workspace), 'tenant' => $kind === 'installation' ? null : $c->tenantId(), 'workspace' => $kind === 'workspace' ? $workspace : null];

        return $this->account($c->userId(), $scope);
    }

    /** Verified payment beneficiary, workspace-only; reuse existing User/account locks. */
    public function customerFundingAccount(string $workspace, int $user): \stdClass
    {
        app(BillingHost::class)->customer($workspace, $user);
        $context = app(TenantContext::class);

        return $this->account($user, ['key' => 'workspace:'.$workspace, 'tenant' => $context->tenantId(), 'workspace' => $workspace], true);
    }

    public function assign(int $user, string $plan, string $kind, ?string $workspace, string $key): void
    {
        AuthenticationSettings::authorize();
        DB::transaction(function () use ($user, $plan, $kind, $workspace, $key) {
            $scope = $this->scope($kind, $workspace, $user);
            $account = $this->account($user, $scope);
            $snapshot = $this->snapshot(DB::table('foundation_plans')->where('id', $plan)->firstOrFail());
            $data = ['account_id' => $account->id, 'plan' => $snapshot, 'source' => 'manual_entitlement'];
            $old = DB::table('management_events')->where('idempotency_key', $key)->exists();
            ManagementEvents::record('plan.assigned', $user, $data, $scope['tenant'], $scope['workspace'], $key);
            if (! $old) {
                DB::table('plan_accounts')->where('id', $account->id)->update(['plan_id' => $plan, 'plan_snapshot' => json_encode($snapshot)]);
            }
        });
    }

    /** @return array<string,mixed> */
    public function adjust(int $user, int $delta, string $reason, string $kind, ?string $workspace, string $key): array
    {
        AuthenticationSettings::authorize();
        abort_unless($delta !== 0 && abs($delta) <= 1000000000 && mb_strlen($reason) >= 8 && mb_strlen($reason) <= 240, 422);

        return DB::transaction(fn () => $this->writeCredit($user, $delta, $reason, $this->scope($kind, $workspace, $user), $key, (int) auth()->id()));
    }

    public function fundPublicChat(User $user, string $workspace): void
    {
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        $policy = DB::table('user_management_settings')->where('id', 1)->where('registration_policy', 'verified')->value('public_chat_starter');
        $starter = $policy === null ? [] : json_decode($policy, true, 8, JSON_THROW_ON_ERROR);
        $credit = $starter['credits'] ?? null;
        abort_unless($user->id === auth()->id() && $user->public_chat_eligible && $user->public_chat_workspace_id === $workspace
            && ($starter['workspace'] ?? null) === $workspace && ($starter['tenant'] ?? null) === $context->tenantId()
            && ($starter['operator'] ?? null) === $context->userId() && is_int($credit) && $credit > 0 && $credit <= 1000000000, 403);
        $this->writeCredit($user->id, $credit, 'Public Chat starter credits', $this->scope('workspace', $workspace, $user->id), 'public-chat:'.$user->id, $context->userId());
    }

    /**
     * @param  array{key:string,tenant:?string,workspace:?string}  $scope
     * @return array<string,mixed>
     */
    private function writeCredit(int $user, int $delta, string $reason, array $scope, string $key, int $actor): array
    {
        $account = $this->account($user, $scope);
        $hash = hash('sha256', json_encode([$user, $scope['key'], $delta, $reason], JSON_THROW_ON_ERROR));
        $old = DB::table('credit_entries')->where('account_id', $account->id)->where('idempotency_key', $key)->first();
        if ($old) {
            abort_unless(hash_equals($old->request_hash, $hash), 409, 'credit_idempotency_conflict');

            return ['id' => $old->id, 'balance_after' => $old->balance_after];
        }
        $balance = $account->credit_balance + $delta;
        abort_unless($balance >= $account->credit_reserved && $balance <= 1000000000000, 422, 'credit_balance_out_of_range');
        $id = (string) Str::uuid();
        DB::table('credit_entries')->insert(['id' => $id, 'account_id' => $account->id, 'tenant_id' => $scope['tenant'], 'workspace_id' => $scope['workspace'], 'delta' => $delta, 'balance_after' => $balance, 'reason' => $reason, 'idempotency_key' => $key, 'request_hash' => $hash, 'actor_id' => $actor, 'created_at' => now()]);
        DB::table('plan_accounts')->where('id', $account->id)->update(['credit_balance' => $balance]);
        ManagementEvents::record('credits.adjusted', $user, ['entry_id' => $id, 'account_id' => $account->id, 'delta' => $delta, 'unit' => 'internal_credit'], $scope['tenant'], $scope['workspace'], 'credit:'.$id);

        return ['id' => $id, 'balance_after' => $balance];
    }

    /** @return array<string,mixed> */
    public function summary(int $user, ?string $workspace = null, bool $includeEntries = true): array
    {
        $principal = $workspace !== null ? app(TenantContext::class)->userId() : auth()->id();
        if ($principal !== $user && $workspace === null) {
            AuthenticationSettings::authorize();
        }
        if ($principal !== $user && $workspace !== null) {
            app(UserDirectory::class)->authorize($workspace);
        }
        $keys = ['installation'];
        if ($workspace !== null) {
            $c = app(TenantContext::class);
            $c->authorizeWorkspace($workspace);
            $keys = [...$keys, 'tenant:'.$c->tenantId(), 'workspace:'.$workspace];
        }
        $accounts = DB::table('plan_accounts')->where('user_id', $user)->whereIn('scope_key', $keys)->get()->map(fn ($a) => ['id' => $a->id, 'scope' => $a->scope_key, 'plan' => json_decode($a->plan_snapshot, true), 'credits' => $a->credit_balance, 'reserved' => $a->credit_reserved, 'available' => $a->credit_balance - $a->credit_reserved, 'entries' => $includeEntries ? DB::table('credit_entries')->where('account_id', $a->id)->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get(['id', 'delta', 'balance_after', 'reason', 'actor_id', 'created_at'])->all() : [], 'source' => 'manual_entitlement'])->all();
        $capabilities = array_fill_keys(self::CAPABILITIES, true);
        foreach ($accounts as $account) {
            foreach ($capabilities as $capability => $allowed) {
                $capabilities[$capability] = $allowed && ($account['plan']['capabilities'][$capability] ?? false);
            }
        }
        if ($workspace !== null) {
            $subscription = app(CustomerSubscriptionAccess::class)->capabilities($user, $workspace);
            if ($subscription !== null) {
                foreach ($capabilities as $capability => $allowed) {
                    $capabilities[$capability] = $allowed && ($subscription[$capability] ?? false);
                }
            }
        }

        return ['accounts' => $accounts, 'default_plan' => $this->free(), 'capabilities' => $capabilities, 'credit_unit' => 'internal_credit', 'credits_are_tokens' => false, 'monetary_cost' => null, 'automatically_debits_ai_usage' => $workspace !== null && DB::table('credit_policy_bindings')->join('credit_pricing_policies', 'credit_pricing_policies.id', '=', 'credit_policy_bindings.policy_id')->where('credit_policy_bindings.workspace_id', $workspace)->where('credit_pricing_policies.debit_enabled', true)->exists()];
    }

    public function assertAllowed(string $workspace, string $capability): void
    {
        $c = app(TenantContext::class);
        $c->authorizeWorkspace($workspace);
        abort_unless($this->summary($c->userId(), $workspace)['capabilities'][$capability] ?? false, 403, 'plan_feature_unavailable');
    }
}
