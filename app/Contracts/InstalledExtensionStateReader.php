<?php

namespace App\Contracts;

use App\Platform\Modules\InstalledState\InstalledStateScope;

/** Trusted module-owned code; returns digests, never configuration or entitlement contents. */
interface InstalledExtensionStateReader
{
    public function moduleId(): string;

    /**
     * Called exclusively inside the scope authority's authenticated read-only snapshot.
     * Absence within an enumerated scope must have an explicit deterministic digest.
     * A read/authorization failure must throw; it must never be hashed as an empty scope.
     *
     * @return array{configuration_sha256:string,rights_sha256:string}
     */
    public function read(InstalledStateScope $scope): array;
}
