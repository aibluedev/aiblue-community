<?php

namespace App\Contracts;

/** Host-only lineage for an optional hosted API execution. */
interface HostedGatewayPolicy
{
    public function requiresGrant(string $workspace, string $provider): bool;

    public function assertWorkspaceCredentialMutable(string $workspace, string $provider): void;

    public function assertManagedWrite(string $workspace, string $provider, string $credentialDigest): void;

    /**
     * @param  array<string, mixed>  $pricing
     * @param  array<string, mixed>  $reservation
     * @return array<string,mixed> Nonsecret immutable execution lineage
     */
    public function freeze(string $workspace, string $project, string $grant, string $provider, string $model, array $pricing, array $reservation, int $output): array;

    /**
     * Recheck the frozen grant, assignment and route before a provider attempt.
     *
     * @param  array<string, mixed>  $lineage
     */
    public function assertCurrent(string $workspace, string $project, array $lineage, int $step): void;
}
