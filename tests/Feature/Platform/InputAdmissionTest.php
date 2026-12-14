<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\AnthropicMessages;
use App\Infrastructure\AI\GeminiContent;
use App\Platform\AI\InputAdmission;
use App\Platform\AI\Reservations;
use App\Platform\AI\Scope;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Synthetic payloads/receipts only. No credential files or real Core package. */
class InputAdmissionTest extends TestCase
{
    private ?DatabaseManager $originalDatabaseManager = null;

    private function request(string $provider, string $model): array
    {
        $instructions = 'SYNTHETIC-GOVERNANCE-ROOT; project instructions remain a separate section.';

        return ['provider' => $provider, 'model' => $model, 'instructions' => $instructions, 'messages' => [['role' => 'user', 'content' => 'Synthetic authorized evidence.']], 'output_limit' => 2048, 'web_search' => false, 'allowed_tools' => ['project_context'], 'turns' => [], 'execution_manifest' => ['effective_sha256' => hash('sha256', $instructions), 'core_included' => true, 'core_occurrences' => 1], 'reasoning' => ['parameters' => $provider === 'anthropic' ? ['thinking' => ['type' => 'adaptive', 'display' => 'omitted'], 'output_config' => ['effort' => 'low']] : ['thinkingConfig' => ['thinkingLevel' => 'low']]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->originalDatabaseManager = DB::getFacadeRoot();
        DB::shouldReceive('transactionLevel')->andReturn(0);
        config(['ai.native_input_counting' => ['anthropic' => true, 'gemini' => true]]);
    }

    protected function tearDown(): void
    {
        if ($this->originalDatabaseManager !== null) {
            DB::swap($this->originalDatabaseManager);
        }

        parent::tearDown();
    }

    public static function providers(): array
    {
        return [['anthropic', 'claude-haiku-5-5'], ['gemini', 'gemini-3.8-flash']];
    }

    #[DataProvider('providers')]
    public function test_count_uses_same_serializer_including_instructions_tools_reasoning_and_continuations(string $provider, string $model): void
    {
        $request = $this->request($provider, $model);
        $native = $provider === 'anthropic' ? [['type' => 'tool_use', 'id' => 'call-1', 'name' => 'project_context', 'input' => (object) []]] : [['functionCall' => ['id' => 'call-1', 'name' => 'project_context', 'args' => (object) []], 'thoughtSignature' => 'synthetic-signature']];
        $request['turns'] = [['opaque' => base64_encode(Scope::json($native)), 'results' => [['call_id' => 'call-1', 'output' => '{"name":"Synthetic project"}']]]];
        $generation = $provider === 'anthropic' ? app(AnthropicMessages::class)->payload($request) : app(GeminiContent::class)->payload($request);
        Http::fake(['*' => function ($r) use ($provider, $generation, $model) {
            $body = $r->data();
            if ($provider === 'anthropic') {
                $expected = $generation;
                unset($expected['max_tokens'], $expected['stream']);
                $this->assertSame('https://api.anthropic.com/v1/messages/count_tokens', $r->url());
                $this->assertTrue($r->hasHeader('x-api-key', 'synthetic-key-not-real'));
                $this->assertEquals($expected, $body);
            } else {
                $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':countTokens', $r->url());
                $this->assertTrue($r->hasHeader('x-goog-api-key', 'synthetic-key-not-real'));
                $this->assertEquals(['generateContentRequest' => ['model' => 'models/'.$model, ...$generation]], $body);
            }

            return Http::response([$provider === 'anthropic' ? 'input_tokens' : 'totalTokens' => 1234]);
        }]);
        $result = app(InputAdmission::class)->count('synthetic-key-not-real', $request);
        $this->assertSame(3282, $result['required_units']);
        $this->assertSame(hash('sha256', Scope::json($generation)), $result['generation_payload_sha256']);
        $this->assertFalse($result['measured_billed_usage']);
        $this->assertFalse($result['count_reduces_reservation']);
        $this->assertStringNotContainsString('SYNTHETIC-GOVERNANCE-ROOT', Scope::json($result));
        Http::assertSentCount(1);
    }

    public static function invalidCounts(): array
    {
        $cases = [];
        foreach (self::providers() as [$p, $m]) {
            foreach ([null, 0, -1, '123', 2.5, 2000001] as $i => $value) {
                $cases[$p.'-'.$i] = [$p, $m, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidCounts')]
    public function test_missing_or_malformed_counts_fail_closed(string $provider, string $model, mixed $count): void
    {
        Http::fake(['*' => Http::response([$provider === 'anthropic' ? 'input_tokens' : 'totalTokens' => $count])]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('input_count_unavailable');
        app(InputAdmission::class)->count('synthetic-key-not-real', $this->request($provider, $model));
    }

    #[DataProvider('providers')]
    public function test_mismatched_governing_manifest_blocks_even_the_count(string $provider, string $model): void
    {
        $request = $this->request($provider, $model);
        $request['instructions'] = 'Changed after manifest was frozen';
        try {
            app(InputAdmission::class)->count('synthetic-key-not-real', $request);
            $this->fail('Expected integrity rejection');
        } catch (HttpException $e) {
            $this->assertSame('adapter_governing_context_mismatch', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_opt_in_is_exact_model_no_search_and_never_xai_or_a_reservation_discount(): void
    {
        config(['ai.native_input_counting.anthropic' => false]);
        $this->assertFalse(InputAdmission::eligible('anthropic', 'claude-haiku-5-5', false));
        $this->assertFalse(InputAdmission::eligible('gemini', 'gemini-3.8-flash', true));
        $this->assertFalse(InputAdmission::eligible('gemini', 'gemini-unreviewed', false));
        $this->assertFalse(InputAdmission::eligible('xai', 'grok-4.7', false));
        $model = ['context_tokens' => 32000, 'max_output_tokens' => 2048];
        $guard = Reservations::plan($model, 'gemini', false, 3, true);
        $this->assertSame(34048, $guard['per_attempt_units']);
        $this->assertSame(Reservations::GUARDED, $guard['policy']);
        $this->assertFalse($guard['count_reduces_reservation']);
        $this->assertTrue(Reservations::requiresCount($guard['policy']));
        $this->assertFalse(Reservations::requiresCount(Reservations::POLICY));
        $openai = Reservations::plan($model, 'openai', false, 3, true);
        $this->assertSame(Reservations::COUNTED, $openai['policy']);
        $this->assertSame(0, $openai['per_attempt_units']);
    }
}
