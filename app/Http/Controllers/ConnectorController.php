<?php

namespace App\Http\Controllers;

use App\Platform\AI\ProjectAccess;
use App\Platform\Connectors\ConnectorFailure;
use App\Platform\Connectors\Connectors;
use App\Platform\Modules\CustomerToolPlans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ConnectorController extends Controller
{
    public function index(Request $request, string $tenant, string $workspace, string $project, Connectors $connectors, CustomerToolPlans $plans): Response
    {
        $listing = $connectors->listing($workspace, $project);
        $notice = $request->session()->get('connector_result');

        return Inertia::render('connectors/index', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], ...$listing, 'operatorSetup' => $listing['canManage'] ? $connectors->setup($workspace, $project) : null, 'connectorNotice' => in_array($notice, ['connectors.authorization_failed', 'connectors.connected_notice'], true) ? $notice : null, 'customerToolPlans' => $plans->canConfigure($workspace, $project) ? [
            'project' => $plans->settings($workspace, $project),
            'workspace' => $plans->settings($workspace),
        ] : null]);
    }

    public function changeToolPlans(Request $request, string $tenant, string $workspace, string $project, CustomerToolPlans $plans): JsonResponse
    {
        abort_unless($plans->canConfigure($workspace, $project), 403);
        $data = $request->validate([
            'scope' => ['required', 'in:project,workspace'],
            'tool' => ['required', 'string', 'max:100'],
            'plans' => ['present', 'nullable', 'array', 'list', 'max:50'],
            'plans.*' => ['required', 'string', 'max:50', 'distinct'],
        ]);
        $plans->change($data['tool'], $workspace, $data['scope'] === 'project' ? $project : null, $data['plans']);

        return response()->json(['saved' => true])->header('Cache-Control', 'private, no-store');
    }

    public function begin(Request $r, string $tenant, string $workspace, string $project, string $provider, Connectors $connectors): JsonResponse
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        abort_unless(in_array($provider, ['google_drive', 'github'], true), 404);

        return response()->json(['url' => $connectors->begin($workspace, $project, $provider, $r->session()->getId())])->header('Cache-Control', 'no-store');
    }

    public function callback(Request $r, string $tenant, string $workspace, string $project, string $provider, Connectors $connectors): RedirectResponse
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        abort_unless(in_array($provider, ['google_drive', 'github'], true), 404);
        $data = $r->validate(['state' => ['required', 'string', 'size:64'], 'code' => ['nullable', 'string', 'max:4096'], 'error' => ['nullable', 'string', 'max:200'], 'picked_file_ids' => ['nullable', 'string', 'max:4096']]);
        $result = $connectors->complete($workspace, $project, $provider, $r->session()->getId(), $data);

        return redirect('/tenants/'.$tenant.'/workspaces/'.$workspace.'/projects/'.$project.'/connectors')
            ->with('connector_result', isset($result['error']) ? 'connectors.authorization_failed' : 'connectors.connected_notice')
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function action(Request $r, string $tenant, string $workspace, string $project, string $account, Connectors $connectors): JsonResponse
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $d = $r->validate([
            'action' => ['required', Rule::in(['browse', 'select_repository', 'import', 'refresh', 'disconnect'])],
            'kind' => ['sometimes', Rule::in(['installations', 'repositories', 'files'])],
            'page' => ['sometimes', 'integer', 'between:1,10'],
            'installation' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'repository' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'id' => ['sometimes', 'string', 'max:200'],
            'item' => ['sometimes', 'uuid'],
            'publish' => ['sometimes', 'boolean'],
        ]);
        try {
            $result = match ($d['action']) {
                'browse' => $connectors->browse($workspace, $project, $account, ['kind' => $d['kind'] ?? 'files', ...$d, 'installation' => $d['installation'] ?? '', 'repository' => $d['repository'] ?? '']),
                'select_repository' => $this->done(fn () => $connectors->selectRepository($workspace, $project, $account, $d['installation'] ?? '', $d['repository'] ?? '')),
                'import' => $connectors->import($workspace, $project, $account, $d, $d['publish'] ?? false),
                'refresh' => $connectors->refresh($workspace, $project, $account, $d['item'] ?? '', $d['publish'] ?? false),
                'disconnect' => $this->done(fn () => $connectors->disconnect($workspace, $project, $account)),
                default => abort(422, 'connector_action_invalid'),
            };

            return response()->json($result)->header('Cache-Control', 'no-store');
        } catch (ConnectorFailure $e) {
            return response()->json(['message' => $e->getMessage()], 422)->header('Cache-Control', 'no-store');
        }
    }

    /** @return array{ok:bool} */
    private function done(\Closure $action): array
    {
        $action();

        return ['ok' => true];
    }
}
