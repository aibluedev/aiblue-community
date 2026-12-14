<?php

namespace App\Contracts;

/** Trusted server-only fenced credential snapshot. Never a response/queue payload. */
final readonly class ConnectorLease implements \JsonSerializable
{
    public function __construct(#[\SensitiveParameter] public ConnectorCredentials $credentials, public string $generation, public string $revision) {}

    public function jsonSerialize(): mixed
    {
        throw new \LogicException('connector_credentials_server_only');
    }

    public function __debugInfo(): array
    {
        return ['redacted' => true];
    }

    public function __serialize(): array
    {
        throw new \LogicException('connector_credentials_server_only');
    }
}
