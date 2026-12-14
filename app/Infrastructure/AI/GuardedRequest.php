<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\DispatchClaims;
use App\Platform\AI\DispatchRefused;
use GuzzleHttp\Utils;
use Illuminate\Http\Client\PendingRequest;

/** Construct the transport handler, never a per-request Guzzle handler option. */
class GuardedRequest
{
    public function terminal(): callable
    {
        return Utils::chooseHandler();
    }

    /** @param array<string,mixed> $request
     * @param array<string,mixed> $body */
    public function attach(PendingRequest $client, string $provider, array $request, array $body, string $purpose = 'generation'): PendingRequest
    {
        if (! config('ai.serialized_request_guard') && ! isset($request['dispatch_context'])) {
            return $client;
        }
        $d = $request['dispatch_context'] ?? null;
        if (! is_array($d) || $d['purpose'] !== $purpose) {
            throw new DispatchRefused;
        }
        $guard = new SerializedRequestGuard($provider, $request, $body, $d['identity'], $d['package'], fn () => null, function ($identity, $metadata) use ($d) {
            try {
                return app(DispatchClaims::class)->claim($d, $metadata);
            } catch (\Throwable) {
                throw new DispatchRefused;
            }
        }, $purpose);

        return $client->setHandler($guard->handler($this->terminal()))->withOptions(['allow_redirects' => false]);
    }
}
