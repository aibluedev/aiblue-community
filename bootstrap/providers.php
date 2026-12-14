<?php

use App\Providers\AppServiceProvider;
use App\Providers\ConnectorsServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\InstalledPackagesServiceProvider;
use App\Providers\InstalledStateServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    ConnectorsServiceProvider::class,
    InstalledPackagesServiceProvider::class,
    InstalledStateServiceProvider::class,
];
