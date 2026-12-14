<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Scope;
use App\Platform\Processing\Recordings;
use App\Platform\Processing\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class RecordingController extends Controller
{
    public function availability(string $tenant, string $workspace, string $project, Recordings $recordings): JsonResponse
    {
        app(Scope::class)->get('ai_projects', $workspace, $project);

        return response()->json($recordings->metadata($workspace))->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $r, string $tenant, string $workspace, string $project, Recordings $recordings): Response
    {
        $p = app(Scope::class)->get('ai_projects', $workspace, $project);
        $d = $r->validate(['recording' => ['nullable', 'uuid'], 'page' => ['nullable', 'integer', 'between:1,100000']]);

        return Inertia::render('ai/transcriptions', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'project' => ['id' => $project, 'name' => $p->name], 'availability' => $recordings->metadata($workspace), 'recordings' => $recordings->listing($workspace, $project, (int) ($d['page'] ?? 1)), 'selected' => isset($d['recording']) ? $recordings->view($workspace, $project, $d['recording']) : null]);
    }

    public function upload(Request $r, string $tenant, string $workspace, string $project, Recordings $recordings): JsonResponse
    {
        $d = $r->validate(['audio' => ['required', 'file', 'max:'.(int) ceil(config('processing.recording_bytes') / 1024)], 'language' => ['required', 'string', 'max:12']]);
        abort_unless(array_diff(array_keys($r->all()), ['audio', 'language']) === [], 422, 'unknown_transcription_field');
        $id = $recordings->upload($workspace, $project, $r->file('audio'), $d['language'], (string) $r->header('Idempotency-Key'));

        return response()->json($recordings->view($workspace, $project, $id), 202)->header('Cache-Control', 'private, no-store');
    }

    public function status(string $tenant, string $workspace, string $project, string $recording, Recordings $recordings): JsonResponse
    {
        return response()->json($recordings->view($workspace, $project, $recording))->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $r, string $tenant, string $workspace, string $project, string $recording, Recordings $recordings): JsonResponse
    {
        $r->validate(['authorize_transcription' => ['required', 'accepted']]);
        $recordings->start($workspace, $project, $recording);

        return response()->json($recordings->view($workspace, $project, $recording), 202)->header('Cache-Control', 'private, no-store');
    }

    public function cancel(string $tenant, string $workspace, string $project, string $recording, Recordings $recordings): JsonResponse
    {
        $recordings->cancel($workspace, $project, $recording);

        return response()->json($recordings->view($workspace, $project, $recording))->header('Cache-Control', 'private, no-store');
    }

    public function document(Request $r, string $tenant, string $workspace, string $project, string $recording, Recordings $recordings): JsonResponse
    {
        $d = $r->validate(['title' => ['required', 'string', 'max:160']]);

        return response()->json($recordings->saveDocument($workspace, $project, $recording, $d['title']), 201)->header('Cache-Control', 'private, no-store');
    }

    public function export(string $tenant, string $workspace, string $project, string $recording, Recordings $recordings): \Illuminate\Http\Response
    {
        $r = $recordings->view($workspace, $project, $recording);
        abort_unless($r['transcript'] !== '', 404, 'transcription_not_available');

        return response($r['transcript'], 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="transcript.txt"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function settings(Request $r, string $tenant, string $workspace, Recordings $recordings): JsonResponse
    {
        $d = $r->validate(['enabled' => ['required', 'boolean'], 'budget_seconds' => ['required', 'integer', 'between:0,1000000'], 'authorized' => ['required', 'boolean']]);
        app(Settings::class)->save($workspace, 'transcription', ['enabled' => $d['enabled'], 'budget_limit' => $d['budget_seconds'], 'authorized' => $d['authorized'], 'backend' => 'openai', 'model' => 'gpt-transcribe', 'dimensions' => 512]);

        return response()->json($recordings->metadata($workspace))->header('Cache-Control', 'private, no-store');
    }
}
