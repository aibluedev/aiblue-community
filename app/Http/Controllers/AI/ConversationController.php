<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Conversations;
use App\Platform\AI\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ConversationController extends Controller
{
    public function index(Request $r, string $tenant, string $workspace, Conversations $c): JsonResponse
    {
        $d = $r->validate(['project_id' => ['required_without:view', 'prohibits:view', 'uuid'], 'view' => ['required_without:project_id', 'prohibits:project_id', 'in:all'], 'trash' => ['sometimes', 'boolean'], 'q' => ['sometimes', 'nullable', 'string', 'max:120'], 'page' => ['sometimes', 'integer', 'min:1', 'max:10000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']]);

        return response()->json($c->page($workspace, $d['project_id'] ?? null, (bool) ($d['trash'] ?? false), trim($d['q'] ?? ''), (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 20)))->header('Cache-Control', 'no-store');
    }

    public function all(Request $request, string $tenant, string $workspace, Scope $s): Response
    {
        $s->table('ai_projects', $workspace); // Explicit workspace authorization even when empty.

        $data = $request->validate(['project_id' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:120']]);
        $project = isset($data['project_id']) ? $s->get('ai_projects', $workspace, $data['project_id']) : null;

        return Inertia::render('ai/conversations', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], ...($project ? ['project' => ['id' => $project->id, 'name' => $project->name]] : []), 'query' => trim($data['q'] ?? '')]);
    }

    public function manage(Request $r, string $tenant, string $workspace, string $conversation, Conversations $c): JsonResponse
    {
        $d = $r->validate(['action' => ['required', 'in:pin,rename,trash,restore'], 'title' => ['required_if:action,rename', 'string', 'max:100'], 'pinned' => ['required_if:action,pin', 'boolean'], 'confirmed' => ['exclude_unless:action,trash', 'required', 'accepted']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'unknown_conversation_field');

        return response()->json($c->manage($workspace, $conversation, $d));
    }
}
