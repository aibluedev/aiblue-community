<?php

namespace Tests\Support\CoreApiGateway;

use App\Contracts\CustomerExecutionPolicy;
use App\Platform\Tenancy\TenantContext;

/** Fixture projection of Main's planned hosted access contract. No payment or credit logic. */
final class SandboxAccess implements CustomerExecutionPolicy, SandboxAdmission
{
    public function activePlanForTenant(string $tenant): ?string
    {
        return $tenant === config('core_api_sandbox.grant.tenant') ? config('core_api_sandbox.active_plan') : null;
    }

    public function activeEntitlement(string $tenant): ?array
    {
        $plan = $this->activePlanForTenant($tenant);

        return $plan === null ? null : ['plan' => $plan];
    }

    public function assertRouteFunding(array $grant, array $entitlement, string $provider): void {}

    public function auditFunding(array $funding, array $grant, array $entitlement): array
    {
        abort_unless($funding['debit_enabled'] && $funding['account_id'] === $grant['account']
            && $funding['policy']['id'] === $grant['pricing_policy']
            && $funding['policy']['kind'] === 'custom_hosted'
            && $funding['policy']['account_scope'] === 'workspace'
            && ! $funding['subsidized_free'], 422, 'funding_scope_mismatch');

        return ['funding_scope' => 'hosted_workspace_allowance'];
    }

    public function freeze(string $workspace, int $user): ?array
    {
        $tenant = app(TenantContext::class)->tenantId();

        return [
            'tenant' => $tenant,
            'workspace' => $workspace,
            'user' => $user,
            'plan' => $this->activePlanForTenant($tenant),
            'project' => config('core_api_sandbox.grant.project'),
            'credential_digest' => config('core_api_sandbox.grant.digest'),
            'policy_version' => config('core_api_sandbox.grant.policy_version'),
        ];
    }

    public function assertCanExecute(string $workspace, int $user, ?array $frozen): void
    {
        $frozen ??= [];
        $live = $this->freeze($workspace, $user);
        ksort($frozen);
        ksort($live);
        abort_unless($frozen === $live
            && ($frozen['plan'] ?? null) === 'hosted.standard'
            && $workspace === config('core_api_sandbox.grant.workspace')
            && $user === config('core_api_sandbox.grant.user')
            && config('core_api_sandbox.credential_active') === true, 403, 'hosted_access_revoked');
    }

    public function reserve(string $workspace, int $user, string $attemptKey, ?array $frozen): void
    {
        $this->assertCanExecute($workspace, $user, $frozen);
    }

    public function outcome(string $workspace, int $user, string $attemptKey, ?array $frozen, array $evidence): void {}
}
