<?php

namespace App\Infrastructure\AI;

use App\Platform\AI\DispatchRefused;
use App\Platform\AI\Scope;
use Closure;
use Psr\Http\Message\RequestInterface;

/** Terminal handler enabled by reviewed server configuration, never by a UI label. */
final class SerializedRequestGuard
{
    private bool $dispatched = false;

    /**
     * @param  array<string,mixed>  $request  Frozen effective request, not a new compilation.
     * @param  array<string,mixed>  $expected  Adapter payload pinned before installing middleware.
     * @param  array<string,mixed>  $identity
     * @param  Closure(string,array<string,mixed>):void  $emit  Metadata-only durable event sink.
     * @param  Closure(array<string,mixed>,array<string,mixed>):bool  $claim  Atomic durable dispatch claim supplied by the isolated runner.
     */
    public function __construct(
        private readonly string $provider,
        private readonly array $request,
        private readonly array $expected,
        private readonly array $identity,
        private readonly string $package,
        private readonly Closure $emit,
        private readonly Closure $claim,
        private readonly string $purpose = 'generation',
    ) {
        $this->require(array_diff(array_keys($identity), ['tenant_id', 'workspace_id', 'run_id', 'attempt_id', 'snapshot_sha256']) === []);
        foreach (['tenant_id', 'workspace_id', 'run_id', 'attempt_id'] as $key) {
            $this->require(is_string($identity[$key] ?? null) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $identity[$key]) === 1);
        }
        $this->require(is_string($identity['snapshot_sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $identity['snapshot_sha256']) === 1);
        $this->require(in_array($provider, ['openai', 'anthropic', 'gemini', 'xai'], true));
        $this->require(isset($request['execution_manifest']) && ($package !== '' || ! $request['execution_manifest']['core_included']));
        $this->attest($provider, $request, $expected);
        $this->verifyCore($expected);
    }

    /** Install as the terminal Guzzle handler, after request/serialization middleware. */
    public function handler(callable $transport): Closure
    {
        return function (RequestInterface $http, array $options) use ($transport) {
            $this->require(! $this->dispatched);
            $endpoint = match ($this->provider) {
                'openai' => 'https://api.openai.com/v1/responses',
                'xai' => 'https://api.x.ai/v1/responses',
                'anthropic' => 'https://api.anthropic.com/v1/messages',
                'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($this->expected['model'] ?? $this->request['model']).':streamGenerateContent?alt=sse',
                default => throw new DispatchRefused,
            };
            if ($this->purpose === 'count') {
                $endpoint = match ($this->provider) {
                    'openai' => 'https://api.openai.com/v1/responses/input_tokens',
                    'anthropic' => 'https://api.anthropic.com/v1/messages/count_tokens',
                    'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($this->request['model']).':countTokens',
                    default => throw new DispatchRefused,
                };
            }
            $this->require(in_array($this->purpose, ['generation', 'count'], true));
            $this->require($http->getMethod() === 'POST' && (string) $http->getUri() === $endpoint);
            $this->require(str_starts_with(strtolower($http->getHeaderLine('Content-Type')), 'application/json'));
            $this->require(in_array(strtolower($http->getHeaderLine('Content-Encoding')), ['', 'identity'], true));
            $stream = $http->getBody();
            $this->require($stream->isSeekable() && $stream->tell() === 0);
            $raw = $stream->getContents();
            $stream->rewind();
            try {
                // Preserve JSON object/array identity for the canonical integrity check.
                // Associative decoding turns {} in tool schemas into [], changing valid payloads.
                $typedBody = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
                $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new DispatchRefused;
            }
            $this->require(is_array($body));
            $canonical = hash('sha256', Scope::json($typedBody));
            $this->require(hash_equals(hash('sha256', Scope::json($this->expected)), $canonical));
            $this->attest($this->provider, $this->request, $body);
            $this->verifyCore($body);
            // This local flag is not durable idempotency; the runner MUST supply an atomic persisted claim.
            $metadata = [
                'purpose' => $this->purpose,
                ...$this->identity,
                'version' => 1,
                'provider' => $this->provider,
                'model' => $this->request['model'],
                'canonical_payload_sha256' => $canonical,
                'serialized_body_sha256' => hash('sha256', $raw),
                'serialized_body_bytes' => strlen($raw),
                'effective_sha256' => $this->request['execution_manifest']['effective_sha256'],
                'effective_bytes' => strlen($this->request['instructions']),
                'package_sha256' => hash('sha256', $this->package),
                'package_bytes' => strlen($this->package),
                'core_included' => $this->request['execution_manifest']['core_included'],
                'core_occurrences' => $this->request['execution_manifest']['core_occurrences'],
                'stage' => 'terminal_handler_before_transport_not_provider_acceptance',
            ];
            $this->require(($this->claim)($this->identity, $metadata) === true);
            $this->dispatched = true;
            ($this->emit)('runtime.http.attested', $metadata);

            return $transport($http, $options);
        };
    }

    /**
     * @param array<string,mixed> $body */
    private function verifyCore(array $body): void
    {
        $manifest = $this->request['execution_manifest'];
        $active = $manifest['core_included'];
        $this->require(is_bool($active) && $manifest['core_occurrences'] === (int) $active);
        $section = array_values(array_filter($manifest['sections'] ?? [], fn ($s) => $s['kind'] === 'core'))[0] ?? [];
        if ($active) {
            $this->require(($section['bytes'] ?? null) === strlen($this->package) && ($section['sha256'] ?? null) === hash('sha256', $this->package));
        }
        if ($this->package !== '') {
            $this->require(substr_count($this->request['instructions'], $this->package) === (int) $active);
            $this->require($this->occurrences($body) === (int) $active);
        }
    }

    /** @param array<string,mixed> $request
     * @param array<string,mixed> $body */
    private function attest(string $provider, array $request, array $body): void
    {
        if ($this->purpose === 'count' && $provider === 'gemini') {
            $body = $body['generateContentRequest'] ?? [];
        }
        try {
            WireContext::attest($provider, $request, $body, fn () => null);
        } catch (\Throwable) {
            throw new DispatchRefused;
        }
    }

    private function occurrences(mixed $value): int
    {
        if (is_string($value)) {
            return substr_count($value, $this->package);
        }

        return is_array($value) ? array_sum(array_map($this->occurrences(...), $value)) : 0;
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new DispatchRefused;
        }
    }
}
