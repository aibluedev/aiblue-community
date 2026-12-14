<?php

namespace Tests\Support\CoreApiGateway;

use App\Contracts\HostedAllowanceFunding;
use App\Contracts\HostedAssignmentAccess;

/** Private adapter for the Billing candidate's paid-period projection. */
final class SandboxPaidPeriodAccess implements SandboxAdmission
{
    public function __construct(private HostedAssignmentAccess $assignments, private HostedAllowanceFunding $allowance) {}

    public function activeEntitlement(string $tenant): ?array
    {
        $assignment = $this->assignments->activeAssignmentForTenant($tenant);

        return $assignment === null ? null : ['plan' => $assignment->plan, 'period' => $assignment->period, 'revision' => $assignment->revision];
    }

    public function assertRouteFunding(array $grant, array $entitlement, string $provider): void
    {
        $funding = $this->allowance->freeze($grant['workspace'], $grant['user'], $provider);
        abort_unless($funding !== null && $funding['tenant'] === $grant['tenant']
            && $funding['period'] === $entitlement['period'], 422, 'funding_scope_mismatch');
    }

    public function auditFunding(array $funding, array $grant, array $entitlement): array
    {
        $period = $this->assignments->activeAssignmentForTenant($grant['tenant']);
        $hosted = $funding['hosted_allowance'] ?? null;
        abort_unless($period !== null && $period->plan === $entitlement['plan']
            && $period->period === $entitlement['period'] && $period->revision === $entitlement['revision'] && $hosted !== null
            && $hosted['tenant'] === $grant['tenant'] && $hosted['period'] === $period->period
            && $funding['account_id'] === $period->period
            && $funding['debit_enabled'] && ! $funding['subsidized_free']
            && $funding['policy']['kind'] === 'licensed_hosted'
            && $funding['policy']['id'] === $grant['pricing_policy']
            && ($funding['rate']['synthetic'] ?? false), 422, 'funding_scope_mismatch');

        return [
            'tenant' => $grant['tenant'],
            'project' => $grant['project'],
            'plan_revision' => $period->revision,
            'paid_period' => $period->period,
            'funding_account' => $funding['account_id'],
            'funding_scope' => 'hosted_paid_period_allowance',
            'rate_card' => ['id' => $funding['rate']['id'], 'version' => $funding['rate']['version']],
        ];
    }
}
