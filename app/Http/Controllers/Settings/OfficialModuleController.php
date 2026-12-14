<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Modules\OfficialModules;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OfficialModuleController extends Controller
{
    public function index(OfficialModules $modules): JsonResponse
    {
        return response()->json(['modules' => $modules->metadata()])->header('Cache-Control', 'private, no-store');
    }

    public function change(Request $request, string $id, OfficialModules $modules): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:register,activate,deactivate,update'], 'revision' => ['required_unless:action,register', 'uuid'], 'tenant_id' => ['nullable', 'uuid'], 'workspace_id' => ['required_with:tenant_id', 'uuid'], 'project_id' => ['required_with:tenant_id', 'uuid']]);
        /** @var array{action: 'register'|'activate'|'deactivate'|'update', revision?: string, tenant_id?: string, workspace_id?: string, project_id?: string} $data */
        $change = function () use ($data, $modules, $id) {
            if ($data['action'] === 'register') {
                $modules->install($id);

                return;
            }
            $revision = $data['revision'] ?? null;
            abort_unless(is_string($revision), 422);
            match ($data['action']) {
                'activate' => $modules->activate($id, $revision, $data['workspace_id'] ?? null, $data['project_id'] ?? null),
                'deactivate' => $modules->deactivate($id, $revision),
                'update' => $modules->update($id, $revision, $data['workspace_id'] ?? null, $data['project_id'] ?? null),
            };
        };
        if (isset($data['tenant_id'])) {
            app(TenantContext::class)->run((int) $request->user()->id, $data['tenant_id'], $change);
        } else {
            $change();
        }

        return response()->json(['modules' => $modules->metadata()])->header('Cache-Control', 'private, no-store');
    }
}
