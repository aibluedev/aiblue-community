<?php

namespace App\Platform\Connectors;

use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Modules\CustomerToolPlans;
use App\Platform\Modules\OfficialModules;
use App\Platform\Participation\Participation;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class CalendarCustomerAccess
{
    public const MODULE = 'official.connector.google_calendar';

    public function allowed(string $workspace, string $project): bool
    {
        app(Participation::class)->authorize($workspace, $project);
        if (! app(CustomerToolPlans::class)->matches($workspace, $this->enabled($workspace, $project))) {
            return false;
        }

        try {
            app(OfficialModules::class)->assertActive(self::MODULE, $workspace, $project);

            return true;
        } catch (HttpExceptionInterface $error) {
            if (in_array($error->getStatusCode(), [403, 404], true)) {
                return false;
            }

            throw $error;
        }
    }

    /** @return array{plans:array<string,string>,enabled:list<string>} */
    public function settings(string $workspace, string $project): array
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        app(TenantContext::class)->authorizeAdmin();
        abort_unless(app(Storefront::class)->installationOperator(auth()->user()), 403);
        app(OfficialModules::class)->assertActive(self::MODULE, $workspace, $project);

        return ['plans' => app(CustomerToolPlans::class)->plans($workspace), 'enabled' => $this->enabled($workspace, $project)];
    }

    /** @param list<string> $plans */
    public function change(string $workspace, string $project, array $plans): void
    {
        AuthenticationSettings::authorize();
        $row = $this->row($workspace, $project);
        $row->lockForUpdate()->firstOrFail();
        $settings = $this->settings($workspace, $project);
        abort_if(array_diff($plans, array_keys($settings['plans'])) !== [], 422, 'connector_plan_unavailable');
        $row->update(['calendar_customer_plans' => Scope::json($plans), 'updated_at' => now()]);
        app(Participation::class)->audit($workspace, 'project.calendar_access_changed', ['project_id' => $project, 'plans' => $plans]);
    }

    /**
     * @return list<string>
     */
    private function enabled(string $workspace, string $project): array
    {
        return array_values(array_filter(Scope::decode($this->row($workspace, $project)->value('calendar_customer_plans') ?? '[]'), 'is_string'));
    }

    private function row(string $workspace, string $project): Builder
    {
        return DB::table('project_access_settings')->where('tenant_id', app(TenantContext::class)->tenantId())
            ->where('workspace_id', $workspace)->where('project_id', $project);
    }
}
