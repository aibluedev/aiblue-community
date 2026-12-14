<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\AdmitRun;
use App\Platform\AI\Cancellation;
use App\Platform\AI\ConversationView;
use App\Platform\AI\CoreAuto;
use App\Platform\AI\Knowledge;
use App\Platform\AI\RunDelivery;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class RunController extends Controller
{
    public function create(Request $r, string $tenant, string $workspace, string $project): JsonResponse
    {
        $d = $r->validate(['routing_mode' => ['sometimes', 'in:manual,core_auto'], 'routing_decision' => ['sometimes', 'string', 'max:16000'], 'provider' => ['sometimes', 'in:openai,anthropic,gemini,xai'], 'conversation_id' => ['required', 'uuid'], 'input' => ['required', 'string', 'max:6000'], 'model' => ['required', 'string', 'max:100'], 'web_search' => ['required', 'boolean'], 'reasoning' => ['sometimes', 'string', 'max:60'], 'document_mode' => ['sometimes', 'in:retrieve,direct,analyze'], 'max_response_tokens' => ['sometimes', 'integer', 'min:16', 'max:2000000'], 'response_format' => ['sometimes', 'in:message,document'], 'test_profile_id' => ['sometimes', 'uuid'], 'skill_version' => ['sometimes', 'uuid']]);
        $d += $r->validate([
            'knowledge_source_versions' => ['sometimes', 'array', 'list', 'max:20'],
            'knowledge_source_versions.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'crm_record' => ['sometimes', 'array:id,revision', 'required_array_keys:id,revision'],
            'crm_record.id' => ['required_with:crm_record', 'uuid'],
            'crm_record.revision' => ['required_with:crm_record', 'integer', 'min:1'],
            'crm_documents' => ['sometimes', 'array', 'list', 'max:4'],
            'crm_documents.*' => ['required', 'array:id,revision'],
            'crm_documents.*.id' => ['required', 'uuid', 'distinct'],
            'crm_documents.*.revision' => ['required', 'uuid'],
        ]);
        abort_if($r->has('sector_runtime_id') || $r->has('sector_runtime') || $r->has('core_entitlement'), 422, 'sector_runtime_or_rights_cannot_be_granted_by_request');
        abort_if($r->has('x_search') || $r->has('tools') || $r->has('reasoning_parameters'), 422, 'unreviewed_tool_or_parameter_not_authorized');
        abort_if($r->has('attachment_ids') || $r->has('provider_file_id') || $r->has('file_id'), 422, 'file_references_are_server_scoped');
        if ($r->route()->getName() === 'ai.core-auto.preview') {
            abort_if(isset($d['crm_record']) || ! empty($d['crm_documents']), 422, 'chat_crm_requires_manual_routing');
            abort_if(isset($d['skill_version']), 422, 'chat_skill_requires_manual_routing');
            unset($d['routing_mode'], $d['routing_decision']);

            return response()->json(app(CoreAuto::class)->preview($workspace, $project, $d, chatPresentation: true))->header('Cache-Control', 'no-store');
        }
        abort_if(isset($d['routing_decision']) && ($d['routing_mode'] ?? 'manual') !== 'core_auto', 422, 'core_auto_decision_invalid');
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key), 422, 'idempotency_key_required');
        $admission = app(AdmitRun::class)->submit($workspace, $project, $d, $key, chatPresentation: true);
        if (isset($admission['rejection'])) {
            return response()->json($admission['rejection'], 422)->header('Cache-Control', 'no-store');
        }
        $run = $admission['run'];

        return response()->json(['id' => $run->id, 'state' => RunDelivery::state($run->state, $run->error_code)], 202);
    }

    public function conversation(string $tenant, string $workspace, string $conversation, Scope $s): JsonResponse
    {
        return response()->json(app(ConversationView::class)->snapshot($workspace, $conversation))->header('Cache-Control', 'no-store');
    }

    public function recover(Request $r, string $tenant, string $workspace, Scope $s): JsonResponse
    {
        $d = $r->validate(['key' => ['required', 'string', 'max:80']]);
        $run = $s->table('ai_runs', $workspace)->where('principal_id', $r->user()->id)->where('idempotency_key', $d['key'])->first();
        if ($run) {
            app(Knowledge::class)->conversation($workspace, $run->project_id, $run->conversation_id);
        }
        $rejection = $run ? null : $s->table('ai_admission_rejections', $workspace)->where('actor_id', $r->user()->id)->where('idempotency_sha256', hash('sha256', $d['key']))->orderByDesc('created_at')->first();
        if ($rejection) {
            app(Knowledge::class)->conversation($workspace, $rejection->project_id, $rejection->conversation_id);
        }

        return response()->json(['request_status' => $run ? 'accepted' : ($rejection ? 'rejected_before_generation' : 'not_found'), 'rejection' => $rejection ? ['request_id' => $rejection->id, 'reason' => $rejection->reason, 'generation_started' => false] : null, 'run' => $run ? ['id' => $run->id, 'state' => RunDelivery::state($run->state, $run->error_code), 'conversation_id' => $run->conversation_id] : null])->header('Cache-Control', 'no-store');
    }

    public function events(Request $r, string $tenant, string $workspace, string $run, Scope $s): Response
    {
        $row = $s->get('ai_runs', $workspace, $run);
        app(Knowledge::class)->conversation($workspace, $row->project_id, $row->conversation_id);
        abort_if($row->provider === 'gemini' && $row->native_search_requested, 422, 'google_grounding_replay_uses_authorized_conversation_view');
        $r->validate(['after' => ['sometimes', 'integer', 'min:0', 'max:99999999999']]);
        $cursor = $r->header('Last-Event-ID', $r->query('after', '0'));
        abort_unless(ctype_digit($cursor) && strlen($cursor) < 12, 422);
        $events = $s->table('ai_events', $workspace)->where('run_id', $run)->where('sequence', '>', (int) $cursor)->whereNotIn('type', ['provider.diagnostic', 'provider.request.configured', 'provider.receipt', 'reconciliation.recorded', 'reservation.counted', 'runtime.delivery.attested', 'runtime.http.attested', 'runtime.count.receipt', 'runtime.count.unresolved'])->orderBy('sequence')->limit(250)->get();
        // Bounded SSE subscription: browser reconnects with Last-Event-ID; each batch reauthorizes.
        $body = "retry: 1000\n: authorized replay\n\n";
        foreach ($events as $e) {
            $type = $e->type;
            $data = Scope::decode($e->data);
            if ($type === 'run.reconciling' && ($data['error_code'] ?? null) === RunDelivery::RECEIPT_PENDING) {
                $type = 'run.completed';
                $data = ['state' => 'completed', 'error_code' => null];
            }
            $body .= 'id: '.$e->sequence."\nevent: ".$type."\ndata: ".Scope::json(['schema_version' => 2, 'occurred_at' => CarbonImmutable::parse($e->created_at)->toISOString(), 'run_id' => $run, 'sequence' => $e->sequence, 'type' => $type, 'data' => $data])."\n\n";
        }

        return response($body)->header('Content-Type', 'text/event-stream')->header('Cache-Control', 'no-store')->header('X-Accel-Buffering', 'no');
    }

    public function cancel(string $tenant, string $workspace, string $run, Runtime $runtime): JsonResponse
    {
        $runtime->cancel($workspace, $run);

        return response()->json(app(Cancellation::class)->result($workspace, $run))->header('Cache-Control', 'no-store');
    }
}
