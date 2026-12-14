<?php

namespace App\Contracts;

/** Trusted server-only value; never serialize into props, responses, jobs or diagnostics. */
final readonly class ConnectorCredentials implements \JsonSerializable
{
    public function __construct(
        #[\SensitiveParameter] public string $accessToken,
        #[\SensitiveParameter] public ?string $refreshToken,
        public int $expiresAt,
        public string $scope,
    ) {
        if (strlen($accessToken) < 10 || strlen($accessToken) > 4096 || ($refreshToken !== null && (strlen($refreshToken) < 10 || strlen($refreshToken) > 4096)) || $expiresAt <= 0 || strlen($scope) > 2000) {
            throw new \InvalidArgumentException('connector_credentials_invalid');
        }
    }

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
