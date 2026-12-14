<?php

namespace App\Contracts;

final readonly class VerifiedHostedProPeriod
{
    public function __construct(
        public string $installation,
        public string $tenant,
        public int $startsAt,
        public int $endsAt,
    ) {}

    public function key(): string
    {
        return hash('sha256', json_encode([$this->installation, $this->tenant, $this->startsAt, $this->endsAt], JSON_THROW_ON_ERROR));
    }
}
