<?php

namespace App\Platform\Analytics;

use App\Contracts\CustomerUsage;
use App\Models\User;
use App\Platform\AI\Projects;
use App\Platform\AI\Scope;
use App\Platform\Connectors\Connectors;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

final readonly class PersonalOverview
{
    private const PAGE_SIZE = 8;

    public function __construct(
        private TenantContext $context,
        private Scope $scope,
        private CustomerUsage $usage,
        private PlanFoundation $plans,
        private Projects $projects,
        private Connectors $connectors,
    ) {}

    /**
     * @param  Collection<int, object{id:string,tenant_id:string,name:string}>  $workspaces
     * @return array<string,mixed>
     */
    public function read(User $actor, Collection $workspaces, ?string $workspace, int $days, string $group, int $page): array
    {
        abort_unless(auth()->id() === $actor->id && $actor->isActive(), 403);
        $workspaces = $workspaces->sortBy([['name', 'asc'], ['id', 'asc']])->values();
        $selected = $workspace === null ? $workspaces->first() : $workspaces->firstWhere('id', $workspace);
        abort_if($workspace !== null && $selected === null, 404);

        $now = CarbonImmutable::now('UTC');
        $from = $now->startOfDay()->subDays($days - 1);
        $view = [
            'version' => 1, 'id' => 'community.personal', 'asOf' => $now->toIso8601String(),
            'filters' => ['workspace' => $selected?->id, 'days' => $days, 'group' => $group],
            'range' => ['from' => $from->toIso8601String(), 'to' => $now->toIso8601String(), 'timezone' => 'UTC'],
            'scopes' => $workspaces->map(fn ($w) => ['id' => $w->id, 'name' => $w->name])->all(),
            'activity' => null, 'funding' => null, 'resources' => null,
        ];

        if ($selected === null) {
            $view['wallets'] = array_map(fn ($account) => [
                'scope' => 'installation', 'balance' => (int) $account['credits'],
                'reserved' => (int) $account['reserved'], 'available' => (int) $account['available'],
            ], $this->plans->summary($actor->id, includeEntries: false)['accounts']);

            return $view;
        }

        return $this->context->run($actor->id, $selected->tenant_id, function () use ($view, $selected, $actor, $from, $now, $group, $page) {
            $workspace = $selected->id;
            $funding = $this->usage->funding($workspace, $actor->id);
            $root = '/tenants/'.$selected->tenant_id.'/workspaces/'.$workspace;

            return [
                ...$view,
                'wallets' => $funding['wallets'],
                'funding' => array_intersect_key($funding['funding'], array_flip(['scope', 'debit_enabled', 'effective', 'free_waiver_effective'])),
                'activity' => $this->activity($workspace, $actor->id, $from, $now, $group, $page),
                'resources' => [
                    'workspace' => $root,
                    'projects' => $root.'/projects',
                    'projectCount' => count($this->projects->directory($workspace)),
                    'connectors' => $this->connectors->personalOverviewLinks($workspace),
                ],
            ];
        });
    }

    /** @return array<string,mixed> */
    private function activity(string $workspace, int $principal, CarbonImmutable $from, CarbonImmutable $now, string $group, int $page): array
    {
        $ownedRuns = $this->scope->table('ai_runs', $workspace)->where('principal_id', $principal);
        $requests = (clone $ownedRuns)->where('created_at', '>=', $from)->where('created_at', '<', $now);
        $attempts = $this->scope->table('ai_attempts', $workspace)->whereIn('run_id', (clone $ownedRuns)->select('id'));
        $executions = $this->scope->table('credit_executions', $workspace)->where('principal_id', $principal);
        $charges = $this->scope->table('credit_settlements', $workspace)
            ->whereIn('execution_id', (clone $executions)->select('id'))
            ->where('created_at', '>=', $from->toIso8601String())->where('created_at', '<', $now->toIso8601String());
        $attemptsInRange = (clone $attempts)->where('created_at', '>=', $from)->where('created_at', '<', $now);

        $requestDays = $this->daily($requests, 'CAST(created_at AS date)', 'count(*)');
        $attemptDays = $this->daily($attemptsInRange, 'CAST(created_at AS date)', 'count(*)');
        $creditDays = $this->daily($charges, "CAST(created_at AT TIME ZONE 'UTC' AS date)", 'sum(credits)');
        $states = (clone $requests)->selectRaw('state, count(*) AS total')->groupBy('state')->pluck('total', 'state');
        $outcomes = ['completed' => 0, 'failed' => 0, 'cancelled' => 0, 'in_progress' => 0, 'other' => 0];
        foreach ($states as $state => $total) {
            $outcomes[self::outcome($state)] += (int) $total;
        }

        // A request's model comes only from its own immutable credit execution. Older runs may have no model attribution.
        $model = "CASE WHEN tracking.snapshot->>'model' ~ '^[A-Za-z0-9._:/-]{1,160}$' THEN tracking.snapshot->>'model' END";
        $provider = "CASE WHEN ai_runs.provider ~ '^[A-Za-z0-9_-]{1,40}$' THEN ai_runs.provider END";
        $attributed = (clone $requests)->leftJoinSub($executions->select(['run_id', 'snapshot']), 'tracking', 'tracking.run_id', '=', 'ai_runs.id');
        $providers = (clone $attributed)->selectRaw("$provider AS provider, $model AS model, count(*) AS total")
            ->groupByRaw('1, 2')->orderByDesc('total')->orderByRaw('1 NULLS LAST, 2 NULLS LAST')->limit(6)->get()
            ->map(fn ($row) => ['provider' => $row->provider, 'model' => $row->model, 'count' => (int) $row->total])->all();

        $rows = $attributed->select(['ai_runs.id', 'ai_runs.created_at', 'ai_runs.state'])
            ->selectRaw("$provider AS provider, $model AS model")
            ->selectSub((clone $attempts)->whereColumn('ai_attempts.run_id', 'ai_runs.id')->selectRaw('count(*)'), 'attempts')
            ->orderByDesc('ai_runs.created_at')->orderByDesc('ai_runs.id')->simplePaginate(self::PAGE_SIZE, page: $page);

        $trend = [];
        for ($date = $from; $date->lt($now); $date = $date->addDay()) {
            $day = $date->toDateString();
            $bucket = $group === 'week' ? $date->startOfWeek(CarbonImmutable::MONDAY)->toDateString() : $day;
            $trend[$bucket] ??= ['date' => $bucket, 'requests' => 0, 'attempts' => 0, 'credits' => 0];
            $trend[$bucket]['requests'] += $requestDays[$day] ?? 0;
            $trend[$bucket]['attempts'] += $attemptDays[$day] ?? 0;
            $trend[$bucket]['credits'] += $creditDays[$day] ?? 0;
        }

        return [
            'requests' => array_sum($requestDays), 'attempts' => array_sum($attemptDays), 'credits' => array_sum($creditDays),
            'outcomes' => $outcomes, 'trend' => array_values($trend), 'providers' => $providers,
            'details' => ['page' => $rows->currentPage(), 'more' => $rows->hasMorePages(), 'rows' => array_map(fn ($row) => [
                'id' => $row->id, 'at' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String(),
                'provider' => $row->provider, 'model' => $row->model, 'outcome' => self::outcome($row->state),
                'attempts' => (int) $row->attempts,
            ], $rows->items())],
        ];
    }

    /**
     * @param  literal-string  $date
     * @param  literal-string  $aggregate
     * @return array<string,int>
     */
    private function daily(Builder $query, string $date, string $aggregate): array
    {
        return (clone $query)->selectRaw("$date AS day, $aggregate AS total")->groupByRaw('1')->pluck('total', 'day')
            ->map(fn ($total) => (int) $total)->all();
    }

    private static function outcome(string $state): string
    {
        return match ($state) {
            'completed', 'failed', 'cancelled' => $state,
            'queued', 'running', 'cancelling', 'reconciling' => 'in_progress',
            default => 'other',
        };
    }
}
