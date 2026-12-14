<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Projects;
use App\Platform\Tenancy\WorkspaceViews;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ChatController extends Controller
{
    public function landing(Request $r): RedirectResponse
    {
        $w = app(WorkspaceViews::class)->dashboard($r->user()->id)['workspaces']->first();
        if (! $w) {
            return redirect('/chat/onboarding');
        }

        return redirect('/tenants/'.$w->tenant_id.'/workspaces/'.$w->id.'/chat');
    }

    public function workspace(string $tenant, string $workspace, Projects $projects): RedirectResponse
    {
        return redirect('/tenants/'.$tenant.'/workspaces/'.$workspace.'/projects/'.$projects->basic($workspace));
    }
}
