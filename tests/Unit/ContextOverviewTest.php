<?php

namespace Tests\Unit;

use App\Platform\AI\ContextOverview;
use PHPUnit\Framework\TestCase;

class ContextOverviewTest extends TestCase
{
    public function test_only_frozen_counts_are_disclosed_without_protected_context(): void
    {
        $hidden = 'SYNTHETIC_PRIVATE_TEXT_MUST_NOT_APPEAR';
        $summary = (new ContextOverview)->frozen([
            'context_engine' => ['version' => 1],
            'profile_version' => 7,
            'request' => ['instructions' => $hidden, 'messages' => [['content' => $hidden]]],
            'core' => ['content' => $hidden],
            'workspace_context' => ['sections' => [['text' => $hidden]]],
            'project_context' => ['sections' => [['text' => $hidden], ['text' => $hidden]]],
            'memory_context' => ['records' => [['scope' => 'personal', 'text' => $hidden], ['scope' => 'project'], ['scope' => 'workspace'], ['scope' => 'invalid']]],
            'evidence' => [['source_version' => 'source-1', 'text' => $hidden], ['source_version' => 'source-1'], ['source_version' => 'source-2']],
            'packages' => [['kind' => 'skill', 'content' => $hidden], ['kind' => 'recipe']],
            'history_message_count' => 4,
            'conversation_context' => ['provider_session_state_transferred' => false],
        ]);
        $this->assertNotNull($summary);
        $this->assertSame(7, $summary['profile_version']);
        $this->assertSame(1, $summary['workspace_sections']);
        $this->assertSame(2, $summary['project_sections']);
        $this->assertSame(['personal' => 1, 'project' => 1, 'workspace' => 1], $summary['memory_by_scope']);
        $this->assertSame(2, $summary['document_sources']);
        $this->assertSame(3, $summary['document_excerpts']);
        $this->assertSame(1, $summary['skills']);
        $this->assertSame(4, $summary['history_messages']);
        $this->assertFalse($summary['provider_session_state_transferred']);
        $this->assertStringNotContainsString($hidden, json_encode($summary, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('core', $summary);
        $this->assertNull((new ContextOverview)->frozen(['request' => ['instructions' => $hidden]]));
    }
}
