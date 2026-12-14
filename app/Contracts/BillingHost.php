<?php

namespace App\Contracts;

/** Version 1 host boundary for trusted, precompiled operator Billing. */
interface BillingHost
{
    public function authorize(string $workspace, bool $administrator = false): void;

    /** @return array{id:int,email:string} Live authorized member, never inferred from payment. */
    public function customer(string $workspace, int $user): array;

    /** @return list<array<string,mixed>> Authorized existing customer plans. */
    public function catalog(string $workspace): array;

    /** @return array<string,mixed> Existing customer plan, not an aiBlue product license. */
    public function plan(string $workspace, ?string $id): array;
}
