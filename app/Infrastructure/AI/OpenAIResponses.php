<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\Provider;
use Closure;

final class OpenAIResponses implements Provider
{
    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        return app(ResponsesProtocol::class)->execute('openai', $key, $request, $emit, $cancelled);
    }
}
