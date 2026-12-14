<?php

namespace App\Platform\AI;

/** User-facing counts from a frozen run, never instruction/evidence text or an authorization grant. */
final class ContextOverview
{
    /** @param array<string,mixed> $snapshot
     * @return array<string,mixed>|null */
    public function frozen(array $snapshot): ?array
    {
        if (! isset($snapshot['context_engine'])) {
            return null; // Historical runs cannot acquire invented assembly evidence.
        }
        $memory = ['personal' => 0, 'project' => 0, 'workspace' => 0];
        foreach ($snapshot['memory_context']['records'] ?? [] as $record) {
            if (array_key_exists($record['scope'] ?? '', $memory)) {
                $memory[$record['scope']]++;
            }
        }
        $sources = [];
        foreach ($snapshot['evidence'] ?? [] as $evidence) {
            if (isset($evidence['source_version'])) {
                $sources[$evidence['source_version']] = true;
            }
        }

        return [
            'version' => 1,
            'profile_version' => $snapshot['profile_version'] ?? null,
            'workspace_sections' => count($snapshot['workspace_context']['sections'] ?? []),
            'project_sections' => count($snapshot['project_context']['sections'] ?? []),
            'memory_by_scope' => $memory,
            'document_sources' => count($sources),
            'document_excerpts' => count($snapshot['evidence'] ?? []),
            'skills' => count(array_filter($snapshot['packages'] ?? [], fn ($package) => ($package['kind'] ?? null) === 'skill')),
            'history_messages' => $snapshot['history_message_count'] ?? 0,
            'provider_session_state_transferred' => $snapshot['conversation_context']['provider_session_state_transferred'] ?? null,
            'meaning' => 'frozen_supplied_context_not_proof_of_comprehension_or_verified_facts',
        ];
    }
}
