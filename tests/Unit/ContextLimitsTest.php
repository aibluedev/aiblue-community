<?php

namespace Tests\Unit;

use App\Platform\AI\ContextLimits;
use App\Platform\AI\OutputLimits;
use App\Platform\AI\ProviderCatalog;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ContextLimitsTest extends TestCase
{
    public function test_all_reviewed_models_expose_documented_context_and_bounded_output(): void
    {
        foreach ([
            'openai' => [7, 1_050_000, 128_000],
            'anthropic' => [4, 1_000_000, 128_000],
            'gemini' => [8, 1_048_576, 65_536],
            'xai' => [3, 500_000, null],
        ] as $provider => [$count, $context, $output]) {
            $models = ProviderCatalog::reviewed($provider);
            $this->assertCount($count, $models);
            foreach ($models as $id => $model) {
                $this->assertSame($context, ContextLimits::capability($provider, $id)['setting_maximum'], $id);
                $capability = OutputLimits::capability($provider, $id);
                $this->assertSame($output, $capability['verified_maximum'], $id);
                $bound = $output ?? $capability['reviewed_setting_ceiling'];
                $this->assertSame($output ?? 128_000, $bound, $id);
                $model['context_tokens'] = $context;
                $model['max_output_tokens'] = $bound;
                ContextLimits::validate($provider, $model, [], 0);
                OutputLimits::validate($provider, $model, [], 0);
                try {
                    $model['max_output_tokens']++;
                    OutputLimits::validate($provider, $model, [], 0);
                    $this->fail('Above-ceiling output accepted for '.$id);
                } catch (ValidationException $error) {
                    $this->assertArrayHasKey('models.0.max_output_tokens', $error->errors(), $id);
                }
            }
        }
    }

    public function test_context_limits_are_resolved_for_exact_provider_model_and_account(): void
    {
        foreach ([
            ['anthropic', 'claude-opus-5-5', [], 1_000_000],
            ['openai', 'gpt-6.1-sol', [], 1_050_000],
            ['gemini', 'gemini-2.5-flash', [], 1_048_576],
            ['gemini', 'gemini-3.8-flash', [], 1_048_576],
            ['xai', 'grok-4.7', [], 500_000],
            ['xai', 'grok-4.7', ['context_limit' => 300_000], 300_000],
            ['xai', 'grok-4.7', ['context_limit' => 1_000_000], 500_000],
            ['gemini', 'unreviewed-synthetic-model', ['context_limit' => 1_048_576], 1_048_576],
            ['gemini', 'unreviewed-synthetic-model', ['context_limit' => '1000000'], 200_000],
            ['openai', 'claude-opus-5-5', [], 200_000],
        ] as [$provider, $model, $account, $expected]) {
            $this->assertSame($expected, ContextLimits::capability($provider, $model, $account)['setting_maximum']);
            ContextLimits::validate($provider, ['id' => $model, 'context_tokens' => $expected], $account, 0);
            try {
                ContextLimits::validate($provider, ['id' => $model, 'context_tokens' => $expected + 1], $account, 0);
                $this->fail('A setting beyond the resolved ceiling was accepted.');
            } catch (ValidationException $error) {
                $this->assertSame([$expected === 200_000 ? 'context_capability_unverified_discover_exact_model' : 'context_exceeds_verified_limit:'.$expected], $error->errors()['models.0.context_tokens']);
            }
        }
    }
}
