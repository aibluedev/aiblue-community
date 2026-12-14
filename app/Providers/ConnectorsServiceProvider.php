<?php

namespace App\Providers;

use App\Contracts\CustomerCalendarConnection;
use App\Contracts\OfficialConnectorCatalog;
use App\Contracts\ProjectConnectorHost;
use App\Platform\Connectors\ProjectConnectorCustody;
use App\Platform\Connectors\Transport;
use App\Platform\Connectors\UnavailableOfficialConnectorCatalog;
use Illuminate\Support\ServiceProvider;

final class ConnectorsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Transport::class);
        $this->app->scoped(ProjectConnectorHost::class, ProjectConnectorCustody::class);
        $this->app->bind(CustomerCalendarConnection::class, ProjectConnectorCustody::class);
        $this->app->bind(OfficialConnectorCatalog::class, UnavailableOfficialConnectorCatalog::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/connectors.php'));
    }
}
