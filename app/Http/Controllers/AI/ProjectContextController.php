<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\ProjectContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProjectContextController extends Controller
{
    public function show(string $tenant, string $workspace, string $project, ProjectContext $context): JsonResponse
    {
        return response()->json($context->view($workspace, $project))->header('Cache-Control', 'no-store');
    }

    public function version(string $tenant, string $workspace, string $project, string $version, ProjectContext $context): JsonResponse
    {
        return response()->json($context->version($workspace, $project, $version))->header('Cache-Control', 'no-store');
    }

    public function mutate(Request $r, string $tenant, string $workspace, string $project, ProjectContext $context): JsonResponse
    {
        $d = $r->validate(['action' => ['required', 'in:save,activate,deactivate,reload'], 'expected_revision' => ['required', 'integer', 'min:1'], 'expected_draft' => ['present', 'nullable', 'uuid'], 'configuration' => ['required_if:action,save', 'array']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'project_context_invalid');

        return response()->json($context->mutate($workspace, $project, $d['action'], $d, (string) $r->header('Idempotency-Key')))->header('Cache-Control', 'no-store');
    }
}
