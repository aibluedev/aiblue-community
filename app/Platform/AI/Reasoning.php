<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;

/** Exact model/API registry. Unknown models get omission only, never inferred family capabilities. */
final class Reasoning
{
    public const VERSION = '2026-10-25.1';

    public function __construct(private Scope $scope) {}

    /** @return array<string,mixed> */
    public static function capability(string $provider, string $model): array
    {
        $choices = ['default' => []];
        $protocol = match ($provider) {
            'anthropic' => 'Messages/2026-10-21', 'gemini' => 'GenerateContent/v1beta', default => 'Responses/v1',
        };
        $source = null;
        if ($provider === 'openai' && in_array($model, OfficialModels::IDS, true)) {
            $levels = ['low', 'medium', 'high', 'xhigh', 'max'];
            if (! in_array($model, ['gpt-6-astra', 'gpt-6.1-sol'], true)) {
                array_unshift($levels, 'none');
            }
            foreach ($levels as $level) {
                $choices[$level] = ['reasoning' => ['effort' => $level]];
            }
            $source = 'https://developers.openai.com/api/docs/models/'.$model;
        } elseif ($provider === 'anthropic' && in_array($model, ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-fable-5-1'], true)) {
            foreach (['low', 'medium', 'high', 'xhigh', 'max'] as $level) {
                $choices['adaptive_'.$level] = ['thinking' => ['type' => 'adaptive', 'display' => 'omitted'], 'output_config' => ['effort' => $level]];
                if (in_array($level, ['low', 'medium', 'high'], true)) {
                    if ($model === 'claude-sonnet-5-5') {
                        $choices['between_tools_'.$level] = ['thinking' => ['type' => 'between_tools'], 'output_config' => ['effort' => $level]];
                    } elseif ($model === 'claude-haiku-5-5') {
                        $choices['disabled_'.$level] = ['thinking' => ['type' => 'disabled'], 'output_config' => ['effort' => $level]];
                    }
                }
            }
            $source = 'https://platform.claude.com/docs/en/build-with-claude/thinking';
        } elseif ($provider === 'gemini') {
            $levels = match ($model) {
                'gemini-3.8-flash', 'gemini-4-argon' => ['low', 'medium', 'high'],
                'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3-flash-preview' => ['minimal', 'low', 'medium', 'high'],
                default => [],
            };
            foreach ($levels as $level) {
                $choices[$level] = ['thinkingConfig' => ['thinkingLevel' => $level]];
            }
            if ($model === 'gemini-2.5-flash') {
                foreach (['dynamic' => -1, 'off' => 0, 'budget_1024' => 1024] as $name => $budget) {
                    $choices[$name] = ['thinkingConfig' => ['thinkingBudget' => $budget]];
                }
            }
            $source = 'https://ai.google.dev/gemini-api/docs/generate-content/thinking';
        } elseif ($provider === 'xai' && in_array($model, ['grok-4.7', 'grok-4.6', 'grok-4.5'], true)) {
            foreach ($model === 'grok-4.5' ? ['low', 'medium', 'high'] : ['low', 'medium', 'high', 'xhigh'] as $level) {
                $choices[$level] = ['reasoning' => ['effort' => $level]];
            }
            $source = 'https://docs.x.ai/developers/model-capabilities/text/reasoning';
        }

        return ['version' => self::VERSION, 'provider' => $provider, 'model' => $model, 'protocol' => $protocol, 'choices' => $choices, 'source' => $source];
    }

    /** @return array<string,mixed> */
    public static function resolve(string $provider, string $model, string $selection = 'default'): array
    {
        $c = self::capability($provider, $model);
        abort_unless(array_key_exists($selection, $c['choices']), 422, 'reasoning_setting_not_supported');

        return ['registry_version' => self::VERSION, 'provider' => $provider, 'model' => $model, 'protocol' => $c['protocol'], 'selection' => $selection, 'parameters' => $c['choices'][$selection]];
    }

    /** @param array<string,mixed> $effective */
    public static function assertOutput(array $effective, int $output): void
    {
        $budget = $effective['parameters']['thinkingConfig']['thinkingBudget'] ?? -1;
        abort_if($budget > 0 && $budget + 64 > $output, 422, 'reasoning_budget_exceeds_output');
    }

    /** @return array<string,string> */
    public function preferences(string $w, string $project): array
    {
        $this->scope->get('ai_projects', $w, $project);

        return $this->scope->table('ai_reasoning_preferences', $w)->where('project_id', $project)->where('created_by', app(TenantContext::class)->userId())->get()->mapWithKeys(fn ($r) => [$r->provider.':'.$r->model => $r->selection])->all();
    }

    public function save(string $w, string $project, string $provider, string $model, string $selection): void
    {
        $configured = app(Credentials::class)->model($w, $model, $provider);
        self::assertOutput(self::resolve($provider, $model, $selection), $configured['max_output_tokens']);
        self::resolve($provider, $model, $selection);
        // Project lock serializes the user's concurrent upserts without losing other model preferences.
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $q = $this->scope->table('ai_reasoning_preferences', $w)->where('project_id', $project)->where('created_by', app(TenantContext::class)->userId())->where('provider', $provider)->where('model', $model);
        if ($q->exists()) {
            $q->update(['selection' => $selection, 'updated_at' => now()]);
        } else {
            $this->scope->insert('ai_reasoning_preferences', $w, ['project_id' => $project, 'created_by' => app(TenantContext::class)->userId(), 'provider' => $provider, 'model' => $model, 'selection' => $selection]);
        }
    }
}
