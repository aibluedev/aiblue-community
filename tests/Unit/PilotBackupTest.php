<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class PilotBackupTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/aiblue-backup-fixture-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        file_put_contents($this->root.'/key', random_bytes(32));
        file_put_contents($this->root.'/input', random_bytes(2200000));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    private function runTool(string $mode, string $input, string $output): Process
    {
        $p = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/backup-crypt.php', $mode, $this->root.'/key', $this->root.'/'.$input, $this->root.'/'.$output]);
        $p->run();

        return $p;
    }

    public function test_multiframe_backup_restores_exact_bytes_with_private_permissions_and_no_overwrite(): void
    {
        $this->assertTrue($this->runTool('encrypt', 'input', 'encrypted')->isSuccessful());
        $this->assertTrue($this->runTool('decrypt', 'encrypted', 'restored')->isSuccessful());
        $this->assertSame(hash_file('sha256', $this->root.'/input'), hash_file('sha256', $this->root.'/restored'));
        $this->assertSame(0600, fileperms($this->root.'/restored') & 0777);
        $this->assertFalse($this->runTool('decrypt', 'encrypted', 'restored')->isSuccessful());
        $this->assertSame(hash_file('sha256', $this->root.'/input'), hash_file('sha256', $this->root.'/restored'));
    }

    public function test_modified_truncated_trailing_and_wrong_key_backups_never_leave_accepted_plaintext(): void
    {
        $this->assertTrue($this->runTool('encrypt', 'input', 'encrypted')->isSuccessful());
        $bytes = file_get_contents($this->root.'/encrypted');
        $changed = $bytes;
        $changed[100] = chr(ord($changed[100]) ^ 1);
        foreach ([$changed, substr($bytes, 0, -10), $bytes.'trailing'] as $variant) {
            file_put_contents($this->root.'/corrupt', $variant);
            $this->assertFalse($this->runTool('decrypt', 'corrupt', 'output')->isSuccessful());
            $this->assertFileDoesNotExist($this->root.'/output');
        }
        file_put_contents($this->root.'/key', random_bytes(32));
        $this->assertFalse($this->runTool('decrypt', 'encrypted', 'output')->isSuccessful());
        $this->assertFileDoesNotExist($this->root.'/output');
    }
}
