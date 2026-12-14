<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\Provider;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

final class ProviderRouter implements Provider
{
    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        $provider = $request['provider'] ?? 'openai';
        foreach ($request['turns'] ?? [] as $turn) {
            if (($turn['provider'] ?? 'openai') !== $provider) {
                throw new RuntimeException('cross_provider_continuation_denied');
            }
        }
        $adapter = match ($provider) {
            'openai' => app(OpenAIResponses::class), 'anthropic' => app(AnthropicMessages::class), 'gemini' => app(GeminiContent::class), 'xai' => app(XAIResponses::class), default => throw new RuntimeException('provider_not_supported')
        };

        try {
            if ($cancelled()) {
                return ['outcome' => 'rejected', 'code' => 'cancelled_before_provider'];
            }

            return $adapter->execute($key, $request, $emit, $cancelled);
        } catch (ConnectionException) {
            return ['outcome' => 'uncertain', 'code' => $provider.'_transport_failed'];
        }
    }
}
