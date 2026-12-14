<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\AnthropicMessages;
use App\Infrastructure\AI\GeminiContent;
use App\Infrastructure\AI\ProviderRouter;
use App\Infrastructure\AI\ResponsesProtocol;
use App\Infrastructure\AI\SerializedRequestGuard;
use App\Platform\AI\Scope;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SerializedRequestGuardTest extends TestCase
{
    private const PACKAGE = "SYNTHETIC ROOT — not private Core\nRegra sintética / α";

    private function fixture(string $provider, bool $core = true, bool $tools = false, bool $web = false): array
    {
        $instructions = ($core ? self::PACKAGE."\n" : '').'Identical subordinate project';
        $request = ['model' => 'synthetic-model', 'instructions' => $instructions, 'messages' => [['role' => 'user', 'content' => 'Question / história'], ['role' => 'user', 'content' => 'Partial evidence page 36']], 'turns' => [], 'allowed_tools' => $tools ? ['project_context'] : [], 'web_search' => $web, 'output_limit' => 100,
            'execution_manifest' => ['effective_sha256' => hash('sha256', $instructions), 'core_included' => $core, 'core_occurrences' => (int) $core, 'sections' => [['kind' => 'core', 'sha256' => $core ? hash('sha256', self::PACKAGE) : null, 'bytes' => $core ? strlen(self::PACKAGE) : 0]]]];
        $body = match ($provider) {
            'anthropic' => (new AnthropicMessages)->payload($request),
            'gemini' => (new GeminiContent)->payload($request),
            default => (new ResponsesProtocol)->payload($provider, $request),
        };
        $identity = ['tenant_id' => '10000000-0000-4000-8000-000000000001', 'workspace_id' => '10000000-0000-4000-8000-000000000002', 'run_id' => '10000000-0000-4000-8000-000000000003', 'attempt_id' => '10000000-0000-4000-8000-000000000004', 'snapshot_sha256' => hash('sha256', 'frozen snapshot')];
        $url = match ($provider) {
            'anthropic' => 'https://api.anthropic.com/v1/messages', 'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/synthetic-model:streamGenerateContent?alt=sse', 'xai' => 'https://api.x.ai/v1/responses', default => 'https://api.openai.com/v1/responses',
        };

        return [$request, $body, $identity, $url];
    }

    public function test_tool_schema_objects_survive_actual_serialization_for_generation_and_count(): void
    {
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            foreach ([false, true] as $core) {
                foreach (['generation', 'count'] as $purpose) {
                    if ($provider === 'xai' && $purpose === 'count') {
                        continue; // No xAI native count endpoint is supported.
                    }
                    [$request, $body, $identity, $url] = $this->fixture($provider, $core, true);
                    if ($purpose === 'count') {
                        if ($provider === 'anthropic') {
                            unset($body['max_tokens'], $body['stream']);
                            $url .= '/count_tokens';
                        } elseif ($provider === 'gemini') {
                            $body = ['generateContentRequest' => ['model' => 'models/'.$request['model'], ...$body]];
                            $url = 'https://generativelanguage.googleapis.com/v1beta/models/synthetic-model:countTokens';
                        } else {
                            foreach (['max_output_tokens', 'stream', 'store', 'max_tool_calls', 'include'] as $field) {
                                unset($body[$field]);
                            }
                            $url .= '/input_tokens';
                        }
                    }
                    $claims = 0;
                    $events = [];
                    $guard = new SerializedRequestGuard($provider, $request, $body, $identity, self::PACKAGE, function ($type, $data) use (&$events) {
                        $events[] = $data;
                    }, function () use (&$claims) {
                        $claims++;

                        return true;
                    }, $purpose);
                    $mock = new MockHandler([new Response(200, [], '{}')]);
                    $response = (new Factory)->createPendingRequest()->setHandler($guard->handler($mock))->post($url, $body);
                    $this->assertSame(200, $response->status());
                    $this->assertSame(1, $claims);
                    $this->assertCount(1, $events);
                    $this->assertSame(hash('sha256', Scope::json($body)), $events[0]['canonical_payload_sha256']);
                    $this->assertSame($purpose, $events[0]['purpose']);
                    $this->assertSame((int) $core, $events[0]['core_occurrences']);
                    $typed = json_decode((string) $mock->getLastRequest()->getBody(), false, 64, JSON_THROW_ON_ERROR);
                    $this->assertSame(Scope::json($body), Scope::json($typed));
                }
            }
        }
    }

    public function test_native_search_empty_objects_are_valid_but_object_to_array_tampering_is_refused(): void
    {
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            // Gemini native search uses an empty object; local function schemas do on every adapter.
            foreach ([false, true] as $core) {
                [$request, $body, $identity, $url] = $this->fixture($provider, $core, false, true);
                $guard = new SerializedRequestGuard($provider, $request, $body, $identity, self::PACKAGE, fn () => null, fn () => true);
                $mock = new MockHandler([new Response(200)]);
                $this->assertSame(200, (new Factory)->createPendingRequest()->setHandler($guard->handler($mock))->post($url, $body)->status());

                [$request, $body, $identity, $url] = $this->fixture($provider, $core, true);
                $mutated = json_decode(Scope::json($body), true, 64, JSON_THROW_ON_ERROR);
                $this->assertNotSame(Scope::json($body), Scope::json($mutated));
                $mock = new MockHandler([new Response(200)]);
                $guard = new SerializedRequestGuard($provider, $request, $body, $identity, self::PACKAGE, fn () => $this->fail('No attestation on object tampering'), fn () => $this->fail('No claim on object tampering'));
                try {
                    ($guard->handler($mock))(new Request('POST', $url, ['Content-Type' => 'application/json'], Scope::json($mutated)), []);
                    $this->fail('Objects changed into arrays must fail before dispatch');
                } catch (RuntimeException $e) {
                    $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
                }
                $this->assertNull($mock->getLastRequest());
            }
        }
    }

    public function test_actual_laravel_serialization_reaches_terminal_guard_for_each_provider_and_mode(): void
    {
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            foreach ([false, true] as $core) {
                [$request, $body, $identity, $url] = $this->fixture($provider, $core);
                $events = [];
                $guard = new SerializedRequestGuard($provider, $request, $body, $identity, self::PACKAGE, function ($type, $data) use (&$events) {
                    $events[] = [$type, $data];
                }, fn () => true);
                // There is no network handler in this stack. Laravel serializes normally; MockHandler is terminal.
                $mock = new MockHandler([new Response(200, [], '{}')]);
                $response = (new Factory)->createPendingRequest()->setHandler($guard->handler($mock))->withToken('synthetic-secret-never-log')->post($url, $body);
                $this->assertSame(200, $response->status());
                $this->assertCount(1, $events);
                $meta = $events[0][1];
                $this->assertSame('runtime.http.attested', $events[0][0]);
                $this->assertSame($identity['attempt_id'], $meta['attempt_id']);
                $this->assertSame($identity['snapshot_sha256'], $meta['snapshot_sha256']);
                $this->assertSame((int) $core, $meta['core_occurrences']);
                $this->assertSame(hash('sha256', Scope::json($body)), $meta['canonical_payload_sha256']);
                $this->assertSame(hash('sha256', (string) $mock->getLastRequest()->getBody()), $meta['serialized_body_sha256']);
                foreach ([self::PACKAGE, 'Partial evidence', 'synthetic-secret-never-log', 'Identical subordinate project'] as $private) {
                    $this->assertStringNotContainsString($private, Scope::json($events));
                }
            }
        }
    }

    public function test_tampering_after_array_attestation_never_reaches_transport_or_claim(): void
    {
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            [$request, $body, $identity, $url] = $this->fixture($provider);
            $mutations = [fn ($b) => [], fn ($b) => [...$b, 'injected' => 'evil'], fn ($b) => [...$b, 'stream' => false]];
            foreach ($mutations as $mutate) {
                $mock = new MockHandler([new Response(200)]);
                $guard = new SerializedRequestGuard($provider, $request, $body, $identity, self::PACKAGE, fn () => $this->fail('No success event on tamper'), fn () => $this->fail('No claim on tamper'));
                try {
                    (new Factory)->createPendingRequest()->setHandler($guard->handler($mock))
                        ->withRequestMiddleware(fn ($r) => $r->withBody(Utils::streamFor(Scope::json($mutate($body)))))
                        ->post($url, $body);
                    $this->fail('Tampering must fail');
                } catch (RuntimeException $e) {
                    $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
                }
                $this->assertNull($mock->getLastRequest());
            }
        }
    }

    public function test_duplicate_dispatch_and_failed_durable_claim_fail_closed(): void
    {
        [$request, $body, $identity, $url] = $this->fixture('openai');
        $claimed = false;
        $claim = function () use (&$claimed) {
            if ($claimed) {
                return false;
            } $claimed = true;

            return true;
        };
        $mock = new MockHandler([new Response(200)]);
        $http = new Request('POST', $url, ['Content-Type' => 'application/json'], Scope::json($body));
        foreach ([0, 1, 2] as $i) {
            $guard = new SerializedRequestGuard('openai', $request, $body, $identity, self::PACKAGE, fn () => null, $claim);
            $handler = $guard->handler($mock);
            if ($i === 0) {
                $handler($http, [])->wait();
                try {
                    $handler($http, []);
                    $this->fail('Same-instance duplicate');
                } catch (RuntimeException $e) {
                    $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
                }
            } else {
                try {
                    $handler($http, []);
                    $this->fail('Cross-instance duplicate');
                } catch (RuntimeException $e) {
                    $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
                }
            }
        }
        $this->assertCount(0, $mock);
    }

    public function test_wrong_endpoint_method_invalid_json_and_consumed_body_are_rejected(): void
    {
        [$request, $body, $identity, $url] = $this->fixture('openai');
        $raw = Scope::json($body);
        $consumed = new Request('POST', $url, ['Content-Type' => 'application/json'], $raw);
        $consumed->getBody()->read(1);
        foreach ([new Request('POST', 'https://wrong.invalid', ['Content-Type' => 'application/json'], $raw), new Request('GET', $url, ['Content-Type' => 'application/json'], $raw), new Request('POST', $url, ['Content-Type' => 'application/json'], '{'), $consumed] as $http) {
            $guard = new SerializedRequestGuard('openai', $request, $body, $identity, self::PACKAGE, fn () => $this->fail(), fn () => $this->fail());
            try {
                ($guard->handler(fn () => $this->fail()))($http, []);
                $this->fail();
            } catch (RuntimeException $e) {
                $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
            }
        }
    }

    public function test_false_package_fingerprint_and_community_leak_are_rejected(): void
    {
        foreach ([true, false] as $core) {
            [$request, $body, $identity] = $this->fixture('openai', $core);
            if ($core) {
                $request['execution_manifest']['sections'][0]['sha256'] = str_repeat('0', 64);
            } else {
                $body['input'][] = ['role' => 'user', 'content' => self::PACKAGE];
            }
            try {
                new SerializedRequestGuard('openai', $request, $body, $identity, self::PACKAGE, fn () => $this->fail(), fn () => $this->fail());
                $this->fail();
            } catch (RuntimeException $e) {
                $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
            }
        }
    }

    public function test_metadata_rejects_extra_fields_and_missing_scope_without_emitting_secrets(): void
    {
        [$request, $body, $identity] = $this->fixture('openai');
        foreach ([[...$identity, 'credential' => 'synthetic-secret'], array_diff_key($identity, ['tenant_id' => true])] as $invalid) {
            try {
                new SerializedRequestGuard('openai', $request, $body, $invalid, self::PACKAGE, fn () => $this->fail(), fn () => $this->fail());
                $this->fail('Only scoped allowlisted metadata is accepted');
            } catch (RuntimeException $e) {
                $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
            }
        }
    }

    public function test_payload_instruction_and_document_tampering_are_rejected_before_transport(): void
    {
        [$request, $body, $identity, $url] = $this->fixture('openai');
        $mutations = [
            [...$body, 'instructions' => 'dropped Core'],
            [...$body, 'instructions' => $body['instructions'].self::PACKAGE],
            [...$body, 'input' => [['role' => 'user', 'content' => 'replaced evidence']]],
        ];
        foreach ($mutations as $bad) {
            $mock = new MockHandler([new Response(200)]);
            $guard = new SerializedRequestGuard('openai', $request, $body, $identity, self::PACKAGE, fn () => $this->fail(), fn () => $this->fail());
            try {
                ($guard->handler($mock))(new Request('POST', $url, ['Content-Type' => 'application/json'], Scope::json($bad)), []);
                $this->fail('Changed instructions or documents must fail');
            } catch (RuntimeException $e) {
                $this->assertSame('serialized_request_integrity_failed', $e->getMessage());
            }
            $this->assertNull($mock->getLastRequest());
        }
    }

    public function test_actual_adapter_execute_path_uses_the_guarded_terminal_transport(): void
    {
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            foreach ([false, true] as $core) {
                [$request, $body, $identity] = $this->fixture($provider, $core);
                $request['provider'] = $provider;
                $metadata = [];
                $guard = new SerializedRequestGuard($provider, $request, $body, $identity, self::PACKAGE, function ($type, $data) use (&$metadata) {
                    $metadata[] = $data;
                }, fn () => true);
                $frames = match ($provider) {
                    'anthropic' => [['type' => 'message_start', 'message' => ['id' => 'synthetic', 'usage' => ['input_tokens' => 2]]], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']],
                    'gemini' => [['responseId' => 'synthetic', 'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Synthetic']]]]], 'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 1, 'totalTokenCount' => 3]]],
                    default => [['type' => 'response.completed', 'response' => ['id' => 'synthetic', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]],
                };
                $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(fn ($f) => 'data: '.Scope::json($f)."\n\n", $frames)))]);
                Http::swap(new class($guard->handler($mock)) extends Factory
                {
                    public function __construct(private readonly \Closure $terminal)
                    {
                        parent::__construct();
                    }

                    protected function newPendingRequest()
                    {
                        return parent::newPendingRequest()->setHandler($this->terminal);
                    }
                });
                try {
                    $result = (new ProviderRouter)->execute('synthetic-no-credential', $request, fn () => null, fn () => false);
                    $this->assertSame('completed', $result['outcome']);
                    $this->assertCount(1, $metadata);
                    $this->assertSame((int) $core, $metadata[0]['core_occurrences']);
                    $this->assertSame(hash('sha256', (string) $mock->getLastRequest()->getBody()), $metadata[0]['serialized_body_sha256']);
                } finally {
                    Http::swap(new Factory);
                }
            }
        }
    }
}
