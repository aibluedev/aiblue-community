<?php

namespace Tests\Unit;

use App\Platform\AI\SourceCapacity;
use Tests\TestCase;

final class SourceCapacityGateTest extends TestCase
{
    public function test_an_environment_flag_cannot_activate_expansion_before_integrity_acceptance(): void
    {
        config(['source_capacity.enabled' => true, 'ai.document_evidence_integrity_verified' => false]);
        $this->assertFalse(SourceCapacity::expanded());
        $this->assertSame(32, SourceCapacity::value('pdf_pages'));
        $this->assertSame(64000, SourceCapacity::value('extracted_characters'));
    }

    public function test_expanded_targets_are_distinct_byte_and_character_caps_after_both_gates(): void
    {
        config(['source_capacity.enabled' => true, 'ai.document_evidence_integrity_verified' => true]);
        $this->assertSame(52428800, SourceCapacity::fileBytes('pdf'));
        $this->assertSame(5242880, SourceCapacity::fileBytes('txt'));
        $this->assertSame(52428800, SourceCapacity::fileBytes('doc'));
        $this->assertSame(52428800, SourceCapacity::fileBytes('docx'));
        $this->assertSame(2000, SourceCapacity::value('word_segments'));
        $this->assertSame(5000000, SourceCapacity::value('extracted_characters'));
        $this->assertSame(500, SourceCapacity::value('pdf_pages'));
    }
}
