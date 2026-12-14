<?php

namespace Tests\Unit;

use App\Platform\AI\RichResponseProjection;
use App\Platform\Installation\BrandingSettings;
use App\Platform\Modules\InstalledPackages;
use App\Platform\Modules\ModuleRights;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fixtures\InstalledPackageFixture;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdmissionIoFailureTest extends TestCase
{
    public function test_line_offset_failure_preserves_the_whole_original(): void
    {
        require __DIR__.'/../Fixtures/admission-io-faults.php';
        $original = "before\n\n```aiblue-rich\n{\"schema\":\"aiblue.rich/1\",\"type\":\"callout\",\"tone\":\"info\",\"body\":\"text\"}\n```\n\nafter";
        self::assertSame(['content' => $original, 'rich' => false], (new RichResponseProjection)->project($original));
    }

    public function test_avatar_color_allocation_failure_returns_controlled_service_error(): void
    {
        require __DIR__.'/../Fixtures/admission-io-faults.php';
        Container::setInstance(new Application(sys_get_temp_dir()));
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);
        try {
            (new ReflectionMethod(BrandingSettings::class, 'profileRaster'))->invoke(new BrandingSettings, $bytes);
            self::fail('Allocation failure must not return a prepared image.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertSame('profile_avatar_processing_unavailable', $exception->getMessage());
        }
    }

    public function test_failed_hash_rejects_the_package_before_registration(): void
    {
        require __DIR__.'/../Fixtures/admission-io-faults.php';
        $fixture = new InstalledPackageFixture;
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('package_file_changed');
            (new InstalledPackages)->inspect($fixture->registry, $fixture->save(), $fixture->root);
        } finally {
            $fixture->remove();
        }
    }

    public function test_missing_canonical_target_never_becomes_a_preservation_path(): void
    {
        $fixture = new InstalledPackageFixture;
        try {
            $target = new ReflectionMethod(ModuleRights::class, 'preservationTargetPath');
            $disappeared = $fixture->root.'/removed-after-inventory';
            foreach (['installed_state_rights_storage_invalid', 'installed_state_configuration_cache_invalid'] as $code) {
                try {
                    $target->invoke(new ModuleRights, $disappeared, $code);
                    self::fail('Missing target must not be added to the inventory.');
                } catch (RuntimeException $exception) {
                    self::assertSame($code, $exception->getMessage());
                }
            }
        } finally {
            $fixture->remove();
        }
    }
}
