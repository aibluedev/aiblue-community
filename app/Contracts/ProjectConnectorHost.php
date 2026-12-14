<?php

namespace App\Contracts;

use Closure;

/** Public host boundary. Provider packages never read host account/state tables. */
interface ProjectConnectorHost
{
    /** @return array{state:string,verifier:string} Server-only OAuth inputs. */
    public function begin(string $workspace, string $project, string $provider, string $session, string $intent = 'read'): array;

    /** @return array{verifier:string,intent:string,claim:string} Consumed durably before any exchange. */
    public function consume(string $workspace, string $project, string $provider, string $session, string $state): array;

    public function connect(string $workspace, string $project, string $provider, ConnectorCredentials $credentials, string $claim): void;

    /** @return array<string,mixed>|null Safe account projection, no credential material. */
    public function account(string $workspace, string $project, string $provider): ?array;

    /** @param list<array<string,string>> $selection */
    public function select(string $workspace, string $project, string $provider, array $selection, string $generation): void;

    /** Manager-only credential use; not a member retrieval or provider-access grant.
     * @param Closure(ConnectorCredentials):ConnectorCredentials $renew Server-side only. */
    public function credentials(string $workspace, string $project, string $provider, Closure $renew, ?string $generation = null): ConnectorLease;

    public function invalidate(string $workspace, string $project, string $provider, string $generation, string $revision): void;

    public function disconnect(string $workspace, string $project, string $provider): void;
}
