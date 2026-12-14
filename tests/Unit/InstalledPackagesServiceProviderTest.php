<?php

namespace Tests\Unit;

use App\Providers\InstalledPackagesServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class InstalledPackagesServiceProviderTest extends TestCase
{
    public function test_clean_image_and_invalid_host_environment_with_cached_config(): void
    {
        $previous = Container::getInstance();
        $registry = getenv('AIBLUE_PACKAGE_REGISTRY');
        $digest = getenv('AIBLUE_PACKAGE_REGISTRY_SHA256');
        $app = new Application;
        // An old cached configuration cannot suppress the descriptor environment.
        $app->instance('config', new Repository(['independent_packages' => ['registry' => null, 'sha256' => null]]));
        try {
            putenv('AIBLUE_PACKAGE_REGISTRY');
            putenv('AIBLUE_PACKAGE_REGISTRY_SHA256');
            $loaded = $app->getLoadedProviders();
            (new InstalledPackagesServiceProvider($app))->register();
            $this->assertSame($loaded, $app->getLoadedProviders());
            putenv('AIBLUE_PACKAGE_REGISTRY=/unverified/package-registry.json');
            putenv('AIBLUE_PACKAGE_REGISTRY_SHA256='.str_repeat('a', 64));
            $this->expectExceptionMessage('package_registry_configuration_invalid');
            (new InstalledPackagesServiceProvider($app))->register();
        } finally {
            putenv($registry === false ? 'AIBLUE_PACKAGE_REGISTRY' : 'AIBLUE_PACKAGE_REGISTRY='.$registry);
            putenv($digest === false ? 'AIBLUE_PACKAGE_REGISTRY_SHA256' : 'AIBLUE_PACKAGE_REGISTRY_SHA256='.$digest);
            Container::setInstance($previous);
        }
    }
}
