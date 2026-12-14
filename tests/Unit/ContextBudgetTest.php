<?php

namespace Tests\Unit;

use App\Platform\AI\ContextBudget;
use PHPUnit\Framework\TestCase;

class ContextBudgetTest extends TestCase
{
    public function test_local_attestations_do_not_consume_model_context_but_model_facing_content_does(): void
    {
        $budget = new ContextBudget;
        $model = ['id' => 'synthetic-model', 'max_output_tokens' => 200, 'context_tokens' => 16000];
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $provider) {
            $request = ['provider' => $provider, 'instructions' => 'Synthetic governing instructions', 'messages' => [['role' => 'user', 'content' => 'Synthetic document evidence']], 'allowed_tools' => ['project_context'], 'web_search' => false, 'turns' => []];
            $initial = $budget->measure($request, $model);
            $execution = $budget->measure([...$request, 'execution_manifest' => ['digest' => str_repeat('a', 20000)], 'evidence_manifest' => ['metadata' => str_repeat('b', 20000)], 'dispatch_context' => ['claim' => str_repeat('c', 20000)]], $model);
            $this->assertSame($initial, $execution, $provider);
            $this->assertTrue($execution['fits']);
            $large = $budget->measure([...$request, 'instructions' => str_repeat('x', 20000)], $model);
            $this->assertFalse($large['fits']);
            $documents = $budget->measure([...$request, 'messages' => [['role' => 'user', 'content' => str_repeat('d', 20000)]]], $model);
            $this->assertFalse($documents['fits']);
            $continuation = $budget->measure([...$request, 'turns' => [['results' => str_repeat('t', 20000)]]], $model);
            $this->assertFalse($continuation['fits']);
            $this->assertFalse($budget->measure($request, [...$model, 'max_output_tokens' => 16000])['fits']);
        }
    }
}
