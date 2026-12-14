<?php

namespace App\Contracts;

/** Optional installation-hosted funding. Settlement uses the frozen wallet without this resolver. */
interface HostedAllowanceFunding
{
    /** @return array{tenant:string,period:string,beneficiary:int,provider:string,fingerprint:string}|null */
    public function freeze(string $workspace, int $principal, string $provider): ?array;

    /**
     * Null is only valid for an unassigned tenant.
     *
     * @param  array<string, mixed>|null  $frozen
     */
    public function assertActive(string $workspace, int $principal, ?array $frozen): void;
}
