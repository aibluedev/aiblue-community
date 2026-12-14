<?php

namespace Tests\Unit;

use App\Platform\Modules\InstalledPackages;
use Composer\Autoload\ClassLoader;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\InstalledPackageFixture;

final class InstalledPackagesTest extends TestCase
{
    private InstalledPackageFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new InstalledPackageFixture;
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
        parent::tearDown();
    }

    public function test_inactive_installed_package_registers_metadata_and_lazy_bindings_without_execution(): void
    {
        $previous = Container::getInstance();
        $app = new Application;
        $app->instance('config', new Repository(['official_modules' => ['compiled' => [], 'rights' => []]]));
        $loader = new ClassLoader;
        $loader->register();
        try {
            (new InstalledPackages)->register($app, $loader, $this->fixture->registry,
                $this->fixture->save(), $this->fixture->root);
            // Re-registering the exact authenticated maps remains supported.
            (new InstalledPackages)->register($app, $loader, $this->fixture->registry,
                $this->fixture->save(), $this->fixture->root);
            $this->assertSame('1.0.0', $app['config']->get('official_modules.compiled')['official.fixture']['version']);
            $this->assertSame([], $app['config']->get('official_modules.rights'));
            $this->assertFalse($this->fixture->record['extensions']['official.fixture']['active']);
            $this->assertFalse($app->resolved($this->fixture->service));
            $this->assertTrue($app->bound($this->fixture->service));
            $this->assertFalse(class_exists($this->fixture->service, false));
            $this->assertTrue(class_exists($this->fixture->service));
            $this->expectExceptionMessage('fixture_execution_requires_authorization');
            $app->make($this->fixture->service);
        } finally {
            $loader->unregister();
            Container::setInstance($previous);
        }
    }

    public function test_registration_must_match_the_exact_registry_plan(): void
    {
        $packages = new InstalledPackages;
        $digest = $this->fixture->save();
        $record = $packages->inspect($this->fixture->registry, $digest, $this->fixture->root,
            $this->fixture->record['plan_sha256']);
        $this->assertFalse($record['extensions']['official.fixture']->active);
        $this->expectExceptionMessage('package_registry_plan_differs');
        $packages->inspect($this->fixture->registry, $digest, $this->fixture->root, str_repeat('e', 64));
    }

    public function test_changed_bytes_fail_before_any_provider_is_loaded(): void
    {
        $path = $this->fixture->root.'/official.fixture/Provider.php';
        chmod($path, 0600);
        file_put_contents($path, '<?php throw new \\RuntimeException("must_not_execute");');
        chmod($path, 0444);
        try {
            (new InstalledPackages)->inspect($this->fixture->registry, $this->fixture->save(), $this->fixture->root);
            $this->fail('Changed provider accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('package_file_changed', $e->getMessage());
            $this->assertFalse(class_exists($this->fixture->provider, false));
        }
    }

    public function test_namespace_collision_is_rejected_before_loading(): void
    {
        $this->fixture->record['autoload']['App\\MaliciousReplacement'] = 'official.fixture/Service.php';
        $this->expectExceptionMessage('package_autoload_collision');
        (new InstalledPackages)->inspect($this->fixture->registry, $this->fixture->save(), $this->fixture->root);
    }

    public function test_unmapped_vendor_namespaces_are_rejected_for_psr4_psr0_and_classmap(): void
    {
        $original = $this->fixture->record['autoload'];
        $cases = [
            ['psr4', 'GuzzleHttp\\', 'gUzZlEhTtP\\NewUnmappedClass'],
            ['psr4', 'OtherVendor\\Nested\\', 'othervendor\\nested\\Unmapped'],
            ['psr0', 'LegacyVendor_', 'legacyvendor\\NewUnmappedClass'],
            ['psr0', 'LegacyNamespaced\\Nested_', 'legacynamespaced\\nested\\Unmapped'],
            ['classmap', 'MappedVendor\\Nested\\ExistingClass', 'mappedvendor\\NewUnmappedClass'],
            ['classmap', 'LegacyMapped_ExistingClass', 'legacymapped\\Unmapped'],
        ];
        $previous = Container::getInstance();
        $app = new Application;
        $app->instance('config', new Repository(['official_modules' => ['compiled' => []]]));
        try {
            foreach ($cases as [$mode, $prefix, $candidate]) {
                $loader = new ClassLoader;
                if ($mode === 'psr4') {
                    $loader->addPsr4($prefix, $this->fixture->directory.'/vendor');
                } elseif ($mode === 'psr0') {
                    $loader->add($prefix, $this->fixture->directory.'/vendor');
                } else {
                    $loader->addClassMap([$prefix => $this->fixture->directory.'/vendor-existing.php']);
                }
                $this->fixture->record['autoload'] = [...$original, $candidate => 'official.fixture/Service.php'];
                $this->assertFalse($loader->findFile($candidate));
                $before = $loader->getClassMap();
                try {
                    (new InstalledPackages)->register($app, $loader, $this->fixture->registry,
                        $this->fixture->save(), $this->fixture->root);
                    $this->fail('Unmapped class under an installed vendor namespace was accepted');
                } catch (RuntimeException $e) {
                    $this->assertSame('package_runtime_namespace_collision', $e->getMessage());
                    $this->assertSame($before, $loader->getClassMap());
                    $this->assertFalse(class_exists($this->fixture->provider, false));
                }
            }
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_namespace_boundary_allows_distinct_authenticated_official_namespace(): void
    {
        $previous = Container::getInstance();
        $app = new Application;
        $app->instance('config', new Repository(['official_modules' => ['compiled' => []]]));
        $loader = new ClassLoader;
        // This is intentionally a prefix of the spelling, without owning its
        // namespace boundary. It must not reserve IndependentFixture as well.
        $loader->addPsr4('IndependentFix\\', $this->fixture->directory.'/vendor');
        $loader->add('IndependentFix_', $this->fixture->directory.'/vendor');
        $loader->addClassMap(['IndependentFix\\Existing' => $this->fixture->directory.'/vendor-existing.php']);
        $namespace = substr($this->fixture->provider, 0, strrpos($this->fixture->provider, '\\'));
        $loader->addPsr4($namespace.'\\', $this->fixture->root.'/official.fixture');
        $loader->add($namespace.'\\', $this->fixture->root.'/official.fixture');
        $loader->register();
        try {
            (new InstalledPackages)->register($app, $loader, $this->fixture->registry,
                $this->fixture->save(), $this->fixture->root);
            $this->assertTrue(class_exists($this->fixture->service));
            $this->assertSame('1.0.0', $app['config']->get('official_modules.compiled')['official.fixture']['version']);
        } finally {
            $loader->unregister();
            Container::setInstance($previous);
        }
    }

    public function test_vendor_namespace_owned_by_another_registered_composer_loader_is_rejected(): void
    {
        $foreign = new ClassLoader($this->fixture->directory.'/foreign-vendor');
        $foreign->addPsr4('OtherComposerVendor\\', $this->fixture->directory.'/foreign-vendor');
        $foreign->register();
        $this->fixture->record['autoload']['OtherComposerVendor\\Unmapped'] = 'official.fixture/Service.php';
        $previous = Container::getInstance();
        $app = new Application;
        $app->instance('config', new Repository(['official_modules' => ['compiled' => []]]));
        try {
            $this->expectExceptionMessage('package_runtime_namespace_collision');
            (new InstalledPackages)->register($app, new ClassLoader, $this->fixture->registry,
                $this->fixture->save(), $this->fixture->root);
        } finally {
            $foreign->unregister();
            Container::setInstance($previous);
        }
    }

    public function test_loaded_interfaces_traits_and_enums_cannot_be_replaced(): void
    {
        $namespace = substr($this->fixture->provider, 0, strrpos($this->fixture->provider, '\\'));
        $file = $this->fixture->directory.'/external-types.php';
        file_put_contents($file, '<?php namespace '.$namespace.'; interface ExternalInterface {} trait ExternalTrait {} enum ExternalEnum { case One; }');
        require $file;
        $previous = Container::getInstance();
        $app = new Application;
        $app->instance('config', new Repository(['official_modules' => ['compiled' => []]]));
        $original = $this->fixture->record['autoload'];
        try {
            foreach (['ExternalInterface', 'ExternalTrait', 'ExternalEnum'] as $type) {
                $candidate = $namespace.'\\'.$type;
                $this->fixture->record['autoload'] = [...$original, $candidate => 'official.fixture/Service.php'];
                $loader = new ClassLoader;
                try {
                    (new InstalledPackages)->register($app, $loader, $this->fixture->registry,
                        $this->fixture->save(), $this->fixture->root);
                    $this->fail('A previously loaded external type was accepted');
                } catch (RuntimeException $e) {
                    $this->assertSame('package_runtime_class_collision', $e->getMessage());
                    $this->assertSame([], $loader->getClassMap());
                    $this->assertFalse(class_exists($this->fixture->provider, false));
                }
            }
        } finally {
            Container::setInstance($previous);
            unlink($file);
        }
    }

    public function test_digest_substitution_fails_closed(): void
    {
        $this->expectExceptionMessage('package_registry_changed');
        (new InstalledPackages)->inspect($this->fixture->registry, str_repeat('0', 64), $this->fixture->root);
    }

    public function test_registry_without_installed_package_cannot_register_downloaded_code(): void
    {
        $this->fixture->record['extensions'] = new \stdClass;
        $this->expectExceptionMessage('package_file_scope_invalid');
        (new InstalledPackages)->inspect($this->fixture->registry, $this->fixture->save(), $this->fixture->root);
    }
}
