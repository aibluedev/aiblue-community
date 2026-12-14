<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\Scope;
use Closure;

/** Attest the adapter array before HTTP serialization. No private content emitted. */
final class WireContext
{
    /** @param array<string,mixed> $request
     * @param array<string,mixed> $body */
    public static function attest(string $provider, array $request, array $body, Closure $emit): void
    {
        if (! isset($request['execution_manifest'])) {
            return; // Historical requests do not acquire fabricated wire receipts.
        }
        $manifest = $request['execution_manifest'];
        $version = $manifest['version'] ?? 1; // Original unversioned attestations remain valid; never invent context for them.
        abort_unless(in_array($version, [1, 2, 3], true), 422, 'runtime_manifest_version_unsupported');
        abort_unless(! isset($manifest['workspace_context']) || $version >= 2, 422, 'workspace_context_schema_unsupported');
        if ($version === 2 || isset($manifest['workspace_context'])) {
            abort_unless(($manifest['workspace_context']['schema_version'] ?? null) === 1, 422, 'workspace_context_schema_unsupported');
        }
        abort_unless(! isset($manifest['project_context']) || ($version === 3 && ($manifest['project_context']['schema_version'] ?? null) === 1), 422, 'project_context_schema_unsupported');
        abort_unless(! isset($manifest['memory_context']) || ($version === 3 && in_array($manifest['memory_context']['schema_version'] ?? null, [1, 2], true)), 422, 'memory_context_schema_unsupported');
        $text = match ($provider) {
            'anthropic' => $body['system'] ?? null,
            'gemini' => $body['systemInstruction']['parts'][0]['text'] ?? null,
            'xai' => ($body['input'][0]['role'] ?? null) === 'system' ? ($body['input'][0]['content'] ?? null) : null,
            default => $body['instructions'] ?? null,
        };
        abort_unless(is_string($text) && hash_equals($manifest['effective_sha256'], hash('sha256', $text)) && $text === $request['instructions'], 422, 'adapter_governing_context_mismatch');
        $wire = match ($provider) {
            'anthropic' => $body['messages'], 'gemini' => $body['contents'], 'xai' => array_slice($body['input'], 1), default => $body['input']
        };
        foreach ($request['messages'] as $i => $message) {
            $role = $provider === 'gemini' && $message['role'] === 'assistant' ? 'model' : $message['role'];
            $content = $provider === 'gemini' ? ($wire[$i]['parts'][0]['text'] ?? null) : ($wire[$i]['content'] ?? null);
            abort_unless(($wire[$i]['role'] ?? null) === $role && $content === $message['content'], 422, 'adapter_evidence_context_mismatch');
        }
        $emit('runtime.delivery.attested', ['version' => 1, 'provider' => $provider, 'adapter' => match ($provider) {
            'anthropic' => 'AnthropicMessages', 'gemini' => 'GeminiContent', default => 'ResponsesProtocol/'.$provider
        }, 'placement' => match ($provider) {
            'anthropic' => 'system', 'gemini' => 'systemInstruction.parts[0].text', 'xai' => 'input[0].system', default => 'instructions'
        }, 'effective_sha256' => hash('sha256', $text), 'effective_bytes' => strlen($text), 'initial_messages_sha256' => hash('sha256', Scope::json($request['messages'])), 'canonical_payload_sha256' => hash('sha256', Scope::json($body)), 'core_included' => $manifest['core_included'], 'core_occurrences' => $manifest['core_occurrences'], 'all_initial_messages_verified' => true, 'continuation_count' => count($request['turns'] ?? []), 'stage' => 'before_dispatch_not_provider_acceptance']);
    }
}
