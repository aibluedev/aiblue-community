<?php

namespace App\Contracts;

/** Customer workspace credits; never an aiBlue product purchase or manual entitlement. */
interface CustomerCreditPurchases
{
    /** Current payment-review actor only; no balance, grant, new purchase or access change. */
    public function authorizePaymentReview(string $workspace): void;

    /**
     * @return array<string, mixed>|null
     */
    public function terms(string $workspace, int $user): ?array;

    /**
     * Explicit purchase confirmation only; freezes an opaque funding account, never grants credits.
     *
     * @return array<string, mixed>
     */
    public function prepare(string $workspace, int $user): array;

    /** Existing frozen wallet only; transaction required. Own buyer or current authorized operator. */
    public function lockFunding(string $workspace, int $user, string $account): void;

    /**
     * @return array<string, mixed>
     */
    public function summary(string $workspace, int $user): array;

    /**
     * Host invokes its trusted canonical verifier; caller cannot supply payment evidence.
     *
     * @return array<string, mixed>
     */
    public function grant(string $workspace, int $user, string $purchase): array;
}
