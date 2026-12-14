<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Scope;
use App\Platform\Processing\Settings;
use App\Platform\Processing\Voice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class VoiceController extends Controller
{
    public function availability(string $tenant, string $workspace, string $project, Voice $voice): JsonResponse
    {
        app(Scope::class)->get('ai_projects', $workspace, $project);

        return response()->json($voice->metadata($workspace))->header('Cache-Control', 'no-store');
    }

    public function settings(Request $r, string $tenant, string $workspace, Voice $voice): JsonResponse
    {
        $d = $r->validate(['enabled' => ['required', 'boolean'], 'budget_seconds' => ['required', 'integer', 'min:0', 'max:1000000'], 'authorized' => ['required', 'boolean']]);
        app(Settings::class)->save($workspace, 'voice', ['enabled' => $d['enabled'], 'budget_limit' => $d['budget_seconds'], 'authorized' => $d['authorized'], 'backend' => 'openai', 'model' => 'gpt-transcribe', 'dimensions' => 512]);

        return response()->json($voice->metadata($workspace))->header('Cache-Control', 'no-store');
    }

    public function create(Request $r, string $tenant, string $workspace, string $project, Voice $voice): JsonResponse
    {
        $d = $r->validate(['audio' => ['required', 'file', 'max:'.(int) ceil(config('processing.voice_bytes') / 1024)], 'conversation_id' => ['nullable', 'uuid']]);
        abort_unless(array_diff(array_keys($r->all()), ['audio', 'conversation_id']) === [], 422, 'unknown_voice_field');

        return response()->json($voice->start($workspace, $project, $d['conversation_id'] ?? null, $r->file('audio'), (string) $r->header('Idempotency-Key')), 202)->header('Cache-Control', 'no-store');
    }

    public function recover(Request $r, string $tenant, string $workspace, string $project, Voice $voice): JsonResponse
    {
        $d = $r->validate(['key' => ['required', 'string', 'max:80', 'regex:/\A[a-zA-Z0-9_-]{16,80}\z/']]);
        $op = $voice->byKey($workspace, $project, $d['key']);

        return response()->json(['operation' => $op ? $voice->view($workspace, $project, $op->id) : null])->header('Cache-Control', 'no-store');
    }

    public function status(string $tenant, string $workspace, string $project, string $operation, Voice $voice): JsonResponse
    {
        return response()->json($voice->view($workspace, $project, $operation))->header('Cache-Control', 'no-store');
    }

    public function cancel(string $tenant, string $workspace, string $project, string $operation, Voice $voice): JsonResponse
    {
        return response()->json($voice->cancel($workspace, $project, $operation))->header('Cache-Control', 'no-store');
    }
}
