<?php

/** Restricted stream receiver for a coordinator-admitted private mount.
 *
 * The root is supplied by trusted executor code, never by the stream. This is
 * not an authorization API. Host admission, writer fencing, journal and final
 * installed-state/entitlement checks remain mandatory outside this receiver.
 */
function communityRestorePayload(string $root, $stream): array
{
    $check = static function (bool $condition): void {
        if (! $condition) {
            throw new RuntimeException('Private restoration refused');
        }
    };
    $check(is_resource($stream));
    $line = fgets($stream, 4194305);
    $check(is_string($line) && str_ends_with($line, "\n") && strlen($line) <= 4194304);
    $header = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    // The host emits one canonical JSON header. Comparing its re-encoding also
    // rejects duplicate keys instead of accepting json_decode's last value.
    $check(is_array($header) && rtrim($line, "\n") === json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $keys = static function (array $value, array $expected) use ($check): void {
        $actual = array_keys($value);
        sort($actual);
        sort($expected);
        $check($actual === $expected);
    };
    $check(is_array($header));
    $keys($header, ['schema', 'root_kind', 'entries']);
    $check($header['schema'] === 'aiblue.community.restore-stream.v1'
        && in_array($header['root_kind'], ['file', 'directory'], true)
        && is_array($header['entries']) && array_is_list($header['entries'])
        && count($header['entries']) > 0 && count($header['entries']) <= 100000);
    $metadata = [];
    $total = 0;
    foreach ($header['entries'] as $entry) {
        $check(is_array($entry));
        $fields = ['path', 'kind', 'mode', 'uid', 'gid', 'mtime_ns', 'bytes'];
        if (($entry['kind'] ?? null) === 'file') {
            $fields[] = 'sha256';
        }
        $keys($entry, $fields);
        $path = $entry['path'];
        $check(is_string($path) && strlen($path) <= 4096 && ! preg_match('/[\x00-\x1f\x7f]/', $path)
            && ($path === '.' || ($path !== '' && $path[0] !== '/'
                && ! array_intersect(explode('/', $path), ['', '.', '..'])))
            && ! array_key_exists($path, $metadata)
            && in_array($entry['kind'], ['file', 'directory'], true));
        foreach (['mode', 'uid', 'gid', 'mtime_ns', 'bytes'] as $field) {
            $check(is_int($entry[$field]));
        }
        $check($entry['mode'] >= 0 && $entry['mode'] <= 0777
            && $entry['uid'] >= 0 && $entry['uid'] <= 4294967294
            && $entry['gid'] >= 0 && $entry['gid'] <= 4294967294
            && $entry['mtime_ns'] % 1000000000 === 0
            && $entry['bytes'] >= 0 && $entry['bytes'] <= 1073741824);
        $total += $entry['bytes'];
        $check($total <= 1073741824);
        if ($entry['kind'] === 'file') {
            $check(is_string($entry['sha256']) && preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) === 1);
        } else {
            $check($entry['bytes'] === 0);
        }
        $metadata[$path] = $entry;
    }
    $check(isset($metadata['.']) && $metadata['.']['kind'] === $header['root_kind']);
    if ($header['root_kind'] === 'file') {
        $check(count($metadata) === 1);
    }
    foreach ($metadata as $path => $entry) {
        if ($path !== '.') {
            $parent = dirname($path);
            $check(isset($metadata[$parent]) && $metadata[$parent]['kind'] === 'directory');
        }
    }
    clearstatcache(true);
    $current = lstat($root);
    $check(is_array($current) && ! is_link($root) && realpath($root) === $root
        && $root !== '/' && ($header['root_kind'] === 'file' ? is_file($root) : is_dir($root)));
    // A recursive host bind must not smuggle a nested filesystem into cleanup.
    // Native Linux execution always requires the kernel's mount table.
    if (PHP_OS_FAMILY === 'Linux') {
        $mounts = file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
        $check(is_array($mounts));
        foreach ($mounts as $mount) {
            $parts = explode(' ', $mount);
            $point = strtr($parts[4] ?? '', ['\\040' => ' ', '\\011' => "\t", '\\012' => "\n", '\\134' => '\\']);
            $check(! str_starts_with($point, $root.'/'));
        }
    }
    // A non-root local qualification cannot attest an ownership change.
    $check(function_exists('posix_geteuid') && function_exists('posix_getegid'));
    if (posix_geteuid() !== 0) {
        foreach ($metadata as $entry) {
            $check($entry['uid'] === posix_geteuid() && $entry['gid'] === posix_getegid());
        }
    }
    $remove = static function (string $path, int $device) use (&$remove, $check): void {
        $stat = lstat($path);
        $check(is_array($stat) && $stat['dev'] === $device);
        if (is_link($path) || is_file($path)) {
            $check(unlink($path));
        } else {
            $check(is_dir($path));
            foreach (scandir($path) as $name) {
                if ($name !== '.' && $name !== '..') {
                    $remove($path.'/'.$name, $device);
                }
            }
            $check(rmdir($path));
        }
    };
    if ($header['root_kind'] === 'directory') {
        foreach (scandir($root) as $name) {
            if ($name !== '.' && $name !== '..') {
                $remove($root.'/'.$name, $current['dev']);
            }
        }
    }
    $entries = $header['entries'];
    usort($entries, static fn (array $a, array $b): int => [substr_count($a['path'], '/'), $a['path'] === '.' ? '' : $a['path']]
        <=> [substr_count($b['path'], '/'), $b['path'] === '.' ? '' : $b['path']]);
    foreach ($entries as $entry) {
        $path = $entry['path'] === '.' ? $root : $root.'/'.$entry['path'];
        if ($entry['kind'] === 'directory') {
            if ($entry['path'] !== '.') {
                $check(mkdir($path, 0700));
            }

            continue;
        }
        $out = fopen($path, $entry['path'] === '.' ? 'wb' : 'xb');
        $check(is_resource($out));
        $hash = hash_init('sha256');
        $remaining = $entry['bytes'];
        try {
            while ($remaining > 0) {
                $data = fread($stream, min(1048576, $remaining));
                $check(is_string($data) && $data !== '');
                $check(fwrite($out, $data) === strlen($data));
                hash_update($hash, $data);
                $remaining -= strlen($data);
            }
            $check(fflush($out) && fsync($out) && hash_final($hash) === $entry['sha256']);
        } finally {
            fclose($out);
        }
    }
    $check(fread($stream, 1) === '');
    foreach (array_reverse($entries) as $entry) {
        $path = $entry['path'] === '.' ? $root : $root.'/'.$entry['path'];
        if (posix_geteuid() === 0) {
            $check(chown($path, $entry['uid']) && chgrp($path, $entry['gid']));
        }
        $check(chmod($path, $entry['mode']) && touch($path, intdiv($entry['mtime_ns'], 1000000000)));
        clearstatcache(true, $path);
        $stat = lstat($path);
        $check(is_array($stat) && $stat['uid'] === $entry['uid'] && $stat['gid'] === $entry['gid']
            && ($stat['mode'] & 07777) === $entry['mode']
            && $stat['mtime'] === intdiv($entry['mtime_ns'], 1000000000));
    }

    return ['restored' => true, 'entry_count' => count($entries), 'bytes' => $total];
}
