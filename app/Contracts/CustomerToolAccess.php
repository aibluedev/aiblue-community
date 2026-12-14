<?php

namespace App\Contracts;

/** Live plan authorization for end-user operations of an installed product. */
interface CustomerToolAccess
{
    public function allowed(string $tool, string $workspace, ?string $project = null): bool;

    public function assertAllowed(string $tool, string $workspace, ?string $project = null): void;
}
