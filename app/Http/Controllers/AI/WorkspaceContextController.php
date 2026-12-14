<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\AI\WorkspaceContext;
use App\Platform\AI\WorkspaceInheritance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceContextController extends Controller
{
    public function show(string $tenant, string $workspace, WorkspaceContext $context): JsonResponse
    {
        return response()->json($context->view($workspace))->header('Cache-Control', 'no-store');
    }

    public function editor(Request $r, string $tenant, string $workspace, WorkspaceContext $context): Response
    {
        $response = Inertia::render('ai/workspace-context', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'canAdminister' => true, 'context' => $context->view($workspace, true)])->toResponse($r);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function editorData(string $tenant, string $workspace, WorkspaceContext $context): JsonResponse
    {
        return response()->json($context->view($workspace, true))->header('Cache-Control', 'no-store');
    }

    public function version(string $tenant, string $workspace, string $version, WorkspaceContext $context): JsonResponse
    {
        return response()->json($context->version($workspace, $version))->header('Cache-Control', 'no-store');
    }

    public function mutate(Request $r, string $tenant, string $workspace, WorkspaceContext $context): JsonResponse
    {
        $d = $r->validate(['action' => ['required', 'in:save,activate,deactivate,reload'], 'expected_revision' => ['required', 'integer', 'min:1'], 'expected_draft' => ['required', 'integer', 'min:1'], 'configuration' => ['required_if:action,save', 'array']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'workspace_context_unknown_field');

        return response()->json($context->mutate($workspace, $d['action'], $d, (string) $r->header('Idempotency-Key')))->header('Cache-Control', 'no-store');
    }

    public function inherited(string $tenant, string $workspace, string $project, WorkspaceInheritance $inheritance): JsonResponse
    {
        return response()->json($inheritance->view($workspace, $project))->header('Cache-Control', 'no-store');
    }

    public function inheritance(Request $r, string $tenant, string $workspace, string $project, Scope $s, Profiles $profiles, WorkspaceContext $context): JsonResponse
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $p = $s->get('ai_projects', $workspace, $project);
        if ($r->isMethod('GET')) {
            $config = $profiles->configuration($s->get('ai_profiles', $workspace, $p->published_profile));

            return response()->json(['profile_id' => $p->published_profile, 'selection' => $config['workspace_context'] ?? ['enabled' => false, 'version_id' => null, 'instruction_sections' => [], 'factual_sections' => []], 'workspace_context' => $context->view($workspace)])->header('Cache-Control', 'no-store');
        }
        $d = $r->validate(['expected_profile_id' => ['required', 'uuid'], 'selection' => ['required', 'array']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'workspace_context_unknown_field');

        return response()->json(app(WorkspaceInheritance::class)->configure($workspace, $project, $d['expected_profile_id'], $d['selection'], (string) $r->header('Idempotency-Key')))->header('Cache-Control', 'no-store');
    }
}
