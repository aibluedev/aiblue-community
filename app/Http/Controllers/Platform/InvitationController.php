<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Platform\AI\Scope;
use App\Platform\Identity\Invitations;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

final class InvitationController extends Controller
{
    public function show(string $token, Invitations $invitations): Response
    {
        $i = $invitations->inspect($token);
        $scope = app(TenantContext::class)->run($i->invited_by, $i->tenant_id, fn () => ['workspace' => DB::table('workspaces')->where('id', $i->workspace_id)->value('name'), 'project' => $i->project_id ? app(Scope::class)->get('ai_projects', $i->workspace_id, $i->project_id)->name : null, 'role' => $i->project_role]);

        return Inertia::render('platform/invitation', ['token' => $token, 'scope' => $scope]);
    }

    public function store(Request $request, string $token, Invitations $invitations): RedirectResponse
    {
        $data = $request->validate(['name' => [$request->user() ? 'nullable' : 'required', 'string', 'max:100'], 'password' => [$request->user() ? 'nullable' : 'required', 'confirmed', Password::min(12)]]);
        $invitations->accept($token, $data['name'] ?? $request->user()->name, $data['password'] ?? '', $request->user(), $request->all());

        return redirect('/login')->with('status', __('Invitation accepted'));
    }

    public function decline(Request $request, string $token, Invitations $invitations): RedirectResponse
    {
        $invitations->decline($token, $request->user());

        return redirect('/chat')->with('status', __('Invitation declined'));
    }
}
