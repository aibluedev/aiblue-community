<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Validator;

/** Recording consent and source review do not establish independent factual truth. */
final class MemorySemantics
{
    public const TYPES = ['stated_preference', 'reported_fact', 'evidence_backed_statement', 'authorized_decision', 'commitment', 'constraint', 'open_question', 'working_hypothesis', 'outcome', 'correction'];

    /** @param array<string,mixed> $metadata
     * @param array<string,mixed> $source
     * @return array<string,mixed> */
    public function prepare(array $metadata, array $source, bool $proposal): array
    {
        $v = Validator::make($metadata, [
            'type' => ['sometimes', 'in:'.implode(',', self::TYPES)],
            'evidence_status' => ['sometimes', 'in:reported,source_linked,source_reviewed,simulated,model_derived'],
            'attributed_to' => ['sometimes', 'nullable', 'string', 'max:200'],
            'claim_key' => ['sometimes', 'nullable', 'string', 'max:120'],
            'effective_from' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i:sP'],
            'review_after' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i:sP'],
            'source_review_confirmed' => ['sometimes', 'boolean'],
            'dependencies' => ['sometimes', 'array', 'max:8'],
            'dependencies.*' => ['required', 'array:memory_id,version_id'],
            'dependencies.*.memory_id' => ['required', 'uuid'],
            'dependencies.*.version_id' => ['required', 'uuid', 'distinct'],
        ])->validate();
        abort_unless(count($v) === count($metadata), 422, 'memory_metadata_invalid');
        $type = $v['type'] ?? ($proposal ? 'working_hypothesis' : 'reported_fact');
        $evidence = $v['evidence_status'] ?? ($proposal ? 'model_derived' : 'reported');
        if ($proposal) {
            abort_unless(! in_array($type, ['authorized_decision', 'evidence_backed_statement'], true) && in_array($evidence, ['model_derived', 'simulated'], true), 422, 'memory_proposal_is_not_authority');
        }
        if (in_array($evidence, ['source_linked', 'source_reviewed'], true) || $type === 'evidence_backed_statement') {
            abort_unless(($source['kind'] ?? 'manual') !== 'manual', 422, 'memory_evidence_basis_required');
        }
        if ($evidence === 'source_reviewed') {
            abort_unless(($v['source_review_confirmed'] ?? false) === true, 422, 'memory_source_review_required');
        }

        return ['schema_version' => 1, 'type' => $type, 'evidence_status' => $evidence, 'attributed_to' => $v['attributed_to'] ?? null, 'recorded_by' => app(TenantContext::class)->userId(), 'origin' => $proposal ? 'recorded_model_proposal' : 'explicit_user_record', 'independent_verification' => false, 'claim_key' => $v['claim_key'] ?? null, 'effective_from' => $v['effective_from'] ?? null, 'review_after' => $v['review_after'] ?? null, 'source_reviewed_by' => $evidence === 'source_reviewed' ? app(TenantContext::class)->userId() : null, 'dependencies' => $v['dependencies'] ?? []];
    }

    /** Historical versions have no invented source, verification or semantic classification.
     * @param array<string,mixed> $content
     * @return array<string,mixed> */
    public function read(array $content): array
    {
        return $content['metadata'] ?? ['schema_version' => 1, 'type' => 'unclassified', 'evidence_status' => 'reported', 'attributed_to' => null, 'recorded_by' => $content['consented_by'], 'origin' => 'legacy_explicit_user_record', 'independent_verification' => false, 'claim_key' => null, 'effective_from' => null, 'review_after' => null, 'source_reviewed_by' => null, 'dependencies' => []];
    }

    /** @param array<string,mixed> $metadata */
    public function applicable(array $metadata): bool
    {
        return (($metadata['effective_from'] ?? null) === null || now()->gte($metadata['effective_from'])) && (($metadata['review_after'] ?? null) === null || now()->lt($metadata['review_after']));
    }
}
