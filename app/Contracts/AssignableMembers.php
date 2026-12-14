<?php

namespace App\Contracts;

use App\Platform\Tenancy\WorkspaceViews;
use Illuminate\Container\Attributes\Bind;

/** Eligible platform accounts, scoped to the current actor and context. Never grants access. */
#[Bind(WorkspaceViews::class)]
interface AssignableMembers
{
    /** @return list<array{id:int,name:string}> */
    public function members(string $workspace, ?string $project = null): array;

    public function assertEligible(string $workspace, int $user, ?string $project = null): void;
}
