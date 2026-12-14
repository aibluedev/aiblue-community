<?php

namespace App\Contracts;

final readonly class VerifiedHostedAssignment
{
    public function __construct(
        public string $installation,
        public string $tenant,
        public string $plan,
        public string $revision,
        public string $period,
        public int $startsAt,
        public int $endsAt,
    ) {}
}
