<?php

namespace App\Platform\AI;

use App\Infrastructure\AI\AnthropicMessages;
use App\Infrastructure\AI\GeminiContent;
use App\Infrastructure\AI\GuardedRequest;
use App\Infrastructure\AI\ResponsesProtocol;
use App\Infrastructure\AI\WireContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Non-generative admission. No request/credential contents are logged or returned. */
final class InputAdmission
{
    public static function eligible(string $provider, string $model, bool $web): bool
    {
        if ($web) {
            return false;
        }
        if ($provider === 'openai') {
            return isset(ProviderCatalog::reviewed('openai')[$model]);
        }

        return (bool) config('ai.native_input_counting.'.$provider, false) && match ($provider) {
            'anthropic' => $model === 'claude-haiku-5-5',
            'gemini' => $model === 'gemini-3.8-flash',
            default => false,
        };
    }

    /** @param array<string,mixed> $request
     * @return array<string,mixed> */
    public function count(string $key, array $request): array
    {
        $provider = $request['provider'];
        abort_unless(DB::transactionLevel() === 0 && self::eligible($provider, $request['model'], $request['web_search']), 422, 'input_count_unavailable');
        $generation = match ($provider) {
            'anthropic' => app(AnthropicMessages::class)->payload($request),
            'gemini' => app(GeminiContent::class)->payload($request),
            default => app(ResponsesProtocol::class)->payload('openai', $request),
        };
        // Check governing context and initial evidence before even a count transmission.
        WireContext::attest($provider, $request, $generation, function (): void {});
        $body = $generation;
        if ($provider === 'anthropic') {
            unset($body['max_tokens'], $body['stream']);
        } elseif ($provider === 'gemini') {
            $body = ['generateContentRequest' => ['model' => 'models/'.$request['model'], ...$generation]];
        } else {
            // Generation-only controls; native search remains on v2.
            foreach (['max_output_tokens', 'stream', 'store', 'max_tool_calls', 'include'] as $field) {
                unset($body[$field]);
            }
        }
        $endpoint = match ($provider) {
            'anthropic' => 'https://api.anthropic.com/v1/messages/count_tokens',
            'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($request['model']).':countTokens',
            default => 'https://api.openai.com/v1/responses/input_tokens',
        };
        try {
            $client = $provider === 'openai' ? Http::withToken($key) : ProviderCatalog::client($provider, $key);
            $client = app(GuardedRequest::class)->attach($client, $provider, $request, $body, 'count');
            $response = $client->acceptJson()->connectTimeout(5)->timeout(30)->withOptions(['allow_redirects' => false])->post($endpoint, $body);
        } catch (ConnectionException) {
            if (isset($request['dispatch_context'])) {
                app(DispatchClaims::class)->countOutcome($request['dispatch_context'], null, null);
            }
            abort(422, 'input_count_unavailable');
        }
        if (isset($request['dispatch_context'])) {
            $observed = $response->json($provider === 'gemini' ? 'totalTokens' : 'input_tokens');
            app(DispatchClaims::class)->countOutcome($request['dispatch_context'], $response->status(), is_int($observed) ? $observed : null);
        }
        abort_unless($response->successful(), 422, 'input_count_unavailable');
        $count = $response->json($provider === 'gemini' ? 'totalTokens' : 'input_tokens');
        abort_unless(($provider !== 'openai' || $response->json('object') === 'response.input_tokens') && is_int($count) && $count > 0 && $count <= 2000000, 422, 'input_count_unavailable');

        if (($ceiling = config('ai.isolated_benchmark_input_ceiling')) !== null) {
            abort_unless(app()->runningInConsole() && app()->environment(['testing', 'staging']) && is_numeric($ceiling) && (int) $ceiling > 0 && $count <= (int) $ceiling, 422, 'benchmark_input_ceiling_exceeded');
        }

        return ['basis' => match ($provider) {
            'anthropic' => 'anthropic_messages_count_tokens_estimate',
            'gemini' => 'gemini_generate_content_count_tokens',
            default => 'openai_input_tokens_endpoint',
        }, 'provider' => $provider, 'input_tokens' => $count, 'output_cap' => $request['output_limit'], 'required_units' => $count + $request['output_limit'], 'wire_input_sha256' => hash('sha256', Scope::json($body)), 'generation_payload_sha256' => hash('sha256', Scope::json($generation)), 'model' => $request['model'], 'count_reduces_reservation' => $provider === 'openai', 'measured_billed_usage' => false];
    }
}
