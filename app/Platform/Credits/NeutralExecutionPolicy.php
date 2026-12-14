<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerExecutionPolicy;

/** Clean Community is neutral only for absent policy; assigned missing code fails visibly. */
final class NeutralExecutionPolicy implements CustomerExecutionPolicy
{
    /**
     * @return array<string, mixed>|null
     */
    public function freeze(string $workspace, int $user): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>|null  $frozen
     */
    public function assertCanExecute(string $workspace, int $user, ?array $frozen): void
    {
        abort_unless($frozen === null, 503, 'customer_execution_policy_unavailable');
    }

    /**
     * @param  array<string, mixed>|null  $frozen
     */
    public function reserve(string $workspace, int $user, string $attemptKey, ?array $frozen): void
    {
        $this->assertCanExecute($workspace, $user, $frozen);
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>|null  $frozen
     */
    public function outcome(string $workspace, int $user, string $attemptKey, ?array $frozen, array $evidence): void
    {
        $this->assertCanExecute($workspace, $user, $frozen);
    }
}
