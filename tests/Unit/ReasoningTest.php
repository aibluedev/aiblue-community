<?php

namespace Tests\Unit;

use App\Platform\AI\Reasoning;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReasoningTest extends TestCase
{
    public function test_exact_models_have_only_reviewed_protocol_settings_and_default_is_omission(): void
    {
        foreach ([['openai', 'gpt-6.1-sol'], ['openai', 'gpt-6-astra'], ['openai', 'gpt-6-luna'], ['anthropic', 'claude-opus-5-5'], ['anthropic', 'claude-sonnet-5-5'], ['anthropic', 'claude-haiku-5-5'], ['gemini', 'gemini-3.8-flash'], ['gemini', 'gemini-2.5-flash'], ['xai', 'grok-4.7']] as [$p,$m]) {
            $this->assertSame([], Reasoning::resolve($p, $m)['parameters']);
            $this->assertNotNull(Reasoning::capability($p, $m)['source']);
        }
        $this->assertSame(['reasoning' => ['effort' => 'none']], Reasoning::resolve('openai', 'gpt-6-luna', 'none')['parameters']);
        $this->assertSame(['thinkingConfig' => ['thinkingBudget' => 0]], Reasoning::resolve('gemini', 'gemini-2.5-flash', 'off')['parameters']);
        $this->assertSame(['thinkingConfig' => ['thinkingLevel' => 'low']], Reasoning::resolve('gemini', 'gemini-3.8-flash', 'low')['parameters']);
        $this->assertSame('between_tools', Reasoning::resolve('anthropic', 'claude-sonnet-5-5', 'between_tools_high')['parameters']['thinking']['type']);
        $this->assertSame(['default' => []], Reasoning::capability('openai', 'gpt-6.1-sol-unknown-suffix')['choices']);
    }

    public function test_incompatible_settings_and_thinking_budget_fail_before_io(): void
    {
        foreach ([['openai', 'gpt-6.1-sol', 'none'], ['openai', 'gpt-6-astra', 'minimal'], ['anthropic', 'claude-opus-5-5', 'disabled_low'], ['anthropic', 'claude-haiku-5-5', 'disabled_xhigh'], ['anthropic', 'claude-sonnet-5-5', 'between_tools_max'], ['gemini', 'gemini-3.8-flash', 'minimal'], ['gemini', 'gemini-2.5-flash', 'high'], ['gemini', 'gemini-3.1-pro-preview', 'high'], ['xai', 'grok-4.5', 'xhigh'], ['xai', 'grok-4.7', 'none'], ['xai', 'grok-4.7', 'max']] as [$p,$m,$s]) {
            try {
                Reasoning::resolve($p, $m, $s);
                $this->fail('Incompatible reasoning accepted');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
        $this->expectException(HttpException::class);
        Reasoning::assertOutput(Reasoning::resolve('gemini', 'gemini-2.5-flash', 'budget_1024'), 1024);
    }
}
