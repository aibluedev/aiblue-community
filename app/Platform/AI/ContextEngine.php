<?php

namespace App\Platform\AI;

/** One provider-neutral user-data lane. Privileged instructions stay in the existing runtime compiler. */
final class ContextEngine
{
    /** @param list<array{role:string,content:string}> $history
     * @param array<string,string> $facts
     * @return array{messages:list<array{role:string,content:string}>,manifest:array<string,mixed>} */
    public function messages(array $history, array $facts, string $currentRequest): array
    {
        $messages = $history;
        $sections = [];
        foreach ($facts as $kind => $content) {
            if ($content === '') {
                continue;
            }
            $index = count($messages);
            $messages[] = ['role' => 'user', 'content' => $content];
            $sections[] = ['kind' => $kind, 'message_index' => $index, 'role' => 'user', 'sha256' => hash('sha256', $content), 'bytes' => strlen($content), 'governing_instruction' => false];
        }
        $messages[] = ['role' => 'user', 'content' => $currentRequest];

        return ['messages' => $messages, 'manifest' => ['version' => 1, 'history_message_count' => count($history), 'data_sections' => $sections, 'current_request_index' => count($messages) - 1, 'current_request_sha256' => hash('sha256', $currentRequest), 'messages_sha256' => hash('sha256', Scope::json($messages)), 'hidden_reasoning_transferred' => false, 'essential_context_truncated' => false, 'selection_policy' => 'authorized_context_and_memory_existing_deterministic_selection_full_history_or_explicit_admission_failure']];
    }

    /** @param array<string,mixed> $snapshot */
    public function assertSnapshot(array $snapshot): void
    {
        if (! isset($snapshot['context_engine'])) {
            return;
        }
        $manifest = $snapshot['context_engine'];
        $messages = $snapshot['request']['messages'];
        abort_unless(($manifest['version'] ?? null) === 1 && hash_equals($manifest['messages_sha256'], hash('sha256', Scope::json($messages))), 422, 'context_engine_integrity_failed');
        foreach ($manifest['data_sections'] as $section) {
            $message = $messages[$section['message_index']] ?? null;
            abort_unless($message !== null && $message['role'] === 'user' && hash_equals($section['sha256'], hash('sha256', $message['content'])) && strlen($message['content']) === $section['bytes'], 422, 'context_engine_trust_boundary_failed');
        }
        $current = $messages[$manifest['current_request_index']] ?? null;
        abort_unless($current !== null && $manifest['current_request_index'] === count($messages) - 1 && $current['role'] === 'user' && hash_equals($manifest['current_request_sha256'], hash('sha256', $current['content'])), 422, 'context_engine_current_request_changed');
    }
}
