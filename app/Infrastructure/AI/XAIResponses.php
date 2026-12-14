<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\Provider;
use Closure;

/** Official REST Responses compatibility; fixed endpoint, no implicit X Search or other tools. */
final class XAIResponses implements Provider
{
    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        return app(ResponsesProtocol::class)->execute('xai', $key, $request, $emit, $cancelled);
    }
}
