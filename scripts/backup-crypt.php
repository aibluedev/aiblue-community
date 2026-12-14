<?php

/** @param resource $stream */
function backupWrite($stream, string $bytes): void
{
    while ($bytes !== '') {
        $written = fwrite($stream, $bytes);
        if ($written === false || $written === 0) {
            throw new RuntimeException('Backup write failed.');
        }
        $bytes = substr($bytes, $written);
    }
}

// Standalone operator tool. No Laravel bootstrap, model execution, uploads or network.
// Key: separate 32-byte secret, never APP_KEY. Paths are CLI-only; output refuses overwrite.
umask(0077);
$output = null;
$created = false;
try {
    if (count($argv) !== 5 || ! in_array($argv[1], ['encrypt', 'decrypt'], true)) {
        throw new RuntimeException('Usage: backup-crypt.php encrypt|decrypt KEY INPUT OUTPUT');
    }
    [, $mode, $keyPath, $inputPath, $outputPath] = $argv;
    $key = file_get_contents($keyPath);
    if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
        throw new RuntimeException('A separate 32-byte backup key is required.');
    }
    $input = fopen($inputPath, 'rb');
    $output = fopen($outputPath, 'xb');
    if (! $input || ! $output) {
        throw new RuntimeException('Cannot open private input or new output.');
    }
    $created = true;
    $chunk = 1048576;
    if ($mode === 'encrypt') {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        backupWrite($output, "AIBLUE-BACKUP-1\n".$header);
        while (! feof($input)) {
            $plain = fread($input, $chunk);
            if ($plain === false) {
                throw new RuntimeException('Backup read failed.');
            }
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            backupWrite($output, pack('N', strlen($cipher)).$cipher);
        }
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        backupWrite($output, pack('N', strlen($cipher)).$cipher);
    } else {
        if (fread($input, 16) !== "AIBLUE-BACKUP-1\n") {
            throw new RuntimeException('Unknown backup format.');
        }
        $header = fread($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $final = false;
        while (! feof($input)) {
            $prefix = fread($input, 4);
            if ($prefix === '') {
                break;
            }
            if (strlen($prefix) !== 4 || $final) {
                throw new RuntimeException('Truncated or trailing backup data.');
            }
            $size = unpack('Nsize', $prefix)['size'];
            if ($size < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $size > $chunk + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new RuntimeException('Invalid backup frame.');
            }
            $bytes = '';
            while (strlen($bytes) < $size && ! feof($input)) {
                $part = fread($input, $size - strlen($bytes));
                if ($part === false || $part === '') {
                    break;
                }
                $bytes .= $part;
            }
            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $bytes);
            if ($opened === false) {
                throw new RuntimeException('Backup authentication failed.');
            }
            [$plain, $tag] = $opened;
            $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            backupWrite($output, $plain);
        }
        if (! $final) {
            throw new RuntimeException('Backup final authentication missing.');
        }
    }
    fflush($output);
    fclose($input);
    fclose($output);
    $output = null;
    sodium_memzero($key);
    fwrite(STDOUT, "Private backup operation verified.\n");
} catch (Throwable) {
    if (is_resource($output)) {
        fclose($output);
    }
    if ($created) {
        unlink($outputPath); // Only this invocation's exclusive new, incomplete output.
    }
    fwrite(STDERR, "Backup operation failed; no verified output accepted.\n");
    exit(1);
}
