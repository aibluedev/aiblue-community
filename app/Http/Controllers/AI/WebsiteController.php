<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Websites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WebsiteController extends Controller
{
    public function mutate(Request $request, string $tenant, string $workspace, string $project, Websites $sites): JsonResponse
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $data = $request->validate(['action' => ['required', 'string'], 'request_id' => ['required', 'uuid']]);
        $id = $sites->mutate($workspace, $project, [...$request->only(['website_id', 'version', 'url', 'mode', 'pages', 'depth', 'path_prefix', 'acknowledged', 'selected_pages']), ...$data]);

        return response()->json(['id' => $id], 202);
    }
}
