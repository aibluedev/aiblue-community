<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerUsage;
use App\Platform\AI\Operator;
use App\Platform\AI\Scope;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class CreditReports implements CustomerUsage
{
    /**
     * @return array<string, mixed>
     */
    public function funding(string $workspace, int $user): array
    {
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);
        abort_unless($user === $context->userId() && auth()->id() === $user, 403);
        $summary = app(PlanFoundation::class)->summary($user, $workspace, false);
        $binding = app(Scope::class)->table('credit_policy_bindings', $workspace)->first();
        $policy = $binding?->policy_id ? app(CreditSettings::class)->policy($binding->policy_id) : null;
        $scope = $policy ? ($policy['account_scope'] === 'installation' ? 'installation' : $policy['account_scope'].':'.($policy['account_scope'] === 'workspace' ? $workspace : $context->tenantId())) : null;
        $funding = null;
        foreach ($summary['accounts'] as $account) {
            if ($account['scope'] === $scope) {
                $funding = $account;
                break;
            }
        }
        $effective = $policy && now()->greaterThanOrEqualTo($policy['effective_from']) && now()->lessThan($policy['effective_until']);
        $waived = $policy && $policy['waive_free'] && ($funding['plan']['id'] ?? $summary['default_plan']['id']) === $summary['default_plan']['id'];

        return ['unit' => 'internal_credit', 'wallets' => array_map(fn ($a) => ['scope' => explode(':', $a['scope'])[0], 'balance' => $a['credits'], 'reserved' => $a['reserved'], 'available' => $a['available']], $summary['accounts']), 'funding' => ['scope' => $policy['account_scope'] ?? null, 'debit_enabled' => (bool) ($policy['debit_enabled'] ?? false), 'effective' => (bool) $effective, 'free_waiver_effective' => (bool) $waived, 'available' => $funding['available'] ?? null, 'reserved' => $funding['reserved'] ?? null], 'usage_url' => '/settings/usage'];
    }

    /**
     * @return array<string, mixed>
     */
    public function workspace(string $workspace, int $user): array
    {
        $funding = $this->funding($workspace, $user);
        $period = $this->period();

        return [...$funding, 'activity_period' => $period, 'activity' => $this->activity($workspace, $user, $period)];
    }

    /** @return array{start:string,end:string,timezone:string,credit_reset_at:null,credit_reset_policy:string} */
    private function period(): array
    {
        return ['start' => now()->utc()->startOfMonth()->toIso8601String(), 'end' => now()->utc()->startOfMonth()->addMonth()->toIso8601String(), 'timezone' => 'UTC', 'credit_reset_at' => null, 'credit_reset_policy' => 'no_automatic_reset'];
    }

    /** @return array<string,mixed> */
    public function personal(int $user): array
    {
        abort_unless(auth()->id() === $user, 403);
        $period = $this->period();
        $workspaces = [];
        foreach (DB::table('tenant_memberships')->where('user_id', $user)->pluck('tenant_id') as $tenant) {
            app(TenantContext::class)->run($user, $tenant, function () use ($user, $period, &$workspaces) {
                $rows = DB::table('workspaces')->whereIn('id', DB::table('workspace_memberships')->where('user_id', $user)->where('access_status', 'active')->select('workspace_id'))->orderBy('name')->get(['id', 'name', 'tenant_id']);
                foreach ($rows as $w) {
                    $plans = app(PlanFoundation::class)->summary($user, $w->id);
                    $binding = app(Scope::class)->table('credit_policy_bindings', $w->id)->first();
                    $policy = $binding?->policy_id ? app(CreditSettings::class)->policy($binding->policy_id) : null;
                    $activity = $this->activity($w->id, $user, $period);
                    $workspaces[] = ['id' => $w->id, 'name' => $w->name, 'tenant_id' => $w->tenant_id, 'plans' => array_map(fn ($a) => ['scope' => $a['scope'], 'plan' => $a['plan']['name'], 'balance' => $a['credits'], 'reserved' => $a['reserved'], 'available' => $a['available']], $plans['accounts']), 'default_plan' => 'Free', 'mode' => $policy['kind'] ?? 'byok', 'debit_enabled' => (bool) ($policy['debit_enabled'] ?? false), 'policy_effective_until' => $policy['effective_until'] ?? null, 'activity' => $activity];
                }
            });
        }
        $global = DB::table('plan_accounts')->where('user_id', $user)->where('scope_key', 'installation')->get(['credit_balance', 'credit_reserved', 'plan_snapshot'])->map(fn ($a) => ['plan' => Scope::decode($a->plan_snapshot)['name'], 'balance' => $a->credit_balance, 'reserved' => $a->credit_reserved, 'available' => $a->credit_balance - $a->credit_reserved])->all();

        return ['period' => $period, 'installation_wallets' => $global, 'workspaces' => $workspaces, 'payments_verified' => false];
    }

    /**
     * @param  array<string,mixed>  $period
     * @return list<array<string,mixed>>
     */
    private function activity(string $w, ?int $user, array $period): array
    {
        $executions = app(Scope::class)->table('credit_executions', $w)->when($user, fn ($q) => $q->where('principal_id', $user))->where('created_at', '>=', $period['start'])->where('created_at', '<', $period['end'])->orderByDesc('created_at')->orderByDesc('id')->limit(40)->get();
        $out = [];
        foreach ($executions as $e) {
            $f = Scope::decode($e->snapshot);
            $settlements = app(Scope::class)->table('credit_settlements', $w)->where('execution_id', $e->id)->get();
            $holds = app(Scope::class)->table('credit_reservations', $w)->where('execution_id', $e->id)->get();
            $out[] = ['id' => $e->id, 'date' => $e->created_at, 'provider' => $f['provider'], 'model' => $f['model'], 'credits' => (int) $settlements->sum('credits'), 'reserved' => (int) $holds->sum('units'), 'status' => $holds->contains(fn ($h) => in_array($h->state, ['unresolved', 'review'], true)) ? 'unresolved' : ($holds->contains(fn ($h) => $h->state === 'held') ? 'reserved' : ($settlements->isNotEmpty() ? 'settled' : 'unpriced_byok')), 'debit_enabled' => (bool) $f['debit_enabled'], 'kind' => $e->run_id ? 'chat' : 'processing', 'synthetic' => (bool) ($f['rate']['synthetic'] ?? false)];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public function administrative(string $w): array
    {
        Operator::authorize();
        app(TenantContext::class)->authorizeWorkspace($w);
        $period = $this->period();
        $binding = app(Scope::class)->table('credit_policy_bindings', $w)->first();
        $totals = [];
        foreach (app(Scope::class)->table('credit_settlements', $w)->where('created_at', '>=', $period['start'])->where('created_at', '<', $period['end'])->cursor() as $r) {
            $f = Scope::decode(app(Scope::class)->get('credit_executions', $w, $r->execution_id)->snapshot);
            $mode = $f['policy']['kind'] ?? 'byok';
            $synthetic = (bool) ($f['rate']['synthetic'] ?? false);
            $key = $r->currency.':'.$mode.':'.($synthetic ? 'synthetic' : 'configured').':'.$f['provider'].':'.$f['api'].':'.$f['model'];
            $totals[$key] ??= ['currency' => $r->currency, 'provider' => $f['provider'], 'api' => $f['api'], 'model' => $f['model'], 'mode' => $mode, 'synthetic' => $synthetic, 'covered_cost_nanos' => '0', 'sale_value_nanos' => '0', 'charged_value_nanos' => '0', 'charged_credits' => 0, 'settlements' => 0];
            $cost = (string) $r->cost_nanos;
            $sale = (string) $r->sale_nanos;
            assert(is_numeric($cost) && is_numeric($sale));
            $totals[$key]['covered_cost_nanos'] = bcadd($totals[$key]['covered_cost_nanos'], $cost, 0);
            $totals[$key]['sale_value_nanos'] = bcadd($totals[$key]['sale_value_nanos'], $sale, 0);
            $totals[$key]['charged_value_nanos'] = bcadd($totals[$key]['charged_value_nanos'], bcmul((string) ((int) $r->credits), $f['policy']['credit_value_nanos'], 0), 0);
            $totals[$key]['charged_credits'] += $r->credits;
            $totals[$key]['settlements']++;
        }
        foreach ($totals as &$t) {
            $t['covered_cost'] = Decimal::money($t['covered_cost_nanos']);
            $t['sale_value'] = Decimal::money($t['sale_value_nanos']);
            $t['charged_value'] = Decimal::money($t['charged_value_nanos']);
            // BYOK cost is borne by the customer. Credit reference value is never cash revenue.
            $t['covered_contribution'] = $t['mode'] === 'byok' ? null : Decimal::money(bcsub($t['charged_value_nanos'], $t['covered_cost_nanos'], 0));
            $t['payment_received'] = false;
            $t['guaranteed_net_margin'] = false;
        }
        unset($t);
        $pending = app(Scope::class)->table('credit_reservations', $w)->whereIn('state', ['unresolved', 'review'])->orderByDesc('created_at')->limit(40)->get()->map(function ($h) use ($w) {
            $e = app(Scope::class)->get('credit_executions', $w, $h->execution_id);
            $receipt = app(Scope::class)->table('credit_usage_receipts', $w)->where('attempt_key', $h->attempt_key)->orderByDesc('created_at')->orderByDesc('id')->first();

            return ['id' => $h->id, 'execution_id' => $e->id, 'run_id' => $e->run_id, 'attempt_id' => $h->attempt_id, 'reserved' => $h->units, 'reason' => $h->reason, 'receipt' => $receipt ? ['id' => $receipt->id, 'basis' => $receipt->basis, 'reference' => $receipt->reference, 'normalized' => Scope::decode($receipt->normalized), 'quote' => Scope::decode($receipt->quote)] : null];
        })->all();

        return ['period' => $period, 'binding' => $binding ? ['policy_id' => $binding->policy_id, 'version' => $binding->version] : ['policy_id' => null, 'version' => 0], 'totals' => array_values($totals), 'pending' => $pending, 'activity' => $this->activity($w, null, $period), 'legacy_token_holds_untouched' => true];
    }
}
