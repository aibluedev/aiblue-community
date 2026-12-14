<?php

namespace App\Providers;

use App\Platform\Modules\InstalledPackages;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class InstalledPackagesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Read the host descriptor's process environment even when the canonical
        // image contains a cached Laravel configuration from an earlier boot.
        $registry = getenv('AIBLUE_PACKAGE_REGISTRY');
        $digest = getenv('AIBLUE_PACKAGE_REGISTRY_SHA256');
        if ($registry === false && $digest === false) {
            return;
        }
        if ($registry !== '/opt/aiblue/official-packages.registry.json' || ! is_string($digest)) {
            throw new RuntimeException('package_registry_configuration_invalid');
        }
        $loader = ClassLoader::getRegisteredLoaders()[realpath(base_path('vendor'))] ?? null;
        if (! $loader instanceof ClassLoader) {
            throw new RuntimeException('package_application_autoloader_required');
        }
        $packages = new InstalledPackages;
        $packages->register($this->app, $loader, $registry, $digest, '/opt/aiblue/official-packages');
        $this->app->instance(InstalledPackages::class, $packages);
    }
}
