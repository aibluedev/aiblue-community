<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Cancellation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CancellationController extends Controller
{
    public function pending(Request $r, string $tenant, string $workspace, string $project, Cancellation $action): JsonResponse
    {
        $d = $r->validate(['conversation_id' => ['required', 'uuid'], 'key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,80}\z/']]);

        return response()->json($action->pending($workspace, $project, $d['conversation_id'], $d['key']))->header('Cache-Control', 'no-store');
    }

    public function active(string $tenant, string $workspace, string $project, string $run, Cancellation $action): JsonResponse
    {
        return response()->json($action->active($workspace, $project, $run))->header('Cache-Control', 'no-store');
    }
}
