<?php

namespace App\Contracts;

/** Metadata from fixed precompiled official code. Empty in clean Community. */
interface OfficialConnectorCatalog
{
    /** @return list<array<string,mixed>> */
    public function entries(string $workspace, string $project): array;
}
