<?php

namespace App\Platform\AI;

use Illuminate\Support\Str;

/** Versioned, deliberately narrow deterministic review. Never certifies comprehension or domain truth. */
final class DocumentGovernance
{
    /** @param array<string,mixed> $manifest
     * @param array<int,array<string,mixed>> $analysis
     * @return array<string,mixed> */
    public function contract(array $manifest, array $analysis, bool $documentTask): array
    {
        $full = count($manifest['sources']) > 0 && count($analysis) === count($manifest['sources']);
        foreach ($analysis as $a) {
            $extraction = $a['extraction'] ?? [];
            $pages = (int) ($extraction['pages'] ?? 0);
            $supplied = array_values(array_unique($a['supplied_pages']));
            sort($supplied);
            $matches = array_values(array_filter($manifest['sources'], fn ($source) => $source['source_version'] === $a['source_version']));
            $blank = array_values(array_unique($extraction['blank_pages'] ?? []));
            $expected = $pages > 0 ? array_values(array_diff(range(1, $pages), $blank)) : [];
            $validBlank = count(array_diff($blank, $pages > 0 ? range(1, $pages) : [])) === 0 && count(array_intersect($blank, $supplied)) === 0;
            $full = $full && $validBlank && ($a['strategy'] ?? null) === 'all_extracted_text' && $pages > 0 && $supplied === $expected && ($extraction['extracted_pages'] ?? 0) === count($expected) && ($extraction['characters'] ?? 0) > 0 && $a['supplied_characters'] === $extraction['characters'] && empty($extraction['missing_text_pages']) && empty($extraction['incomplete_visual_pages']) && count($matches) === 1;
        }

        return ['version' => 1, 'document_task' => $documentTask, 'authorized_source_count' => count($manifest['sources']), 'complete_extracted_text_supplied' => $full, 'comprehension_verified' => false, 'policy' => 'warn_after_stream_v1'];
    }

    /** @param array<string,mixed> $contract
     * @return array<string,mixed> */
    public function check(string $output, array $contract): array
    {
        abort_unless(($contract['version'] ?? null) === 1, 422, 'document_governance_version_unsupported');
        $text = Str::lower(Str::ascii(preg_replace('/```[\s\S]*?```|^>.*$/m', '', $output)));
        $warnings = [];
        $coverageClaim = false;
        foreach ((preg_split('/[.!?\n]+/', $text) ?: []) as $sentence) {
            if (preg_match('/\b(nao|not|cannot|could not|unable|sem|partial|parcial)\b/', $sentence)) {
                continue;
            }
            if (preg_match('/\b(reviewed|read|analysed|analyzed|li|revisei|analisei|analisado|revisado|leitura|analise|revisao)\b.{0,70}\b(entire|whole|all pages|complete|completa|integral|inteiro|todas as paginas|todo o documento|todo o contrato)\b|\b(full|complete|comprehensive) (document )?(review|analysis)\b/', $sentence)) {
                $coverageClaim = true;
            }
        }
        if ($coverageClaim && ! $contract['complete_extracted_text_supplied']) {
            $warnings[] = 'unsupported_full_document_review_claim';
        }
        $applicable = $contract['document_task'] && $output !== '';
        $labeled = (bool) preg_match('/\b(evidence|evidencia|evidencias|fatos|facts)\b/', $text) && (bool) preg_match('/\b(inference|inferences|inferencia|inferencias|hipotese|assumption|assumptions)\b/', $text);
        if ($applicable && ! $labeled) {
            $warnings[] = 'evidence_inference_separation_not_explicit';
        }
        $decision = (bool) preg_match('/\b(approve|approved|sign the|safe to sign|aprovado|aprove|assine|pode assinar|recomendo assinar|elegivel)\b/', $text);
        if ($applicable && $decision && ! $contract['complete_extracted_text_supplied']) {
            $warnings[] = 'decision_eligibility_not_established';
        }

        return ['version' => 1, 'delivery' => $warnings ? 'warned' : 'allowed', 'codes' => $warnings, 'output_sha256' => hash('sha256', $output), 'checks' => ['document_coverage_claim' => $coverageClaim && ! $contract['complete_extracted_text_supplied'] ? 'warning' : 'no_rule_match_not_proof', 'evidence_inference_labels' => ! $applicable ? 'not_applicable' : ($labeled ? 'labels_present_semantics_unverified' : 'warning'), 'decision_eligibility' => $applicable && $decision && ! $contract['complete_extracted_text_supplied'] ? 'warning' : 'not_verified', 'missing_information' => 'only_absent_or_partial_document_signal', 'unsupported_claims' => 'only_explicit_full_review_phrases', 'critical_contradictions' => 'not_executed', 'action_authorization' => 'separate_server_tool_checks'], 'limitations' => 'PT_EN_phrase_and_structure_rules_not_semantic_validation; streamed_text_already_visible; no automatic regeneration', 'comprehension_verified' => false];
    }
}
