<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;

/** Privileged metadata projection. Never return the decrypted snapshot or raw provider events. */
final class CoreExecutionDiagnostic
{
    public function __construct(private Scope $scope) {}

    /** @return array<string,mixed> */
    public function show(string $w, string $id): array
    {
        Operator::authorize();
        $r = $this->scope->get('ai_runs', $w, $id);
        abort_unless((int) $r->principal_id === app(TenantContext::class)->userId(), 404);
        app(Knowledge::class)->conversation($w, $r->project_id, $r->conversation_id);
        $json = Crypt::decryptString($r->snapshot);
        abort_unless(hash_equals($r->snapshot_digest, hash('sha256', $json)), 422, 'snapshot_integrity_failed');
        $f = Scope::decode($json);
        $core = isset($f['core']) ? array_intersect_key($f['core'], array_flip(['binding_id', 'package_id', 'version', 'sha256', 'bytes', 'activation', 'expires_at', 'revoked_at'])) : null;
        $coverage = [];
        foreach ($f['document_analysis'] ?? [] as $a) {
            $coverage[] = [...array_intersect_key($a, array_flip(['supplied_pages', 'supplied_characters', 'supplied_chunks', 'strategy', 'analysis_verified'])), 'extraction' => array_intersect_key($a['extraction'] ?? [], array_flip(['pages', 'extracted_pages', 'characters', 'missing_text_pages', 'blank_pages', 'incomplete_visual_pages', 'evaluated_pages', 'table_layout_verified', 'page_unit']))];
        }
        $wire = $this->scope->table('ai_events', $w)->where('run_id', $id)->where('type', 'runtime.delivery.attested')->orderBy('sequence')->get()->map(fn ($e) => array_intersect_key(Scope::decode($e->data), array_flip(['version', 'provider', 'adapter', 'placement', 'effective_sha256', 'effective_bytes', 'initial_messages_sha256', 'canonical_payload_sha256', 'core_included', 'core_occurrences', 'all_initial_messages_verified', 'continuation_count', 'stage'])));
        $http = $this->scope->table('ai_events', $w)->where('run_id', $id)->where('type', 'runtime.http.attested')->orderBy('sequence')->get()->map(fn ($e) => array_intersect_key(Scope::decode($e->data), array_flip(['purpose', 'attempt_id', 'snapshot_sha256', 'provider', 'model', 'canonical_payload_sha256', 'serialized_body_sha256', 'serialized_body_bytes', 'effective_sha256', 'effective_bytes', 'package_sha256', 'package_bytes', 'core_included', 'core_occurrences', 'stage'])));
        $counts = $this->scope->table('ai_events', $w)->where('run_id', $id)->whereIn('type', ['runtime.count.receipt', 'runtime.count.unresolved'])->orderBy('sequence')->get()->map(fn ($e) => ['type' => $e->type, ...array_intersect_key(Scope::decode($e->data), array_flip(['attempt_id', 'http_status', 'input_count', 'generation_started', 'billed_usage_known', 'not_a_generation_usage_receipt']))]);
        $transport = $this->scope->table('ai_events', $w)->where('run_id', $id)->where('type', 'provider.diagnostic')->orderBy('sequence')->get()->map(function ($e) {
            $data = Scope::decode($e->data);
            $safe = array_intersect_key($data, array_flip(['provider', 'protocol', 'phase', 'http_status', 'provider_request_id', 'frame_count', 'stream_bytes', 'last_event', 'terminal_status', 'usage_receipt', 'exception_kind', 'http_framing_failure', 'read_failure', 'failure_category', 'idle_timeout_seconds', 'total_timeout_seconds', 'elapsed_ms', 'partial_text_delivery', 'late_transport_after_receipt']));
            if (is_array($data['native_search'] ?? null)) {
                $safe['native_search'] = array_intersect_key($data['native_search'], array_flip(['call_limit', 'output_items', 'completed_items', 'unconfirmed_items', 'url_citations', 'consulted_sources']));
            }
            if (is_array($data['stream_state'] ?? null)) {
                $safe['stream_state'] = array_intersect_key($data['stream_state'], array_flip(['eof', 'blocked', 'timed_out', 'unread_bytes']));
            }

            return ['sequence' => $e->sequence, 'at' => $e->created_at, ...$safe];
        });
        $review = $this->scope->table('ai_events', $w)->where('run_id', $id)->where('type', 'governance.result')->orderByDesc('sequence')->first();
        $review = $review ? Scope::decode($review->data) : null;
        $attempts = $this->scope->table('ai_attempts', $w)->where('run_id', $id)->get(['id', 'step', 'state', 'reserved_units'])->map(function ($a) use ($w) {
            return [...(array) $a, 'usage_receipt_recorded' => $this->scope->table('ai_usage', $w)->where('attempt_id', $a->id)->exists(), 'reservation_units_are_billed_tokens' => false];
        });
        $delivery = in_array($r->state, ['reconciling', 'running', 'queued', 'cancelling'], true) ? 'uncertain_or_in_progress' : ($r->state === 'failed' ? 'blocked' : ($r->state === 'cancelled' ? 'stopped' : ($review['delivery'] ?? 'not_assessed')));

        $regulatory = $f['regulatory_governance'] ?? null;
        $continuity = $f['conversation_context'] ?? null;
        if (isset($continuity['runs'])) {
            $continuity['runs'] = array_map(fn ($run) => array_diff_key($run, ['regulatory_governance' => true]), $continuity['runs']);
        }

        return [...($regulatory === null ? [] : ['regulatory_governance' => [
            'published_sha256' => $regulatory['published_sha256'],
            'excerpt_count' => count($regulatory['citations']),
            'required' => $regulatory['required'],
            'citation_markers_only' => true,
        ]]), 'context_engine' => $f['context_engine'] ?? null, 'skill_context' => $f['skill_context'] ?? null, 'conversation_context' => $continuity, 'frozen_memory_context' => $f['memory_context'] ?? null, 'frozen_project_context' => $f['project_context'] ?? null, 'current_workspace_context' => app(WorkspaceContext::class)->status($w), 'frozen_workspace_context' => $f['workspace_context'] ?? null, 'run_id' => $r->id, 'current_project_application' => app(CoreRuntime::class)->applicationStatus($w, $r->project_id), 'digest' => $r->snapshot_digest, 'entitlement_chain' => $f['entitlement_chain'] ?? ['status' => 'legacy_pending_license_not_a_production_right'], 'sector_runtime' => $f['sector_runtime'] ?? null, 'snapshot' => ['core' => $core], 'mode' => $core ? (isset($f['runtime_manifest']) ? 'core_assembled_not_behavior_validated' : 'core_bound_assembly_unattested') : 'community', 'profile' => ['id' => $f['profile_id'], 'version' => $f['profile_version'], 'sha256' => $f['profile_digest']], 'provider' => $f['provider'], 'model' => $f['model']['id'], 'compilation' => $f['runtime_manifest'] ?? ['recorded' => false, 'effective_sha256' => $f['effective_instruction_sha256'] ?? null, 'core_included' => 'not_attested_by_historical_snapshot'], 'document_coverage' => $coverage, 'evidence_excerpt_count' => count($f['evidence'] ?? []), 'retrieval_coverage' => array_map(fn ($s) => array_intersect_key($s, array_flip(['supplied_pages', 'supplied_characters', 'purposes', 'location_unit'])), $f['evidence_integrity']['sources'] ?? []), 'wire_attestations' => $wire, 'http_boundary_attestations' => $http, 'transport_diagnostics' => $transport, 'input_count_receipts' => $counts, 'historical_final_http_receipt_absent' => $http->isEmpty(), 'historical_wire_receipt_absent' => $wire->isEmpty(), 'attempts' => $attempts, 'run_state' => $r->state, 'delivery' => $delivery, 'governance' => $review, 'enforcement' => ['deployed_baseline_level' => $core ? 2 : null, 'document_post_check_executed' => $review !== null, 'core_governed_global_label_eligible' => false, 'limited_document_level' => $core !== null && isset($f['entitlement_chain']) && ! $wire->isEmpty() && $review !== null && $r->output !== '' && ($f['governance_contract']['document_task'] ?? false) ? 4 : null, 'general_core_behavior_level5' => false, 'available_pre_checks_not_individual_execution_receipts' => ['tenant_and_conversation_authorization', 'core_live_consent_and_package_digest', 'immutable_effective_instruction_digest', 'context_and_budget_admission', 'tool_authorization'], 'unimplemented_semantic_checks' => ['critical_contradictions', 'general_claim_truth', 'business_decision_eligibility', 'complete_comprehension']], 'no_private_content' => true];
    }
}
