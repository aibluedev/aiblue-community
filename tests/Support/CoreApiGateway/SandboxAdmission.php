<?php

namespace Tests\Support\CoreApiGateway;

interface SandboxAdmission
{
    /** @return array{plan:string,period?:string,revision?:string}|null */
    public function activeEntitlement(string $tenant): ?array;

    public function assertRouteFunding(array $grant, array $entitlement, string $provider): void;

    /** Validate the frozen funding and supply server-only admission audit fields. */
    public function auditFunding(array $funding, array $grant, array $entitlement): array;
}
