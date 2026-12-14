<?php

namespace App\Platform\Connectors;

use App\Contracts\OfficialConnectorCatalog;

final class UnavailableOfficialConnectorCatalog implements OfficialConnectorCatalog
{
    public function entries(string $workspace, string $project): array
    {
        return [];
    }
}
