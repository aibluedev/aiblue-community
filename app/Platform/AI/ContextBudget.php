<?php

namespace App\Platform\AI;

/** Measured UTF-8/serialized bytes are conservative admission estimates, never measured tokenizer counts. */
final class ContextBudget
{
    /** @param array<string,mixed>|null $workspaceContext
     * @param  array<string,mixed>  $request
     * @param  array<string,mixed>  $model
     * @return array<string,mixed>
     */
    public function measure(array $request, array $model, int $coreBytes = 0, int $projectBytes = 0, int $historyBytes = 0, int $evidenceBytes = 0, ?array $workspaceContext = null, int $packageBytes = 0): array
    {
        // These are local authorization/attestation records, not model-facing content.
        // Evidence instructions and document text remain in instructions/messages and are counted.
        $context = array_diff_key($request, array_flip(['execution_manifest', 'evidence_manifest', 'dispatch_context']));
        $serialized = strlen(Scope::json($context));
        // Explicit reserves for native protocol tool schemas/control frames that are not normalized message text.
        $tools = count($request['allowed_tools'] ?? []) * 2048 + (($request['web_search'] ?? false) ? 4096 : 0);
        $output = (int) $model['max_output_tokens'];
        $margin = 2000;
        $total = $serialized + $tools + $output + $margin;
        $documented = ContextLimits::capability($request['provider'] ?? 'openai', $model['id'])['documented_maximum'];

        return ['components' => ['protected_runtime_bytes' => $coreBytes, 'workspace_instruction_bytes' => $workspaceContext['instruction_bytes'] ?? 0, 'project_instruction_bytes' => max(0, $projectBytes - ($workspaceContext['instruction_bytes'] ?? 0) - $packageBytes), 'declarative_package_bytes' => $packageBytes, 'workspace_factual_bytes' => $workspaceContext['factual_bytes'] ?? 0, 'history_serialized_bytes' => $historyBytes, 'document_evidence_bytes' => $evidenceBytes], 'schema_version' => 2, 'method' => 'conservative_utf8_serialized_byte_heuristic_plus_reserves', 'model_tokenizer_measurement' => false, 'empirical_conversion_ratio_used' => false, 'measured_tokens' => null, 'estimated_admission_units' => $total, 'measured_serialized_bytes' => $serialized, 'core_bytes' => $coreBytes, 'project_instruction_bytes' => $projectBytes, 'history_serialized_bytes' => $historyBytes, 'evidence_serialized_bytes' => $evidenceBytes, 'tool_definition_reserve' => $tools, 'reasoning_and_output_reserve' => $output, 'reasoning_reservation_included_in_output' => ($request['provider'] ?? 'openai') !== 'xai', 'provider_enforced_reasoning_cap_verified' => ($request['provider'] ?? 'openai') === 'xai' ? false : null, 'internal_reasoning_estimate_is_separate_from_context_capacity' => ($request['provider'] ?? 'openai') === 'xai', 'safety_margin' => $margin, 'configured_context_limit' => (int) $model['context_tokens'], 'documented_context_limit' => $documented, 'documented_limit_is_not_account_entitlement' => true, 'fits' => $total <= $model['context_tokens'], 'remaining_units' => (int) $model['context_tokens'] - $total, 'provider_request_made' => false];
    }

    /** @param array<string,mixed> $budget */
    public function assertFits(array $budget, string $code): void
    {
        abort_unless($budget['fits'], 422, $code);
    }
}
