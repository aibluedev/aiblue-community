<?php

namespace App\Contracts;

/** Optional subscription projection. Never grants membership, credits or product rights. */
interface CustomerSubscriptionAccess
{
    /** @return array<string,bool>|null Null leaves all free/manual Community policy intact. */
    public function capabilities(int $user, string $workspace): ?array;
}
