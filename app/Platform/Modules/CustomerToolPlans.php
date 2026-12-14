<?php

namespace App\Platform\Modules;

use App\Contracts\ChatSkills;
use App\Contracts\ConnectorPlanAccess;
use App\Contracts\CustomerToolAccess;
use App\Contracts\RegulatoryContext;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Participation\Participation;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CustomerToolPlans implements CustomerToolAccess
{
    public const FREE = 'free';

    public const PROJECT_TOOLS = [
        'google_drive' => 'Google Drive',
        'github' => 'GitHub',
        'official.meeting-intelligence' => 'Meeting Intelligence',
        'official.whatsapp' => 'aiBlue WhatsApp',
        'official.regulatory-governance' => 'Regulatory Governance',
    ];

    public const WORKSPACE_TOOLS = [
        'official.skills' => 'aiBlue Skills',
        'official.vertical-crm' => 'aiBlue Vertical CRM',
    ];

    private const DELEGATION_MODULES = [
        'project' => [
            'official.whatsapp-advanced' => 'aiBlue WhatsApp Advanced',
            'official.connector.slack' => 'Slack',
            'official.connector.notion' => 'Notion',
            'official.digital-signature' => 'Digital Signature',
        ],
        'workspace' => [
            'official.academy' => 'aiBlue Academy',
        ],
    ];

    public function __construct(
        private TenantContext $context,
        private Participation $participation,
        private Storefront $storefront,
    ) {}

    /** An absent rule preserves the existing product authorization. */
    public function allowed(string $tool, string $workspace, ?string $project = null): bool
    {
        $known = $project === null
            ? [...self::WORKSPACE_TOOLS, ...self::DELEGATION_MODULES['workspace']]
            : [...self::PROJECT_TOOLS, ...self::DELEGATION_MODULES['project']];
        abort_unless(array_key_exists($tool, $known), 403, 'customer_tool_scope_required');
        $this->authorizeScope($workspace, $project);
        $rule = $this->rules($workspace, $project)->where('tool', $tool)->first(['plans']);

        return $rule === null || $this->matches($workspace, $this->decodePlans($rule->plans));
    }

    public function assertAllowed(string $tool, string $workspace, ?string $project = null): void
    {
        abort_unless($this->allowed($tool, $workspace, $project), 403, 'customer_tool_plan_required');
    }

    /** @param  list<string>  $plans */
    public function matches(string $workspace, array $plans): bool
    {
        if ($plans === []) {
            return false;
        }
        $plan = $this->storefront->hostedTier() !== null
            ? $this->storefront->activeHostedTier()
            : $this->subscriptionAccess()?->activePlan($this->context->userId(), $workspace);

        return in_array($plan ?? self::FREE, $plans, true);
    }

    /** @return array<string,string> */
    public function plans(string $workspace): array
    {
        $tier = $this->storefront->hostedTier();
        $paid = $tier === null
            ? ($this->subscriptionAccess()?->plans($workspace) ?? [])
            : [$tier => $tier === 'hosted.pro' ? 'Hosted Pro' : 'Hosted Standard'];

        return [self::FREE => 'Free', ...$paid];
    }

    /** @return array{plans:array<string,string>,tools:list<array{id:string,name:string,selected:?list<string>}>} */
    public function settings(string $workspace, ?string $project = null): array
    {
        $this->authorizeOperator($workspace, $project);
        $tools = $this->availableTools($project);
        $rules = $this->rules($workspace, $project)->pluck('plans', 'tool')->all();
        $settings = [];
        foreach ($tools as $id => $name) {
            $settings[] = ['id' => $id, 'name' => $name, 'selected' => isset($rules[$id]) ? $this->decodePlans($rules[$id]) : null];
        }

        return ['plans' => $this->plans($workspace), 'tools' => $settings];
    }

    public function canConfigure(string $workspace, string $project): bool
    {
        return $this->storefront->installationOperator(auth()->user())
            && $this->context->canManage()
            && $this->participation->browse($workspace)
            && app(ProjectAccess::class)->canManage($workspace, $project);
    }

    /** @param  list<string>|null  $plans */
    public function change(string $tool, string $workspace, ?string $project, ?array $plans): void
    {
        AuthenticationSettings::authorize();
        $this->authorizeOperator($workspace, $project);
        $this->participation->lock($workspace);
        $this->authorizeOperator($workspace, $project);
        abort_unless(array_key_exists($tool, $this->availableTools($project)), 404);
        abort_if($plans !== null && array_diff($plans, array_keys($this->plans($workspace))) !== [], 422, 'customer_tool_plan_unknown');
        if ($plans === null) {
            $this->rules($workspace, $project)->where('tool', $tool)->delete();
        } else {
            DB::table('customer_tool_plan_rules')->upsert([
                'tenant_id' => $this->context->tenantId(),
                'workspace_id' => $workspace,
                'project_id' => $project,
                'tool' => $tool,
                'plans' => Scope::json($plans),
            ], ['tenant_id', 'workspace_id', 'project_id', 'tool'], ['plans']);
        }
        $this->participation->audit($workspace, 'customer_tool_plans.changed', ['project_id' => $project, 'tool' => $tool, 'plans' => $plans]);
    }

    private function authorizeOperator(string $workspace, ?string $project): void
    {
        abort_unless($this->storefront->installationOperator(auth()->user()), 403);
        $this->context->authorizeAdmin();
        if ($project !== null) {
            app(ProjectAccess::class)->authorizeManage($workspace, $project);

            return;
        }
        $this->authorizeScope($workspace, null);
        abort_unless($this->participation->browse($workspace), 403);
    }

    private function authorizeScope(string $workspace, ?string $project): void
    {
        if ($project !== null) {
            $this->participation->authorize($workspace, $project);

            return;
        }
        $this->context->authorizeWorkspace($workspace);
    }

    /** @return array<string,string> */
    private function availableTools(?string $project): array
    {
        $compiled = config('official_modules.compiled', []);
        $catalog = $project === null ? self::WORKSPACE_TOOLS : self::PROJECT_TOOLS;
        $scope = $project === null ? 'workspace' : 'project';
        $declared = array_filter(self::DELEGATION_MODULES[$scope], fn ($id) => ($compiled[$id]['customer_tool_scope'] ?? null) === $scope, ARRAY_FILTER_USE_KEY);

        $available = array_filter($catalog, fn ($id) => match ($id) {
            'google_drive', 'github' => true,
            'official.skills' => app()->bound(ChatSkills::class),
            'official.regulatory-governance' => app()->bound(RegulatoryContext::class),
            default => isset($compiled[$id]),
        }, ARRAY_FILTER_USE_KEY);

        return [...$available, ...$declared];
    }

    private function rules(string $workspace, ?string $project): Builder
    {
        return DB::table('customer_tool_plan_rules')
            ->where('tenant_id', $this->context->tenantId())
            ->where('workspace_id', $workspace)
            ->where('project_id', $project);
    }

    private function subscriptionAccess(): ?ConnectorPlanAccess
    {
        return app()->bound(ConnectorPlanAccess::class) ? app(ConnectorPlanAccess::class) : null;
    }

    /** @return list<string> */
    private function decodePlans(string $encoded): array
    {
        return array_values(array_filter(Scope::decode($encoded), 'is_string'));
    }
}
