<?php

namespace App\Providers;

use App\Contracts\InstalledStateHostAdmission;
use App\Contracts\InstalledStateScopeAuthority;
use App\Platform\Modules\InstalledState\HostInstalledStateAdmission;
use App\Platform\Modules\InstalledState\InstalledStateScope;
use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\ServiceProvider;
use PDO;
use RuntimeException;
use Throwable;

/** Lazy local-command binding; no credential read or database connection at HTTP bootstrap. */
final class InstalledStateServiceProvider extends ServiceProvider
{
    private const PASSWORD_FILE = '/run/aiblue-updates/installed-state-db-password';

    public function register(): void
    {
        $this->app->singleton(InstalledStateHostAdmission::class, HostInstalledStateAdmission::class);
        $this->app->singleton(PostgresInstalledStateScopeAuthority::class, function ($app) {
            if (PHP_SAPI !== 'cli' || ! $app->runningInConsole()) {
                throw new RuntimeException('installed_state_connection_unavailable');
            }
            $password = null;
            $private = [];
            try {
                $installation = $app['config']->get('ai.installation_id');
                if (! is_string($installation)) {
                    throw new RuntimeException('installed_state_connection_unavailable');
                }
                new InstalledStateScope($installation);
                $admission = $app->make(InstalledStateHostAdmission::class);
                $admission->assertActive($installation);
                $configuration = $this->connectionConfiguration($app['config']->get('database.connections.pgsql'));
                $password = $admission instanceof HostInstalledStateAdmission ? $admission->takeDatabasePassword() : null;
                $password ??= $this->password();
                $private = [...$configuration, 'password' => $password];
                // File access is bounded, but a capability may expire/revoke during it.
                // Revalidate before the connector can open a database connection.
                $admission->assertActive($installation);
                $pdo = $app->make(PostgresConnector::class)->connect($private);
                $connection = new PostgresConnection($pdo, $configuration['database'], '', $configuration);

                return new PostgresInstalledStateScopeAuthority($connection, $admission, $installation);
            } catch (Throwable) {
                // No chained PDO/host exception: credentials, paths and transport details
                // must never enter the command's fixed failure response or diagnostics.
                throw new RuntimeException('installed_state_connection_unavailable');
            } finally {
                unset($private['password'], $password);
            }
        });
        $this->app->alias(PostgresInstalledStateScopeAuthority::class, InstalledStateScopeAuthority::class);
    }

    /** @return array<string,mixed> */
    private function connectionConfiguration(mixed $source): array
    {
        if (! is_array($source) || ($source['driver'] ?? null) !== 'pgsql'
            || ! is_string($source['host'] ?? null) || $source['host'] === ''
            || ! is_string($source['database'] ?? null) || $source['database'] === '') {
            throw new RuntimeException('installed_state_connection_unavailable');
        }
        if (isset($source['port']) && ((! is_int($source['port']) && ! is_string($source['port']))
            || ! ctype_digit((string) $source['port']) || (int) $source['port'] < 1 || (int) $source['port'] > 65535)) {
            throw new RuntimeException('installed_state_connection_unavailable');
        }
        foreach (['sslmode', 'sslcert', 'sslkey', 'sslrootcert'] as $field) {
            if (isset($source[$field]) && ! is_string($source[$field])) {
                throw new RuntimeException('installed_state_connection_unavailable');
            }
        }
        // No DB_URL, runtime/migrator credentials, replica/read/write endpoints,
        // pooling, alternate database or arbitrary server/PDO options are inherited.
        $configuration = array_intersect_key($source, array_flip(['host', 'port', 'database', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert']));

        return [...$configuration,
            'driver' => 'pgsql',
            'name' => 'installed_state',
            'username' => PostgresInstalledStateScopeAuthority::ROLE,
            'charset' => 'utf8',
            'timezone' => 'UTC',
            'search_path' => 'public',
            'application_name' => 'aiblue-installed-state',
            'server_options' => ['default_transaction_read_only' => 'on', 'row_security' => 'on'],
            'options' => [PDO::ATTR_PERSISTENT => false],
        ];
    }

    /**
     * @param  resource  $handle
     * @return array<array-key, int>|false
     *
     * @phpstan-impure Reads current OS descriptor metadata on every call.
     */
    private function handleStat($handle): array|false
    {
        return @fstat($handle);
    }

    private function password(): string
    {
        clearstatcache(true, dirname(self::PASSWORD_FILE));
        clearstatcache(true, self::PASSWORD_FILE);
        $directory = @lstat(dirname(self::PASSWORD_FILE));
        $before = @lstat(self::PASSWORD_FILE);
        if (! is_array($directory) || $directory['uid'] !== 0 || ($directory['mode'] & 0170000) !== 0040000
            || ($directory['mode'] & 0022) !== 0 || ! $this->validFile($before)) {
            throw new RuntimeException('installed_state_connection_unavailable');
        }
        $handle = @fopen(self::PASSWORD_FILE, 'rb');
        if (! is_resource($handle)) {
            throw new RuntimeException('installed_state_connection_unavailable');
        }
        try {
            $opened = $this->handleStat($handle);
            if (! $this->sameFile($before, $opened)) {
                throw new RuntimeException('installed_state_connection_unavailable');
            }
            $value = @stream_get_contents($handle, 129);
            clearstatcache(true, self::PASSWORD_FILE);
            if (! is_string($value) || strlen($value) > 128 || ! preg_match('/\A[a-f0-9]{64}\n?\z/', $value)
                || ! $this->sameFile($before, $this->handleStat($handle)) || ! $this->sameFile($before, @lstat(self::PASSWORD_FILE))) {
                throw new RuntimeException('installed_state_connection_unavailable');
            }

            return rtrim($value, "\n");
        } finally {
            fclose($handle);
        }
    }

    /** @phpstan-assert-if-true array<array-key, int> $info */
    private function validFile(mixed $info): bool
    {
        return is_array($info) && $info['uid'] === 0 && ($info['mode'] & 0170000) === 0100000
            && in_array($info['mode'] & 07777, [0400, 0640], true) && $info['size'] >= 64 && $info['size'] <= 128;
    }

    /** @param array<array-key,int> $before */
    private function sameFile(array $before, mixed $after): bool
    {
        if (! $this->validFile($after)) {
            return false;
        }
        foreach (['dev', 'ino', 'uid', 'mode', 'size', 'mtime', 'ctime'] as $field) {
            if ($before[$field] !== $after[$field]) {
                return false;
            }
        }

        return true;
    }
}
