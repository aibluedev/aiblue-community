<?php

namespace App\Platform\Connectors;

/** Bounded connector admission. Structural validation belongs to the isolated workers. */
final class ContentPolicy
{
    public const DRIVE_DOCUMENTS = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/msword' => 'doc',
    ];

    public static function name(string $name): void
    {
        if ($name === '' || strlen($name) > 500 || preg_match('/[\x00-\x1f\x7f]/', $name)
            || preg_match('~(^|[/\\\\._ -])(env|credentials?|secrets?|passwords?|id_rsa|id_ed25519|\.git|node_modules|vendor)([/\\\\._ -]|$)~i', $name)) {
            throw new ConnectorFailure('connector_content_excluded');
        }
    }

    public static function path(string $path, bool $directory = false): void
    {
        if ($directory && $path === '') {
            return;
        }
        self::name($path);
        if (str_starts_with($path, '/') || str_contains($path, '\\') || count(explode('/', $path)) > 8 || preg_match('~(^|/)\.{1,2}(/|$)~', $path)) {
            throw new ConnectorFailure('connector_selection_invalid');
        }
        if (! $directory && ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['txt', 'md', 'rst', 'js', 'jsx', 'ts', 'tsx', 'php', 'py', 'go', 'rs', 'java', 'c', 'h', 'css', 'html', 'sql', 'rb', 'yaml', 'yml'], true)) {
            throw new ConnectorFailure('connector_content_unsupported');
        }
    }

    public static function bytes(string $bytes): void
    {
        if ($bytes === '' || strlen($bytes) > 1048576 || ! mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            throw new ConnectorFailure('connector_content_unsupported');
        }
        self::excludeSecrets($bytes);
    }

    public static function excludeSecrets(#[\SensitiveParameter] string $bytes): void
    {
        if (preg_match('/-----BEGIN (?:[A-Z ]+)?PRIVATE KEY-----|\b(?:gh[pousr]_[A-Za-z0-9_]{16,}|github_pat_[A-Za-z0-9_]{16,}|AKIA[A-Z0-9]{16}|AIza[A-Za-z0-9_-]{30,}|sk-[A-Za-z0-9_-]{16,})|(?:api[_-]?key|client[_-]?secret|password|access[_-]?token|refresh[_-]?token)\s*[=:]\s*[\x22\x27]?[^\s\x22\x27,;]{8,}/i', $bytes)) {
            throw new ConnectorFailure('connector_content_excluded');
        }
    }
}
