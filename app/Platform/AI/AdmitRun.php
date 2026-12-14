<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** An admission failure is a request record, not an accepted/paid provider attempt. */
final class AdmitRun
{
    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function submit(string $w, string $project, array $data, string $key, bool $chatPresentation = false): array
    {
        try {
            return ['run' => DB::transaction(fn () => app(Gateway::class)->submit($w, $project, $data, $key, chatPresentation: $chatPresentation))];
        } catch (HttpException $error) {
            $reason = $error->getMessage();
            if (! in_array($reason, ['document_assembly_limit_split_or_use_retrieval', 'project_budget_exhausted', 'project_request_exceeds_allowance', 'provider_budget_exhausted', 'credit_balance_insufficient', 'credit_request_exceeds_policy_cap', 'core_runtime_exceeds_model_context', 'document_exceeds_model_limit_split_or_increase_admin_limit', 'context_limit_review_configuration', 'regulatory_history_sources_changed', 'regulatory_conflicting_versions', 'regulatory_sources_outdated_or_unavailable', 'regulatory_no_relevant_sources', 'regulatory_context_budget_insufficient'], true)) {
                throw $error;
            }
            // The savepoint already rolled back every reservation/run mutation.
            app(Knowledge::class)->conversation($w, $project, $data['conversation_id']);
            $scope = app(Scope::class);
            $p = $scope->get('ai_projects', $w, $project);
            $id = $scope->insert('ai_admission_rejections', $w, ['project_id' => $project, 'conversation_id' => $data['conversation_id'], 'actor_id' => app(TenantContext::class)->userId(), 'reason' => $reason, 'idempotency_sha256' => hash('sha256', $key), 'diagnostics' => Scope::json(['provider' => $data['provider'] ?? 'openai', 'model' => $data['model'], 'web_search' => $data['web_search'], 'profile_id' => $p->published_profile, 'core_binding_id' => $p->core_binding_id, 'requested_output_override' => $data['max_response_tokens'] ?? null, 'context' => $error instanceof AdmissionFailure ? $error->diagnostics : null, 'allowance' => $error instanceof AdmissionFailure ? $error->allowance : null, 'provider_generation_started' => false])]);

            return ['rejection' => ['message' => $reason, 'request_id' => $id]];
        }
    }
}
