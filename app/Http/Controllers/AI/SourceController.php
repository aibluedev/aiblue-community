<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Knowledge;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\AI\SourceCapacity;
use App\Platform\AI\Websites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class SourceController extends Controller
{
    public function knowledge(string $tenant, string $workspace, string $project, Scope $s): Response
    {
        $p = $s->get('ai_projects', $workspace, $project);

        return Inertia::render('ai/knowledge', ['websites' => app(Websites::class)->index($workspace, $project), 'websiteLimits' => app(Websites::class)->limits(), 'limits' => SourceCapacity::limits(), 'expandedCapacity' => SourceCapacity::expanded(), 'workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'project' => ['id' => $project, 'name' => $p->name], 'sources' => $s->table('ai_sources', $workspace)->where('project_id', $project)->where('kind', 'knowledge')->whereNull('website_id')->whereNull('detached_at')->orderByDesc('created_at')->get(['id', 'name', 'status', 'coverage']), 'canManage' => app(ProjectAccess::class)->canManage($workspace, $project)]);
    }

    public function composer(string $tenant, string $workspace, string $project, Knowledge $knowledge): JsonResponse
    {
        return response()->json($knowledge->composerSources($workspace, $project))
            ->header('Cache-Control', 'private, no-store');
    }

    public function attach(Request $r, string $tenant, string $workspace, string $project, string $conversation, Knowledge $k): JsonResponse
    {
        $r->validate(['file' => ['required', 'file', 'max:'.(int) ceil(max(SourceCapacity::value('pdf_bytes'), SourceCapacity::value('text_bytes'), SourceCapacity::value('word_bytes')) / 1024)]]);
        abort_if($r->has('kind') || $r->has('conversation_id') || $r->has('provider_file_id'), 422, 'attachment_scope_is_route_bound');

        return response()->json(['id' => $k->upload($workspace, $project, $r->file('file'), 'attachment', $conversation)], 202);
    }

    public function detach(string $tenant, string $workspace, string $project, string $conversation, string $source, Knowledge $k): JsonResponse
    {
        $k->detach($workspace, $project, $conversation, $source);

        return response()->json(['removed' => true]);
    }

    public function promote(Request $r, string $tenant, string $workspace, string $project, string $conversation, string $source, Knowledge $k): JsonResponse
    {
        $r->validate(['confirm_project_visibility' => ['required', 'accepted']]);

        return response()->json(['id' => $k->promote($workspace, $project, $conversation, $source), 'visibility' => 'project_workspace_members'], 201);
    }

    public function thumbnail(Request $r, string $tenant, string $workspace, string $project, string $source, Knowledge $k): HttpResponse
    {
        $d = $r->validate(['conversation_id' => ['required', 'uuid']]);
        $record = $k->source($workspace, $project, $source, $d['conversation_id']);
        abort_unless($record->status === 'ready' && in_array($record->mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);
        $file = $k->download($workspace, $project, $source, $d['conversation_id']);

        return response($file['bytes'])->header('Content-Type', $record->mime)->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff')->header('Content-Security-Policy', "default-src 'none'; sandbox");
    }

    public function download(Request $r, string $tenant, string $workspace, string $project, string $source, Knowledge $k): HttpResponse
    {
        $d = $r->validate(['conversation_id' => ['nullable', 'uuid']]);
        $file = $k->download($workspace, $project, $source, $d['conversation_id'] ?? null);
        $name = preg_replace('/[^\pL\pN._ -]/u', '_', $file['name']);

        return response($file['bytes'])->header('Content-Type', 'application/octet-stream')->header('Content-Disposition', HeaderUtils::makeDisposition('attachment', $name, 'source-document'))->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
