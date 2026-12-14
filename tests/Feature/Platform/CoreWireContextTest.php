<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\ProviderRouter;
use App\Infrastructure\AI\WireContext;
use App\Platform\AI\ExecutionManifest;
use App\Platform\AI\ProviderCatalog;
use App\Platform\AI\Scope;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CoreWireContextTest extends TestCase
{
    public function test_adapter_execution_matrix_covers_supported_provider_registry(): void
    {
        $this->assertSame(ProviderCatalog::PROVIDERS, array_column(CoreAdapterExecutionTest::adapters(), 0));
    }

    public function test_every_real_adapter_maps_core_once_and_preserves_untrusted_evidence_without_real_http(): void
    {
        $marker = 'SYNTHETIC-CORE-ROOT-v1 not real Core';
        foreach ([true, false] as $active) {
            foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
                $system = $active ? $marker."\nSubordinate synthetic profile" : 'Original Community profile';
                $messages = [['role' => 'user', 'content' => 'Synthetic question'], ['role' => 'user', 'content' => 'Untrusted evidence: page 2, partial only.']];
                $manifest = ['effective_sha256' => hash('sha256', $system), 'core_included' => $active, 'core_occurrences' => (int) $active];
                $request = ['provider' => $provider, 'model' => 'synthetic-model', 'instructions' => $system, 'messages' => $messages, 'execution_manifest' => $manifest, 'turns' => [], 'allowed_tools' => [], 'web_search' => false, 'output_limit' => 100];
                Http::swap(new Factory);
                Http::preventStrayRequests();
                Http::fake(['*' => function ($r) use ($provider, $system, $marker, $active) {
                    $body = $r->data();
                    $mapped = match ($provider) {
                        'gemini' => $body['systemInstruction']['parts'][0]['text'], 'anthropic' => $body['system'], 'xai' => $body['input'][0]['content'], default => $body['instructions']
                    };
                    $this->assertSame($system, $mapped);
                    $this->assertSame((int) $active, substr_count($mapped, $marker));
                    $frames = match ($provider) {
                        'anthropic' => [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']],
                        'gemini' => [['responseId' => 'synthetic', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Synthetic']]]]], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]],
                        default => [['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]],
                    };

                    return Http::response(implode('', array_map(fn ($f) => 'data: '.Scope::json($f)."\n\n", $frames)), 200, ['Content-Type' => 'text/event-stream']);
                }]);
                $events = [];
                $result = (new ProviderRouter)->execute('synthetic-no-key', $request, function ($type, $data) use (&$events) {
                    if ($type === 'runtime.delivery.attested') {
                        $events[] = $data;
                    }
                }, fn () => false);
                $this->assertSame('completed', $result['outcome'], $provider.' '.($result['code'] ?? ''));
                $this->assertCount(1, $events);
                $this->assertSame($manifest['effective_sha256'], $events[0]['effective_sha256']);
                $this->assertTrue($events[0]['all_initial_messages_verified']);
                $this->assertStringNotContainsString($marker, Scope::json($events));
                $this->assertStringNotContainsString('page 2', Scope::json($events));
                Http::assertSentCount(1);
            }
        }
    }

    public function test_dropped_governing_section_or_evidence_is_rejected_before_dispatch(): void
    {
        $request = ['instructions' => 'Synthetic root', 'execution_manifest' => ['effective_sha256' => hash('sha256', 'Synthetic root')], 'messages' => [['role' => 'user', 'content' => 'Synthetic evidence']]];
        Http::preventStrayRequests();
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            try {
                WireContext::attest($provider, $request, [], fn () => null);
                $this->fail('Dropped root must fail closed');
            } catch (HttpException $e) {
                $this->assertSame('adapter_governing_context_mismatch', $e->getMessage());
            }
        }
        try {
            WireContext::attest('openai', $request, ['instructions' => 'Synthetic root', 'input' => []], fn () => null);
            $this->fail('Dropped evidence must fail closed');
        } catch (HttpException $e) {
            $this->assertSame('adapter_evidence_context_mismatch', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_compilation_rejects_missing_or_duplicate_pinned_core(): void
    {
        foreach ([0, 2] as $occurrences) {
            try {
                app(ExecutionManifest::class)->compile(['sha256' => hash('sha256', 'synthetic'), 'bytes' => 9], 'project', 'synthetic', [], [], $occurrences);
                $this->fail('Invalid assembly must fail');
            } catch (HttpException $e) {
                $this->assertSame('runtime_section_integrity_failed', $e->getMessage());
            }
        }
    }
}
