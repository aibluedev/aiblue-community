<?php

namespace App\Platform\Modules\InstalledState;

use App\Contracts\InstalledStateHostAdmission;
use RuntimeException;

/** Redeem the existing host agent's one-shot permit; an app bridge MAC cannot mint one. */
final class HostInstalledStateAdmission implements InstalledStateHostAdmission
{
    public const SOCKET = '/run/aiblue-updates/agent.sock';

    /** @var array<string, mixed>|null */
    private ?array $authorization = null;

    private ?string $capability = null;

    private bool $hasProcessCredential = false;

    private ?string $databasePassword = null;

    public function assertActive(string $installationId): void
    {
        if (PHP_SAPI !== 'cli' || config('ai.installation_id') !== $installationId) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        if ($this->authorization === null) {
            $this->authorization = $this->redeem($installationId);
        } else {
            $this->exchange('installed-state-validate', $this->capability, $this->authorization, $installationId);
        }
        $this->claims($this->authorization, $installationId);
    }

    public function takeDatabasePassword(): ?string
    {
        if ($this->authorization === null || ($this->hasProcessCredential && $this->databasePassword === null)) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        $password = $this->databasePassword;
        $this->databasePassword = null;

        return $password;
    }

    /**
     * @return array<string, mixed>
     */
    private function redeem(string $installationId): array
    {
        $input = stream_get_contents(STDIN, 8193);
        if (! is_string($input) || strlen($input) > 8192) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        $request = json_decode($input, true, 12, JSON_THROW_ON_ERROR);
        $schema = is_array($request) ? ($request['schema'] ?? null) : null;
        $credentials = $schema === 'aiblue.community.installed-state-request.v2';
        $keys = ['schema', 'capability', 'authorization'];
        if ($credentials) {
            $keys[] = 'database_password';
        }
        if (! is_array($request) || ! $this->keys($request, $keys)
            || ! in_array($schema, ['aiblue.community.installed-state-request.v1', 'aiblue.community.installed-state-request.v2'], true)
            || ($credentials && (! is_string($request['database_password']) || ! preg_match('/\A[a-f0-9]{64}\z/', $request['database_password'])))
            || ! is_string($request['capability']) || ! preg_match('/\A[a-f0-9]{64}\z/', $request['capability'])) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        $expected = $this->claims($request['authorization'], $installationId);
        $actual = $this->exchange('installed-state-authorize', $request['capability'], $expected, $installationId);
        $this->capability = $request['capability'];
        $this->hasProcessCredential = $credentials;
        $this->databasePassword = $credentials ? $request['database_password'] : null;

        return $actual;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array<string, mixed>
     */
    private function exchange(string $action, string $capability, array $expected, string $installationId): array
    {
        $this->claims($expected, $installationId);
        // Fixed read-only host mount. Never connect to a caller-selected or app-owned socket.
        $directory = @lstat(dirname(self::SOCKET));
        $socket = @lstat(self::SOCKET);
        if (config('platform_updates.socket') !== self::SOCKET || ! is_array($directory) || ! is_array($socket)
            || $directory['uid'] !== 0 || ($directory['mode'] & 0170000) !== 0040000 || ($directory['mode'] & 0022) !== 0
            || $socket['uid'] !== 0 || ($socket['mode'] & 0170000) !== 0140000 || ($socket['mode'] & 0002) !== 0) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        $path = config('platform_updates.key_file');
        $info = is_string($path) ? @lstat($path) : false;
        if (! is_array($info) || ($info['mode'] & 0170000) !== 0100000 || ($info['mode'] & 0007) !== 0
            || $info['size'] < 64 || $info['size'] > 128 || str_starts_with($path, base_path().'/')) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        $key = trim((string) @file_get_contents($path));
        if (! preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        $body = json_encode(['action' => $action, 'capability' => $capability,
            'time' => time(), 'nonce' => bin2hex(random_bytes(16))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $frame = hash_hmac('sha256', $body, $key).' '.$body."\n";
        $connection = @stream_socket_client('unix://'.self::SOCKET, $error, $message, 2);
        if (! is_resource($connection)) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        try {
            stream_set_timeout($connection, 3);
            $offset = 0;
            while ($offset < strlen($frame)) {
                $written = @fwrite($connection, substr($frame, $offset));
                if (! is_int($written) || $written <= 0) {
                    throw new RuntimeException('installed_state_host_authorization_unavailable');
                }
                $offset += $written;
            }
            $line = @fgets($connection, 8193);
            if (! is_string($line) || strlen($line) > 8192 || ! str_ends_with($line, "\n")) {
                throw new RuntimeException('installed_state_host_authorization_unavailable');
            }
            $response = json_decode($line, true, 12, JSON_THROW_ON_ERROR);
            $accepted = $action === 'installed-state-authorize' ? 'authorized' : 'active';
            if (! is_array($response) || ! $this->keys($response, [$accepted, 'authorization']) || $response[$accepted] !== true) {
                throw new RuntimeException('installed_state_host_authorization_unavailable');
            }
            $actual = $this->claims($response['authorization'], $installationId);
            if ($expected !== $actual) {
                throw new RuntimeException('installed_state_host_authorization_unavailable');
            }

            return $actual;
        } finally {
            fclose($connection);
        }
    }

    /**
     * Normalize exact host fields; these are never echoed as diagnostics.
     *
     * @return array<string, mixed>
     */
    private function claims(mixed $claims, string $installation): array
    {
        $fields = ['schema', 'installation_id', 'operation_id', 'phase', 'purpose', 'candidate_subject_sha256', 'plan_sha256', 'issued_at', 'expires_at', 'origin'];
        if (! is_array($claims) || ! $this->keys($claims, $fields)
            || $claims['schema'] !== 'aiblue.community.installed-state-authorization.v1'
            || $claims['installation_id'] !== $installation || $claims['purpose'] !== 'community-installed-state'
            || ! is_string($claims['operation_id']) || ! preg_match('/\A[a-f0-9]{32}\z/', $claims['operation_id'])
            || ! in_array($claims['phase'], ['check', 'before', 'after', 'recovery'], true)
            || ! is_string($claims['candidate_subject_sha256']) || ! preg_match('/\A[a-f0-9]{64}\z/', $claims['candidate_subject_sha256'])
            || ($claims['phase'] === 'check' ? $claims['plan_sha256'] !== null : (! is_string($claims['plan_sha256']) || ! preg_match('/\A[a-f0-9]{64}\z/', $claims['plan_sha256'])))
            || ! is_int($claims['issued_at']) || ! is_int($claims['expires_at']) || $claims['issued_at'] > time()
            || time() >= $claims['expires_at'] || $claims['expires_at'] <= $claims['issued_at'] || $claims['expires_at'] - $claims['issued_at'] > 300
            || ! is_array($claims['origin']) || ! $this->keys($claims['origin'], ['job_binding_sha256', 'installation_environment_sha256'])) {
            throw new RuntimeException('installed_state_host_authorization_unavailable');
        }
        foreach ($claims['origin'] as $value) {
            if (! is_string($value) || ! preg_match('/\A[a-f0-9]{64}\z/', $value)) {
                throw new RuntimeException('installed_state_host_authorization_unavailable');
            }
        }
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = $claims[$field];
        }
        $out['origin'] = ['job_binding_sha256' => $claims['origin']['job_binding_sha256'], 'installation_environment_sha256' => $claims['origin']['installation_environment_sha256']];

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $expected
     */
    private function keys(array $input, array $expected): bool
    {
        $keys = array_keys($input);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);

        return $keys === $expected;
    }
}
