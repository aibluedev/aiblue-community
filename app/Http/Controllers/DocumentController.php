<?php

namespace App\Http\Controllers;

use App\Platform\AI\DocumentBridge;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Projects;
use App\Platform\AI\Scope;
use App\Platform\AI\SourceCapacity;
use App\Platform\Documents\Library;
use App\Platform\Tenancy\WorkspaceViews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class DocumentController extends Controller
{
    public function landing(Request $r): RedirectResponse
    {
        $w = app(WorkspaceViews::class)->dashboard($r->user()->id)['workspaces']->first();

        return redirect($w ? '/tenants/'.$w->tenant_id.'/workspaces/'.$w->id.'/documents' : '/dashboard');
    }

    public function workspace(string $tenant, string $workspace, Projects $projects): RedirectResponse
    {
        return redirect('/tenants/'.$tenant.'/workspaces/'.$workspace.'/projects/'.$projects->basic($workspace).'/documents');
    }

    private function key(Request $r): string
    {
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key), 422, 'document_request_key_required');

        return $key;
    }

    /** @param array<string,mixed> $validated */
    private function exact(Request $r, array $validated): void
    {
        abort_unless(array_diff(array_keys($r->all()), array_keys($validated)) === [], 422, 'unknown_document_field');
    }

    public function index(Request $r, string $tenant, string $workspace, string $project, Library $library, Scope $scope): InertiaResponse|JsonResponse
    {
        $d = $r->validate(['folder' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:200'], 'trash' => ['sometimes', 'boolean']]);
        $data = $library->listing($workspace, $project, $d['folder'] ?? null, trim($d['q'] ?? ''), (bool) ($d['trash'] ?? false));
        if ($r->expectsJson() && ! $r->header('X-Inertia')) {
            return response()->json($data)->header('Cache-Control', 'no-store');
        }
        $p = $scope->get('ai_projects', $workspace, $project);

        return Inertia::render('documents/library', ['sourceLimits' => SourceCapacity::limits(), 'workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'project' => ['id' => $project, 'name' => $p->name], 'library' => $data, 'canManage' => app(ProjectAccess::class)->canManage($workspace, $project), 'conversations' => app(DocumentBridge::class)->conversations($workspace, $project)]);
    }

    public function show(Request $r, string $tenant, string $workspace, string $project, string $document, Library $library, Scope $scope): InertiaResponse|JsonResponse
    {
        $d = $r->validate(['revision' => ['nullable', 'uuid']]);
        $doc = $library->view($workspace, $project, $document, $d['revision'] ?? null);
        if ($r->expectsJson() && ! $r->header('X-Inertia')) {
            return response()->json($doc)->header('Cache-Control', 'no-store');
        }
        $p = $scope->get('ai_projects', $workspace, $project);

        return Inertia::render('documents/editor', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'project' => ['id' => $project, 'name' => $p->name], 'document' => $doc, 'canManage' => app(ProjectAccess::class)->canManage($workspace, $project), 'conversations' => app(DocumentBridge::class)->conversations($workspace, $project)]);
    }

    public function create(Request $r, string $tenant, string $workspace, string $project, Library $library): JsonResponse
    {
        $d = $r->validate(['title' => ['required', 'string', 'max:160'], 'content' => ['present', 'string', 'max:128000'], 'folder_id' => ['nullable', 'uuid']]);
        $this->exact($r, $d);

        return response()->json($library->create($workspace, $project, $d, $this->key($r)), 201);
    }

    public function workingResponse(Request $r, string $tenant, string $workspace, string $project, Library $library): JsonResponse
    {
        $d = $r->validate(['run_id' => ['required', 'uuid']]);
        $this->exact($r, $d);

        return response()->json($library->fromRun($workspace, $project, $d['run_id'], $this->key($r)), 201);
    }

    public function response(Request $r, string $tenant, string $workspace, string $project, Library $library): JsonResponse
    {
        $d = $r->validate(['conversation_id' => ['required', 'uuid'], 'message_id' => ['required', 'uuid'], 'draft' => ['sometimes', 'boolean'], 'selection' => ['sometimes', 'string', 'min:1', 'max:128000'], 'title' => ['nullable', 'string', 'max:160'], 'folder_id' => ['nullable', 'uuid']]);
        $this->exact($r, $d);

        return response()->json($library->fromResponse($workspace, $project, $d['conversation_id'], $d['message_id'], $d['title'] ?? null, $d['folder_id'] ?? null, $this->key($r), $d['draft'] ?? false, $d['selection'] ?? null), 201);
    }

    /** Read-only, live-authorized copy projection; creates no Canvas, document, run or usage. */
    public function responseProjection(Request $r, string $tenant, string $workspace, string $project, DocumentBridge $bridge): JsonResponse
    {
        $d = $r->validate(['conversation_id' => ['required', 'uuid'], 'message_id' => ['required', 'uuid']]);
        $this->exact($r, $d);
        $result = $bridge->completedResponse($workspace, $project, $d['conversation_id'], $d['message_id']);

        return response()->json(['content' => $result['content'], 'format' => 'markdown'])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $r, string $tenant, string $workspace, string $project, string $document, Library $library): JsonResponse
    {
        $d = $r->validate(['expected_version' => ['required', 'integer', 'min:1'], 'title' => ['required', 'string', 'max:160'], 'content' => ['present', 'string', 'max:128000']]);
        $this->exact($r, $d);

        return response()->json($library->save($workspace, $project, $document, $d['expected_version'], $d['title'], $d['content'], $this->key($r)));
    }

    public function organize(Request $r, string $tenant, string $workspace, string $project, string $document, Library $library): JsonResponse
    {
        $d = $r->validate(['expected_version' => ['required', 'integer', 'min:1'], 'title' => ['sometimes', 'string', 'max:160'], 'folder_id' => ['sometimes', 'nullable', 'uuid'], 'trash' => ['sometimes', 'boolean'], 'share_to_project' => ['sometimes', 'accepted'], 'save_to_documents' => ['sometimes', 'accepted']]);
        $this->exact($r, $d);

        return response()->json($library->organize($workspace, $project, $document, $d['expected_version'], array_intersect_key($d, array_flip(['title', 'folder_id', 'trash', 'share_to_project', 'save_to_documents']))));
    }

    public function duplicate(Request $r, string $tenant, string $workspace, string $project, string $document, Library $library): JsonResponse
    {
        $d = $r->validate(['title' => ['required', 'string', 'max:160'], 'folder_id' => ['nullable', 'uuid']]);
        $this->exact($r, $d);

        return response()->json($library->duplicate($workspace, $project, $document, $d['title'], $d['folder_id'] ?? null, $this->key($r)), 201);
    }

    public function restoreVersion(Request $r, string $tenant, string $workspace, string $project, string $document, Library $library): JsonResponse
    {
        $d = $r->validate(['revision_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1']]);
        $this->exact($r, $d);

        return response()->json($library->restoreVersion($workspace, $project, $document, $d['revision_id'], $d['expected_version'], $this->key($r)));
    }

    public function upload(Request $r, string $tenant, string $workspace, string $project, Library $library): JsonResponse
    {
        $d = $r->validate(['file' => ['required', 'file', 'max:'.(int) ceil(max(SourceCapacity::value('pdf_bytes'), SourceCapacity::value('text_bytes'), SourceCapacity::value('word_bytes')) / 1024)], 'folder_id' => ['nullable', 'uuid']]);
        $this->exact($r, $d);

        return response()->json($library->upload($workspace, $project, $r->file('file'), $d['folder_id'] ?? null, $this->key($r)), 201);
    }

    public function expose(Request $r, string $tenant, string $workspace, string $project, string $document, Library $library): JsonResponse
    {
        $d = $r->validate(['revision_id' => ['required', 'uuid'], 'kind' => ['required', 'in:attachment,knowledge'], 'conversation_id' => ['nullable', 'uuid']]);
        $this->exact($r, $d);

        return response()->json(['source_version' => $library->expose($workspace, $project, $document, $d['revision_id'], $d['kind'], $d['conversation_id'] ?? null)], 202);
    }

    public function folder(Request $r, string $tenant, string $workspace, string $project, Library $library, ?string $folder = null): JsonResponse
    {
        $d = $r->validate(['name' => [$folder ? 'sometimes' : 'required', 'string', 'max:160'], 'parent_id' => ['sometimes', 'nullable', 'uuid'], 'trash' => ['sometimes', 'boolean']]);
        $this->exact($r, $d);

        return response()->json($library->folderWrite($workspace, $project, $folder, $d), $folder ? 200 : 201);
    }

    public function export(Request $r, string $tenant, string $workspace, string $project, string $document, string $revision, Library $library): Response
    {
        $d = $r->validate(['format' => ['required', 'in:md,txt,pdf,docx,original']]);
        $read = $library->export($workspace, $project, $document, $revision, $d['format']);
        $read['name'] = str_replace(['/', '\\'], '-', $read['name']);
        $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($read['name'])) ?: 'document.txt';

        return response($read['bytes'])->header('Content-Type', $read['mime'])->header('Content-Disposition', HeaderUtils::makeDisposition('attachment', $read['name'], $fallback))->header('X-Content-Type-Options', 'nosniff')->header('Cache-Control', 'private, no-store');
    }
}
