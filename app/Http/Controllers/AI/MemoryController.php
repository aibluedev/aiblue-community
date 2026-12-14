<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Memories;
use App\Platform\AI\Projects;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class MemoryController extends Controller
{
    public function index(): Response
    {
        $projects = [];
        $tenants = DB::table('tenant_memberships')->where('user_id', auth()->id())->pluck('tenant_id');
        foreach ($tenants as $tenant) {
            app(TenantContext::class)->run((int) auth()->id(), $tenant, function () use (&$projects, $tenant) {
                $ws = DB::table('workspace_memberships')->where('tenant_id', $tenant)->where('user_id', auth()->id())->where('access_status', 'active')->pluck('workspace_id');
                foreach ($ws as $w) {
                    foreach (app(Projects::class)->active($w)->orderBy('name')->get(['id', 'name']) as $p) {
                        $projects[] = ['tenant_id' => $tenant, 'workspace_id' => $w, 'id' => $p->id, 'name' => $p->name];
                    }
                }
            });
        }

        return Inertia::render('settings/memory', ['projects' => $projects]);
    }

    public function show(Request $r, string $tenant, string $workspace, string $project, Memories $memory): JsonResponse
    {
        return response()->json($memory->view($workspace, $project, $r->only(['scope', 'offset'])))->header('Cache-Control', 'no-store');
    }

    public function mutate(Request $r, string $tenant, string $workspace, string $project, Memories $memory): JsonResponse
    {
        return response()->json($memory->mutate($workspace, $project, $r->all(), (string) $r->header('Idempotency-Key')))->header('Cache-Control', 'no-store');
    }

    public function version(string $tenant, string $workspace, string $project, string $record, string $version, Memories $memory): JsonResponse
    {
        return response()->json($memory->version($workspace, $project, $record, $version))->header('Cache-Control', 'no-store');
    }

    public function preferences(Request $r, string $tenant, string $workspace, string $project, Memories $memory): JsonResponse
    {
        return response()->json($r->isMethod('GET') ? $memory->preferences($workspace, $project) : $memory->configure($workspace, $project, $r->all()))->header('Cache-Control', 'no-store');
    }
}
