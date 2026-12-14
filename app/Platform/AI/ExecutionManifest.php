<?php

namespace App\Platform\AI;

/** Public structure/hashes only. Never a replacement for the encrypted immutable request. */
final class ExecutionManifest
{
    /** @param array<string,mixed>|null $memoryContext
     * @param array<string,mixed>|null $projectContext
     * @param array<string,mixed>|null $workspaceContext
     * @param array<string,mixed>|null $core
     * @param array<int,array<string,mixed>> $messages
     * @param array<string,mixed> $evidence
     * @return array<string,mixed> */
    public function compile(?array $core, string $project, string $effective, array $messages, array $evidence, int $occurrences, ?array $workspaceContext = null, ?array $projectContext = null, ?array $memoryContext = null): array
    {
        abort_unless($occurrences === ($core === null ? 0 : 1), 422, 'runtime_section_integrity_failed');
        $section = fn (string $kind, string $text) => ['kind' => $kind, 'sha256' => hash('sha256', $text), 'bytes' => strlen($text)];

        $manifest = ['version' => ($projectContext !== null || $memoryContext !== null) ? 3 : ($workspaceContext === null ? 1 : 2), 'mode' => $core === null ? 'community' : 'core_assembled', 'core_included' => $core !== null, 'core_occurrences' => $occurrences, 'omitted' => false, 'truncated' => false, 'root_integrity' => $core === null ? 'not_applicable' : 'whole_pinned_package_verified_not_semantic_root_validation', 'effective_sha256' => hash('sha256', $effective), 'effective_bytes' => strlen($effective), 'sections' => [
            $section('host_evidence_policy_envelope', app(EvidenceIntegrity::class)->apply('', $evidence)),
            ['kind' => 'core', 'sha256' => $core['sha256'] ?? null, 'bytes' => $core['bytes'] ?? 0],
            $section('subordinate_project_profile_and_configuration_history', $project),
            $section('untrusted_conversation_and_evidence_messages', Scope::json($messages)),
        ], 'section_order' => ['host_policy', 'core', 'subordinate_project', 'untrusted_messages'], 'message_roles' => array_column($messages, 'role'), 'evidence_manifest_sha256' => hash('sha256', Scope::json($evidence))];
        if ($workspaceContext !== null) {
            $manifest['workspace_context'] = $workspaceContext;
            $manifest['section_order'] = ['host_policy', 'core', 'subordinate_workspace', 'subordinate_project', 'untrusted_messages_including_attributed_workspace_facts'];
            $manifest['sections'][2] = $section('subordinate_project_profile_and_configuration_history', substr($project, $workspaceContext['instruction_bytes']));
            array_splice($manifest['sections'], 2, 0, [['kind' => 'subordinate_workspace_instructions', 'sha256' => $workspaceContext['instruction_sha256'], 'bytes' => $workspaceContext['instruction_bytes']]]);
            $manifest['sections'][] = ['kind' => 'attributed_workspace_facts', 'sha256' => $workspaceContext['factual_sha256'], 'bytes' => $workspaceContext['factual_bytes']];
        }

        if ($projectContext !== null) {
            $manifest['project_context'] = $projectContext;
            $manifest['sections'][] = ['kind' => 'attributed_project_facts', 'sha256' => $projectContext['factual_sha256'], 'bytes' => $projectContext['factual_bytes']];
        }

        if ($memoryContext !== null) {
            $manifest['memory_context'] = $memoryContext;
            $manifest['sections'][] = ['kind' => 'attributed_scoped_memory', 'sha256' => $memoryContext['factual_sha256'], 'bytes' => $memoryContext['factual_bytes']];
        }

        return $manifest;
    }
}
