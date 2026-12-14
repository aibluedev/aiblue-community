<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Platform\Identity\Invitations;
use App\Platform\Participation\Participation;
use App\Platform\Participation\WorkspaceAdministration;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ParticipationController extends Controller
{
    public function show(Request $r, string $tenant, string $workspace, string $project, Participation $p): Response
    {
        $filters = $r->validate(['page' => ['sometimes', 'integer', 'between:1,100000'], 'q' => ['nullable', 'string', 'max:100']]);
        $data = $p->inspect($workspace, $project, (int) ($filters['page'] ?? 1), trim($filters['q'] ?? ''));

        return Inertia::render('participation/project', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'project' => $data['project'], 'canManage' => $data['canManage'], 'participation' => $data]);
    }

    public function invite(Request $r, string $tenant, string $workspace, string $project, Invitations $i): RedirectResponse
    {
        $d = $r->validate(['email' => ['required', 'email', 'max:254'], 'role' => ['required', Rule::in(['member', 'manager'])]]);
        $i->issueProject($workspace, $project, $d['email'], $d['role']);

        return back()->with('status', __('Invitation sent'));
    }

    public function member(Request $r, string $tenant, string $workspace, string $project, string $participant, Participation $p): RedirectResponse
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'role' => ['present', 'nullable', Rule::in(['member', 'manager'])]]);

        return $this->mutate(fn () => $p->member($workspace, $project, $participant, $d['version'], $d['role']));
    }

    public function sharing(Request $r, string $tenant, string $workspace, string $project, Participation $p): RedirectResponse
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'enabled' => ['required', 'boolean']]);

        return $this->mutate(fn () => $p->sharing($workspace, $project, $d['version'], $d['enabled']));
    }

    public function revoke(string $tenant, string $workspace, string $project, string $invitation, Invitations $i): RedirectResponse
    {
        $i->revoke($workspace, $project, $invitation);

        return back()->with('status', __('Saved'));
    }

    public function teams(string $tenant, string $workspace, Participation $p): Response
    {
        $teams = $p->teams($workspace);

        return Inertia::render('participation/teams', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant, 'name' => DB::table('workspaces')->where('id', $workspace)->value('name')], 'teams' => $teams]);
    }

    public function team(Request $r, string $tenant, string $workspace, Participation $p, ?string $team = null): RedirectResponse
    {
        $d = $r->validate(['action' => ['required', Rule::in(['create', 'rename', 'activate', 'deactivate', 'add_member', 'remove_member', 'assign_project', 'remove_project'])], 'version' => ['required_unless:action,create', 'integer', 'min:1'], 'name' => ['required_if:action,create,rename', 'string', 'max:100'], 'user_id' => ['required_if:action,add_member,remove_member', 'integer', 'min:1'], 'project_id' => ['required_if:action,assign_project,remove_project', 'uuid'], 'role' => ['required_if:action,assign_project', Rule::in(['member', 'manager'])]]);
        if (isset($d['version'])) {
            $d['version'] = (int) $d['version'];
        }
        abort_unless(($team === null) === ($d['action'] === 'create'), 422);

        return $this->mutate(fn () => $p->team($workspace, $team, $d['action'], $d));
    }

    public function workspaces(Request $r, WorkspaceAdministration $w): Response
    {
        return Inertia::render('participation/workspaces', $w->listing($r->user()->id));
    }

    public function createWorkspace(Request $r, WorkspaceAdministration $w): RedirectResponse
    {
        $d = $r->validate(['tenant_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:100']]);
        $id = app(TenantContext::class)->run($r->user()->id, $d['tenant_id'], fn () => $w->create($d['name']));

        return redirect('/tenants/'.$d['tenant_id'].'/workspaces/'.$id.'/projects')->with('status', __('Workspace created. Configure its integrations and policies separately.'));
    }

    public function rename(Request $r, string $tenant, string $workspace, WorkspaceAdministration $w): RedirectResponse
    {
        $d = $r->validate(['name' => ['required', 'string', 'max:100']]);
        $w->rename($workspace, $d['name']);

        return back()->with('status', __('Saved'));
    }

    private function mutate(Closure $operation): RedirectResponse
    {
        try {
            $operation();
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }

            return back()->withErrors(['participation' => __('Participation changed in another session. Reload and review the current grants before saving.')]);
        }

        return back()->with('status', __('Saved'));
    }
}
