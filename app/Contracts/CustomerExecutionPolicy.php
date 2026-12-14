<?php

namespace App\Contracts;

/** Optional customer allowance. Cannot replace runtime grants or financial reservations. */
interface CustomerExecutionPolicy
{
    /**
     * @return array<string, mixed>|null
     */
    public function freeze(string $workspace, int $user): ?array;

    /**
     * @param  array<string, mixed>|null  $frozen
     */
    public function assertCanExecute(string $workspace, int $user, ?array $frozen): void;

    /**
     * Same transaction/attempt key as the host credit reservation.
     *
     * @param  array<string, mixed>|null  $frozen
     */
    public function reserve(string $workspace, int $user, string $attemptKey, ?array $frozen): void;

    /**
     * Host-validated immutable receipt or proven-unsent evidence; never client input.
     *
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>|null  $frozen
     */
    public function outcome(string $workspace, int $user, string $attemptKey, ?array $frozen, array $evidence): void;
}
