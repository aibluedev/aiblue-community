<?php

namespace Tests\Unit;

use App\Platform\Modules\ModuleRights;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class ModuleRightsPreservationFilesTest extends TestCase
{
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
        parent::tearDown();
    }

    private function root(): string
    {
        $root = sys_get_temp_dir().'/aiblue-rights-unit-'.bin2hex(random_bytes(10));
        mkdir($root, 0700);
        $this->roots[] = $root;
        config(['official_modules.rights' => [], 'official_modules.rights_directory' => $root]);

        return $root;
    }

    private function file(string $path, string $bytes): void
    {
        file_put_contents($path, $bytes);
        chmod($path, 0600);
    }

    private function observe(): array
    {
        return (new \ReflectionMethod(ModuleRights::class, 'preservationFiles'))->invoke(new ModuleRights, 'official.billing');
    }

    #[Test]
    public function absent_configuration_is_explicit_and_not_a_failed_read(): void
    {
        config(['official_modules.rights' => [], 'official_modules.rights_directory' => null]);
        $this->assertSame(['configured' => null, 'shared_store' => null], $this->observe());
    }

    #[Test]
    public function current_opaque_proofs_and_revocations_are_hashed_without_eligibility_or_disclosure(): void
    {
        $root = $this->root();
        $name = hash('sha256', 'official.billing').'.json';
        $this->file($root.'/'.$name, 'expired-or-revoked-opaque-persisted-proof');
        mkdir($root.'/revocations', 0700);
        $revocation = '11111111-1111-1111-1111-111111111111.json';
        $this->file($root.'/revocations/'.$revocation, 'persisted-revocation');
        $before = $this->observe();
        $this->assertSame(hash('sha256', 'expired-or-revoked-opaque-persisted-proof'), $before['shared_store'][$name]['sha256']);
        $this->assertSame(2, count($before['shared_store']));
        $this->assertStringNotContainsString('expired-or-revoked', json_encode($before));
        $this->assertStringNotContainsString($root, json_encode($before));
        $this->file($root.'/revocations/'.$revocation, 'new-revocation-bytes');
        $this->assertNotSame($before, $this->observe());
    }

    #[Test]
    public function file_order_is_deterministic_and_history_is_not_runtime_authority(): void
    {
        $root = $this->root();
        $this->file($root.'/'.str_repeat('f', 64).'.json', 'second');
        $this->file($root.'/'.str_repeat('a', 64).'.json', 'first');
        $before = $this->observe();
        mkdir($root.'/history', 0700);
        $this->file($root.'/history/retained-audit.json', 'historical-only');
        $this->file($root.'/'.str_repeat('a', 64).'.json.lock', '');
        $this->assertSame($before, $this->observe());
        $this->assertSame([str_repeat('a', 64).'.json', str_repeat('f', 64).'.json'], array_keys($before['shared_store']));
    }

    #[Test]
    public function missing_configured_file_never_becomes_absent_state(): void
    {
        $root = $this->root();
        config(['official_modules.rights' => ['official.billing' => $root.'/missing.json']]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('installed_state_rights_storage_invalid');
        $this->observe();
    }

    #[Test]
    public function public_file_permissions_are_rejected(): void
    {
        $root = $this->root();
        $path = $root.'/'.str_repeat('a', 64).'.json';
        $this->file($path, 'private');
        chmod($path, 0644);
        $this->expectException(RuntimeException::class);
        $this->observe();
    }

    #[Test]
    public function symlink_and_pending_imports_are_rejected(): void
    {
        $root = $this->root();
        $path = $root.'/'.str_repeat('a', 64).'.json';
        $this->file($path, 'private');
        symlink($path, $root.'/'.str_repeat('b', 64).'.json');
        $this->expectException(RuntimeException::class);
        $this->observe();
    }

    #[Test]
    public function an_inflight_import_is_never_a_stable_snapshot(): void
    {
        $root = $this->root();
        $this->file($root.'/'.str_repeat('a', 64).'.json.temporary.pending', 'not-current');
        $this->expectException(RuntimeException::class);
        $this->observe();
    }

    #[Test]
    public function bounded_file_read_rejects_oversized_proofs(): void
    {
        $root = $this->root();
        $this->file($root.'/'.str_repeat('a', 64).'.json', str_repeat('x', 65537));
        $this->expectException(RuntimeException::class);
        $this->observe();
    }
}
