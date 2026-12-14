<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\ChatCrm;
use App\Platform\AI\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ChatCrmController extends Controller
{
    public function __invoke(Request $request, string $tenant, string $workspace, string $project, ChatCrm $crm, Scope $scope): JsonResponse
    {
        abort_if($scope->get('ai_projects', $workspace, $project)->archived_at !== null, 404);
        $data = $request->validate([
            'q' => ['required_without:record', 'prohibits:record', 'string', 'min:2', 'max:100'],
            'record' => ['required_without:q', 'uuid'],
            'locale' => ['sometimes', 'in:en,pt-br'],
        ]);

        return response()->json(isset($data['record'])
            ? ['documents' => $crm->choices($workspace, $project, $data['record'])]
            : ['records' => $crm->search($workspace, $project, $data['q'], $data['locale'] ?? null)])->header('Cache-Control', 'no-store');
    }
}
