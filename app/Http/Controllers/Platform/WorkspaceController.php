<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Platform\Analytics\PersonalOverview;
use App\Platform\Identity\Invitations;
use App\Platform\Identity\Memberships;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\WorkspaceAccess;
use App\Platform\Tenancy\WorkspaceViews;
use App\Policies\WorkspacePolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class WorkspaceController extends Controller
{
    public function index(Request $request, WorkspaceViews $workspaces, PersonalOverview $overview): Response|\Symfony\Component\HttpFoundation\Response
    {
        $actor = $request->user();
        $dashboard = $workspaces->dashboard($actor->id);
        if ($actor->public_chat_eligible && $dashboard['workspaces']->isEmpty() && $request->query('entry') === null) {
            return redirect('/chat/onboarding');
        }
        if (in_array($request->query('entry'), ['connectors', 'workspaces'], true)) {
            return Inertia::render('platform/workspace', $dashboard);
        }

        $filters = $request->validate([
            'workspace' => ['sometimes', 'required', 'uuid'],
            'days' => ['sometimes', 'integer', Rule::in([7, 30, 90])],
            'group' => ['sometimes', Rule::in(['day', 'week'])],
            'page' => ['sometimes', 'integer', 'between:1,1000'],
        ]);
        $response = Inertia::render('platform/workspace', [
            ...$dashboard,
            'overview' => $overview->read($actor, $dashboard['workspaces'], $filters['workspace'] ?? null,
                (int) ($filters['days'] ?? 30), $filters['group'] ?? 'day', (int) ($filters['page'] ?? 1)),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function show(string $tenant, string $workspace): Response|RedirectResponse
    {
        app(TenantContext::class)->authorizeWorkspace($workspace);
        if (! app(WorkspacePolicy::class)->browse(app(TenantContext::class)->userId(), $tenant, $workspace)) {
            return redirect('/tenants/'.$tenant.'/workspaces/'.$workspace.'/projects');
        }

        return Inertia::render('platform/workspace', app(WorkspaceViews::class)->workspace($workspace));
    }

    public function search(Request $request, string $tenant, string $workspace, WorkspaceAccess $access): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:200']]);

        return response()->json($access->records($workspace, $data['q'] ?? ''));
    }

    public function record(string $tenant, string $workspace, string $record, WorkspaceAccess $access): JsonResponse
    {
        return response()->json($access->record($workspace, $record));
    }

    public function export(string $tenant, string $workspace, WorkspaceAccess $access): JsonResponse
    {
        return response()->json(['schema_version' => 1, 'records' => $access->records($workspace)])
            ->header('Content-Disposition', 'attachment; filename="workspace.json"');
    }

    public function object(string $tenant, string $workspace, string $record, WorkspaceAccess $access): \Illuminate\Http\Response
    {
        return response($access->readObject($workspace, $record))->header('Content-Type', 'application/octet-stream')
            ->header('Content-Disposition', 'attachment; filename="object"')->header('Cache-Control', 'no-store');
    }

    public function events(string $tenant, string $workspace, WorkspaceAccess $access): \Illuminate\Http\Response
    {
        // Bounded replay; every reconnect reauthorizes. No provider request or persistent stream.
        $events = $access->records($workspace)->where('kind', 'event')->values();

        return response('data: '.$events->toJson()."\n\n")->header('Content-Type', 'text/event-stream')->header('Cache-Control', 'no-store');
    }

    public function invite(Request $request, string $tenant, string $workspace, Invitations $invitations): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $invitations->issue($workspace, $data['email']);

        return redirect()->route('workspace', ['tenant' => $tenant, 'workspace' => $workspace])->with('status', 'Convite enviado / Invitation sent');
    }

    public function revoke(Request $request, string $tenant, string $workspace, Memberships $memberships): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        app(TenantContext::class)->authorizeWorkspace($workspace);
        $memberships->revoke((int) $data['user_id']);

        return redirect()->route('workspace', ['tenant' => $tenant, 'workspace' => $workspace]);
    }
}
