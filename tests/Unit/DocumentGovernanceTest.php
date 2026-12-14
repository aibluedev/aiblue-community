<?php

namespace Tests\Unit;

use App\Platform\AI\DocumentGovernance;
use PHPUnit\Framework\TestCase;

class DocumentGovernanceTest extends TestCase
{
    public function test_partial_absent_and_unproven_coverage_cannot_support_full_review_claims(): void
    {
        $g = new DocumentGovernance;
        foreach (['I reviewed the entire document.', 'Realizei uma analise completa do contrato.', 'Revisei todas as paginas.'] as $text) {
            $r = $g->check($text, ['version' => 1, 'document_task' => true, 'complete_extracted_text_supplied' => false]);
            $this->assertSame('warned', $r['delivery']);
            $this->assertContains('unsupported_full_document_review_claim', $r['codes']);
            $this->assertFalse($r['comprehension_verified']);
            $this->assertArrayNotHasKey('text', $r);
        }
    }

    public function test_separation_and_missing_decision_evidence_are_structural_warnings_not_semantic_certification(): void
    {
        $g = new DocumentGovernance;
        $r = $g->check('The contract is approved. The company will certainly pay.', ['version' => 1, 'document_task' => true, 'complete_extracted_text_supplied' => false]);
        $this->assertContains('evidence_inference_separation_not_explicit', $r['codes']);
        $this->assertContains('decision_eligibility_not_established', $r['codes']);
        $this->assertSame('not_executed', $r['checks']['critical_contradictions']);
        $r = $g->check("Evidence: page 1 says payment is due.\nInference: payment certainty is unknown. I cannot claim full document review.", ['version' => 1, 'document_task' => true, 'complete_extracted_text_supplied' => false]);
        $this->assertSame('allowed', $r['delivery']);
        $this->assertFalse($r['comprehension_verified']);
    }

    public function test_complete_supply_requires_matching_source_full_pages_and_character_receipts(): void
    {
        $g = new DocumentGovernance;
        $m = ['sources' => [['source_version' => 'synthetic']]];
        $a = ['source_version' => 'synthetic', 'strategy' => 'all_extracted_text', 'supplied_pages' => [1, 2], 'supplied_characters' => 25000, 'extraction' => ['pages' => 2, 'extracted_pages' => 2, 'characters' => 25000]];
        $this->assertTrue($g->contract($m, [$a], true)['complete_extracted_text_supplied']);
        foreach ([['supplied_pages' => [1]], ['supplied_pages' => [99, 100]], ['supplied_characters' => 10000], ['source_version' => 'different'], ['strategy' => 'excerpts'], ['extraction' => []]] as $wrong) {
            $this->assertFalse($g->contract($m, [[...$a, ...$wrong]], true)['complete_extracted_text_supplied']);
        }
        $this->assertFalse($g->contract($m, [], true)['complete_extracted_text_supplied']);
    }

    public function test_blank_pages_are_distinct_from_missing_text_and_incomplete_visuals(): void
    {
        $g = new DocumentGovernance;
        $m = ['sources' => [['source_version' => 'synthetic']]];
        $a = ['source_version' => 'synthetic', 'strategy' => 'all_extracted_text', 'supplied_pages' => [1, 3], 'supplied_characters' => 300, 'extraction' => ['pages' => 3, 'extracted_pages' => 2, 'characters' => 300, 'blank_pages' => [2], 'missing_text_pages' => []]];
        $this->assertTrue($g->contract($m, [$a], true)['complete_extracted_text_supplied']);
        foreach ([['blank_pages' => [99]], ['blank_pages' => [1, 2]], ['incomplete_visual_pages' => [3]], ['missing_text_pages' => [2]]] as $wrong) {
            $bad = [...$a, 'extraction' => [...$a['extraction'], ...$wrong]];
            $this->assertFalse($g->contract($m, [$bad], true)['complete_extracted_text_supplied']);
        }
    }

    public function test_quoted_examples_and_explicit_negation_do_not_assert_full_review(): void
    {
        $g = new DocumentGovernance;
        $r = $g->check("> I reviewed the entire document.\n```\nI reviewed the entire document.\n```\nI have not reviewed the entire document.", ['version' => 1, 'document_task' => false, 'complete_extracted_text_supplied' => false]);
        $this->assertNotContains('unsupported_full_document_review_claim', $r['codes']);
    }
}
