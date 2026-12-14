<?php

namespace App\Platform\AI;

use App\Contracts\HostedGatewayPolicy;

/** Aggregate read model. Caller must authorize administrator access before returning it. */
final class BudgetDiagnostics
{
    public function __construct(private Scope $scope) {}

    /** @return array<string,mixed> */
    public function inspect(string $w, string $project, string $provider): array
    {
        $p = $this->scope->get('ai_projects', $w, $project);
        $separate = app()->bound(HostedGatewayPolicy::class);
        $c = $this->scope->table('ai_credentials', $w)->where('provider', $provider)->when($separate, fn ($q) => $q->where('managed_gateway', false))->firstOrFail();
        $account = function (?string $projectId, ?string $providerId, int $limit, int $used, int $reserved) use ($w, $separate): array {
            $runs = $this->scope->table('ai_runs', $w)->when($projectId, fn ($q) => $q->where('project_id', $projectId))->when($providerId, fn ($q) => $q->where('provider', $providerId));
            if ($separate && $providerId !== null) {
                $runs->whereIn('id', $this->scope->table('ai_holds', $w)->where('managed_gateway', false)->select('run_id'));
            }
            $holds = $this->scope->table('ai_holds', $w)->whereIn('run_id', (clone $runs)->select('id'))->where('state', 'held');
            // Acceptance alone is not proof that a worker is still executing. In
            // particular, interrupted historical attempts can remain accepted on
            // a reconciling run. Terminal/expired work with a retained hold also
            // needs review, never an inferred settlement or automatic release.
            $unresolvedAttempts = $this->scope->table('ai_attempts', $w)->where('state', 'uncertain')->whereNotIn('id', $this->scope->table('ai_usage', $w)->select('attempt_id'));
            $activeRuns = (clone $runs)->where(function ($q) use ($w) {
                $q->where(fn ($queued) => $queued->where('state', 'queued')->whereNotIn('id', $this->scope->table('ai_attempts', $w)->select('run_id')))
                    ->orWhere(fn ($executing) => $executing->whereIn('state', ['running', 'cancelling'])->where('lease_until', '>', now()));
            })->whereNotIn('id', $unresolvedAttempts->select('run_id'));
            // One aggregate keeps the partition consistent even during owner
            // activity; all subqueries retain verified tenant/workspace scope.
            $totals = (clone $holds)->leftJoinSub($activeRuns->select('id'), 'active_runs', 'ai_holds.run_id', '=', 'active_runs.id')
                ->selectRaw('COALESCE(SUM(ai_holds.units), 0) AS held, COALESCE(SUM(CASE WHEN active_runs.id IS NOT NULL THEN ai_holds.units ELSE 0 END), 0) AS active')->firstOrFail();
            $held = (int) $totals->held;
            $active = (int) $totals->active;
            $ledger = (int) $this->scope->table('ai_usage', $w)->whereIn('run_id', (clone $runs)->select('id'))->sum('units');

            return ['allowance' => $limit, 'settled' => $used, 'reserved' => $reserved, 'active_holds' => $active, 'uncertain_holds' => $held - $active, 'available' => max(0, $limit - $used - $reserved), 'usage_ledger_sum' => $ledger, 'held_ledger_sum' => $held, 'usage_counter_difference' => $used - $ledger, 'hold_counter_difference' => $reserved - $held, 'holds' => (clone $holds)->where('units', '>', 0)->orderBy('created_at')->limit(50)->get(['run_id', 'units', 'provider', 'created_at'])];
        };

        return ['project' => $account($project, null, $p->budget_limit, $p->budget_used, $p->budget_reserved), 'provider' => $account(null, $provider, $c->token_limit, $c->budget_used, $c->budget_reserved), 'provider_adjustment_path' => 'API Integrations → provider → workspace token allowance', 'historical_holds_changed' => false];
    }
}
