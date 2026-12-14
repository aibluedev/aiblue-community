<?php

namespace App\Events;

/** A scoped child worker returned. Consumers must reread and authorize durable state. */
final readonly class ScopedRunProcessed
{
    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $run) {}
}
