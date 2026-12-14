<?php

namespace Tests\Unit;

use App\Platform\AI\EvidenceIntegrity;
use PHPUnit\Framework\TestCase;

final class EvidenceIntegrityTest extends TestCase
{
    public function test_governing_runtime_is_excluded_when_no_actual_document_was_supplied(): void
    {
        $p = new EvidenceIntegrity;
        $m = $p->manifest([], [], 0);
        $candidate = 'Synthetic trusted runtime, not a user PDF.';
        $wrapped = $p->apply($candidate, $m);
        $this->assertSame(0, $m['authorized_source_count']);
        $this->assertSame(0, $m['governing_instruction_pages_processed']);
        $this->assertSame([], $m['full_text_processing_records']);
        $this->assertStringContainsString($candidate, $wrapped);
        $this->assertFalse($p->citationAllowed($m, ['source_version' => 'kernel', 'page' => 2]));
    }

    public function test_partial_excerpts_cannot_create_full_document_processing_or_page_receipts(): void
    {
        $p = new EvidenceIntegrity;
        $m = $p->manifest([['source_version' => 'authorized-v1', 'source_sha256' => 'original-hash', 'page' => 2, 'text' => 'Actual excerpt.', 'purpose' => 'knowledge_excerpt']], [], 0);
        $this->assertSame([2], $m['sources'][0]['supplied_pages']);
        $this->assertSame([], $m['full_text_processing_records']);
        $this->assertTrue($p->citationAllowed($m, ['source_version' => 'authorized-v1', 'page' => 2]));
        $this->assertFalse($p->citationAllowed($m, ['source_version' => 'authorized-v1', 'page' => 3]));
        $this->assertFalse($m['analysis_comprehension_verified']);
    }

    public function test_real_processing_records_remain_distinct_from_verified_comprehension(): void
    {
        $p = new EvidenceIntegrity;
        $e = [];
        foreach ([1, 2, 3] as $page) {
            $e[] = ['source_version' => 'v2', 'source_sha256' => 'hash', 'page' => $page, 'text' => 'Provided page '.$page, 'purpose' => 'attachment_full_text'];
        }
        $m = $p->manifest($e, [['source_version' => 'v2', 'supplied_pages' => [1, 2, 3], 'supplied_characters' => 45, 'strategy' => 'all_extracted_text', 'analysis_verified' => false]], 4);
        $this->assertSame([1, 2, 3], $m['sources'][0]['supplied_pages']);
        $this->assertCount(1, $m['full_text_processing_records']);
        $this->assertFalse($m['full_text_processing_records'][0]['analysis_verified']);
        $this->assertFalse($m['persistent_personal_memory']['implemented']);
        $this->assertSame(4, $m['history_message_count']);
    }

    public function test_text_segments_are_explicit_without_changing_historical_manifest_reconstruction(): void
    {
        $p = new EvidenceIntegrity;
        $evidence = [['source_version' => 'text-v1', 'source_sha256' => 'hash', 'page' => 834, 'text' => 'Tail fact', 'purpose' => 'knowledge_excerpt', 'coverage' => ['page_unit' => 'logical_text_segment']]];
        $current = $p->manifest($evidence, [], 0);
        $this->assertSame(2, $current['version']);
        $this->assertSame('logical_text_segment', $current['sources'][0]['location_unit']);
        $legacy = $p->manifest($evidence, [], 0, 1);
        $this->assertSame(1, $legacy['version']);
        $this->assertArrayNotHasKey('location_unit', $legacy['sources'][0]);
        $this->assertSame([834], $legacy['sources'][0]['supplied_pages']);
        $this->assertFalse($current['analysis_comprehension_verified']);
    }
}
