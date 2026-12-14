<?php

namespace Tests\Unit;

use App\Platform\Modules\ModuleProofFiles;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ModuleProofFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/SIMULATED-module-proof-files-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        config(['official_modules.rights_directory' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_actual_framework_writes_private_active_history_and_receipt_modes(): void
    {
        $called = false;
        app(ModuleProofFiles::class)->store('official.fixture', 'SIMULATED public signed proof', ['actor_id' => 1], function () use (&$called): void {
            $called = true;
        });
        $this->assertTrue($called);
        $this->assertSame(0700, fileperms($this->root.'/history') & 0777);
        $active = $this->root.'/'.hash('sha256', 'official.fixture').'.json';
        $this->assertSame('SIMULATED public signed proof', file_get_contents($active));
        foreach ([$active, ...glob($this->root.'/history/*')] as $file) {
            $this->assertSame(0600, fileperms($file) & 0777, 'Signed proof/receipt must never default to 0644');
        }
    }

    public function test_audit_failure_preserves_previous_active_proof_and_private_recovery_history(): void
    {
        $store = app(ModuleProofFiles::class);
        $store->store('official.fixture', 'SIMULATED old proof', [], function (): void {});
        try {
            $store->store('official.fixture', 'SIMULATED pending proof', [], function (): void {
                throw new \RuntimeException('SIMULATED audit unavailable');
            });
            $this->fail('Failed audit activated the pending proof');
        } catch (\RuntimeException $e) {
            $this->assertSame('SIMULATED audit unavailable', $e->getMessage());
        }
        $this->assertSame('SIMULATED old proof', file_get_contents($this->root.'/'.hash('sha256', 'official.fixture').'.json'));
        $this->assertFileExists($this->root.'/history/'.hash('sha256', 'SIMULATED pending proof').'.json');
        $this->assertCount(4, glob($this->root.'/history/*'));
        chmod($this->root, 0770);
        clearstatcache();
        try {
            $store->store('official.fixture', 'SIMULATED refused proof', [], function (): void {});
            $this->fail('Nonprivate root accepted');
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
    }
}
