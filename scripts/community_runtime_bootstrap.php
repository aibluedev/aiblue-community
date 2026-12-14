<?php

/** Restore this container's authenticated tmpfs seed before its original PHP. */
function communityRuntimeBootstrap(string $seed, string $cache, string $ready): never
{
    $check = static function (bool $condition): void {
        if (! $condition) {
            throw new RuntimeException('Private runtime bootstrap refused');
        }
    };
    $raw = file_get_contents($seed.'/manifest.json');
    $check(is_string($raw) && strlen($raw) <= 65536
        && hash('sha256', $raw) === getenv('AIBLUE_RECOVERY_SEED_SHA256'));
    $manifest = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    $keys = array_keys($manifest);
    sort($keys);
    $expected = ['schema', 'plan_sha256', 'installation_id', 'service', 'stream_sha256',
        'restore_sha256', 'bootstrap_sha256', 'executable', 'argv', 'uid', 'gid', 'working_directory'];
    sort($expected);
    $check($keys === $expected && $manifest['schema'] === 'aiblue.community.runtime-recovery-seed.v1'
        && preg_match('/^[a-f0-9]{64}$/D', $manifest['plan_sha256']) === 1
        && is_string($manifest['installation_id'])
        && $manifest['installation_id'] === getenv('AIBLUE_INSTALLATION_ID')
        && is_string($manifest['service']) && preg_match('/^[a-z0-9][a-z0-9_-]{0,95}$/D', $manifest['service']) === 1
        && function_exists('posix_geteuid') && function_exists('pcntl_exec')
        && posix_geteuid() === $manifest['uid'] && posix_getegid() === $manifest['gid']
        && getcwd() === $manifest['working_directory']
        && hash_file('sha256', $seed.'/restore.php') === $manifest['restore_sha256']
        && hash_file('sha256', $seed.'/bootstrap.php') === $manifest['bootstrap_sha256']
        && hash_file('sha256', $seed.'/state.bin') === $manifest['stream_sha256']);
    $check(is_string($manifest['executable']) && $manifest['executable'] !== ''
        && is_array($manifest['argv']) && array_is_list($manifest['argv']) && count($manifest['argv']) > 0
        && array_all($manifest['argv'], static fn ($a): bool => is_string($a) && ! str_contains($a, "\0")));
    $executable = $manifest['executable'] === 'docker-php-entrypoint'
        ? '/usr/local/bin/docker-php-entrypoint' : $manifest['executable'];
    $check(str_starts_with($executable, '/') && is_executable($executable));
    require $seed.'/restore.php';
    $stream = fopen($seed.'/state.bin', 'rb');
    $check(is_resource($stream));
    try {
        $restored = communityRestorePayload($cache, $stream);
    } finally {
        fclose($stream);
    }
    $record = ['schema' => 'aiblue.community.runtime-recovery-prepared.v1',
        'plan_sha256' => $manifest['plan_sha256'], 'installation_id' => $manifest['installation_id'],
        'service' => $manifest['service'], 'stream_sha256' => $manifest['stream_sha256'],
        'process_sha256' => hash('sha256', json_encode([
            'executable' => $manifest['executable'], 'argv' => $manifest['argv'],
            'uid' => $manifest['uid'], 'gid' => $manifest['gid'],
            'working_directory' => $manifest['working_directory'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        'restored' => $restored];
    $out = fopen($ready, 'xb');
    $check(is_resource($out));
    $check(chmod($ready, 0600));
    try {
        $body = json_encode($record, JSON_THROW_ON_ERROR);
        $check(fwrite($out, $body) === strlen($body) && fflush($out) && fsync($out));
    } finally {
        fclose($out);
    }
    // No shell, re-login, discovery, request or job is introduced here. The
    // original admitted image entrypoint and argv replace this very process.
    pcntl_exec($executable, $manifest['argv']);
    throw new RuntimeException('Original runtime execution failed');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        communityRuntimeBootstrap('/opt/aiblue/recovery', '/var/www/html/bootstrap/cache', '/tmp/aiblue-recovery-ready.json');
    } catch (Throwable $error) {
        // No exception text, file path, seed, environment or instruction data.
        fwrite(STDERR, "private_runtime_bootstrap_failed\n");
        exit(74);
    }
}
