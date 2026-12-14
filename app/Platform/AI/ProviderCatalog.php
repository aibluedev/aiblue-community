<?php

namespace App\Platform\AI;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Public official protocol/capability references; private package contents never belong here. */
final class ProviderCatalog
{
    public const PROVIDERS = ['openai', 'anthropic', 'gemini', 'xai'];

    public static function validate(string $provider): void
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 422, 'provider_not_supported');
    }

    public static function client(string $provider, string $key): PendingRequest
    {
        self::validate($provider);
        $client = Http::connectTimeout(5)->timeout(15);

        return match ($provider) {
            'openai', 'xai' => $client->withToken($key),
            'anthropic' => $client->withHeaders(['x-api-key' => $key, 'anthropic-version' => config('ai.anthropic_version')]),
            'gemini' => $client->withHeaders(['x-goog-api-key' => $key, 'x-goog-api-client' => 'aiblue-platform/0.1.0-local']),
            default => throw new \InvalidArgumentException('provider_not_supported'),
        };
    }

    /** @return array<string, array<string, mixed>> */
    public static function reviewed(string $provider): array
    {
        self::validate($provider);
        if ($provider === 'openai') {
            return array_column(OfficialModels::available(OfficialModels::IDS), null, 'id');
        }
        if ($provider === 'xai') {
            $reviewed = [];
            foreach (['grok-4.7', 'grok-4.6', 'grok-4.5'] as $id) {
                $reviewed[$id] = ['id' => $id, 'tools' => true, 'web_search' => $id === 'grok-4.7', 'context_tokens' => 16000, 'max_output_tokens' => 2048, 'documented_context_tokens' => 500000, 'documentation' => 'https://docs.x.ai/developers/models/'.$id, 'lifecycle' => 'stable', 'capability_gap' => $id === 'grok-4.7' ? null : 'native_search_not_reviewed_for_this_exact_model'];
            }

            return $reviewed;
        }
        $ids = $provider === 'anthropic'
            ? ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-fable-5-1']
            : ['gemini-3.8-flash', 'gemini-4-argon', 'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.1-pro-preview', 'gemini-3-flash-preview', 'gemini-2.5-flash'];
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = ['id' => $id, 'tools' => true, 'web_search' => true, 'context_tokens' => 16000, 'max_output_tokens' => 2048, 'documented_context_tokens' => $provider === 'anthropic' ? 1_000_000 : 1_048_576, 'documentation' => $provider === 'anthropic' ? 'https://platform.claude.com/docs/en/models/overview' : 'https://ai.google.dev/gemini-api/docs/models/'.$id, 'lifecycle' => str_contains($id, 'preview') ? 'preview' : ($id === 'gemini-2.5-flash' ? 'existing-account-access-only' : 'stable'), 'capability_gap' => $provider === 'gemini' ? 'native_search_and_function_tools_not_combined_by_this_adapter' : null];
        }

        return $result;
    }

    /** Discovery is read-only, bounded and never follows a provider-supplied URL.
     * @return array{ids: list<string>, details: array<string, array<string, mixed>>}
     */
    public static function discover(string $provider, string $key): array
    {
        $ids = [];
        $details = [];
        $cursor = null;
        for ($page = 0; $page < 10; $page++) {
            $client = self::client($provider, $key)->withoutRedirecting();
            $response = match ($provider) {
                'openai' => $client->get('https://api.openai.com/v1/models'),
                'xai' => $client->get('https://api.x.ai/v1/models'),
                'anthropic' => $client->get('https://api.anthropic.com/v1/models', array_filter(['limit' => 100, 'after_id' => $cursor])),
                'gemini' => $client->get('https://generativelanguage.googleapis.com/v1beta/models', array_filter(['pageSize' => 100, 'pageToken' => $cursor])),
                default => throw new \InvalidArgumentException('provider_not_supported'),
            };
            if (! $response->successful()) {
                throw ProviderFailure::fromResponse($provider, $response);
            }
            abort_if(strlen($response->body()) > 2097152, 422, 'provider_discovery_response_limit');
            $models = $response->json($provider === 'gemini' ? 'models' : 'data', []);
            abort_unless(is_array($models) && count($models) <= 1000, 422, 'provider_discovery_model_limit');
            foreach ($models as $model) {
                abort_if(count($ids) >= 1000, 422, 'provider_discovery_model_limit');
                $id = $provider === 'gemini' ? preg_replace('~\Amodels/~', '', $model['name'] ?? '') : ($model['id'] ?? '');
                if (! is_string($id) || ! preg_match('/\A[A-Za-z0-9._:-]{1,100}\z/', $id)) {
                    continue;
                }
                if ($provider === 'gemini' && ! in_array('generateContent', $model['supportedGenerationMethods'] ?? [], true)) {
                    continue;
                }
                $ids[] = $id;
                $details[$id] = ['context_limit' => $model['max_input_tokens'] ?? $model['inputTokenLimit'] ?? null, 'output_limit' => $model['max_tokens'] ?? $model['outputTokenLimit'] ?? null, 'web_search_supported' => $model['capabilities']['server_tools']['web_search']['supported'] ?? null];
            }
            $next = match ($provider) {
                'openai', 'xai' => null, 'anthropic' => $response->json('has_more') ? $response->json('last_id') : null, default => $response->json('nextPageToken')
            };
            // A claimed continuation must advance. Never publish a partial catalog as current
            // when an upstream cursor is missing, malformed or repeats the previous page.
            $continues = $provider === 'anthropic' ? (bool) $response->json('has_more') : ($next !== null && $next !== '');
            if (! $continues) {
                break;
            }
            abort_unless(is_string($next) && $next !== '' && $next !== $cursor, 422, 'provider_discovery_cursor_invalid');
            $cursor = $next;
            abort_if($page === 9, 422, 'provider_discovery_page_limit');
        }

        return ['ids' => array_values(array_unique($ids)), 'details' => $details];
    }
}
