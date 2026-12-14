<?php

namespace App\Providers {
    use Tests\Unit\InstalledStateProviderFilesystem;

    // Namespace-only fixture overrides. Outside this explicit fixture they delegate unchanged.
    function lstat(string $path): array|false
    {
        return InstalledStateProviderFilesystem::$active
            ? InstalledStateProviderFilesystem::stat($path) : \lstat($path);
    }

    function fopen(string $path, string $mode, bool $includePath = false, mixed $context = null): mixed
    {
        if (! InstalledStateProviderFilesystem::$active) {
            return $context === null ? \fopen($path, $mode, $includePath) : \fopen($path, $mode, $includePath, $context);
        }
        if ($path !== '/run/aiblue-updates/installed-state-db-password' || $mode !== 'rb') {
            throw new \RuntimeException('Fixture refused writable or unexpected credential path.');
        }
        InstalledStateProviderFilesystem::$events[] = 'open';
        if (! InstalledStateProviderFilesystem::$open) {
            return false;
        }
        $handle = \fopen('php://temp', 'w+b');
        \fwrite($handle, InstalledStateProviderFilesystem::$contents);
        \rewind($handle);

        return $handle;
    }

    function fstat(mixed $handle): array|false
    {
        if (! InstalledStateProviderFilesystem::$active) {
            return \fstat($handle);
        }
        InstalledStateProviderFilesystem::$events[] = 'fstat';

        return InstalledStateProviderFilesystem::$openedInfo ?? InstalledStateProviderFilesystem::$file;
    }

    function stream_get_contents(mixed $handle, ?int $length = null, int $offset = -1): string|false
    {
        if (InstalledStateProviderFilesystem::$active) {
            InstalledStateProviderFilesystem::$events[] = 'read:'.$length;
        }

        return \stream_get_contents($handle, $length, $offset);
    }

    function fclose(mixed $handle): bool
    {
        if (InstalledStateProviderFilesystem::$active) {
            InstalledStateProviderFilesystem::$events[] = 'close';
        }

        return \fclose($handle);
    }
}

namespace Tests\Unit {
    use App\Console\Commands\CommunityInstalledState;
    use App\Contracts\InstalledStateHostAdmission;
    use App\Contracts\InstalledStateScopeAuthority;
    use App\Platform\Modules\InstalledState\HostInstalledStateAdmission;
    use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;
    use App\Providers\InstalledStateServiceProvider;
    use Illuminate\Config\Repository;
    use Illuminate\Console\OutputStyle;
    use Illuminate\Database\Connectors\PostgresConnector;
    use Illuminate\Foundation\Application;
    use PDO;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;
    use RuntimeException;
    use Symfony\Component\Console\Input\ArrayInput;
    use Symfony\Component\Console\Output\BufferedOutput;

    $reference = getenv('INSTALLED_STATE_REFERENCE_ROOT') ?: __DIR__.'/../../app';
    foreach (['Contracts/InstalledStateScopeAuthority.php', 'Platform/Modules/InstalledState/InstalledStateScope.php', 'Platform/Modules/InstalledState/InstalledStateSnapshot.php'] as $file) {
        require_once $reference.'/'.$file;
    }
    $authority = getenv('INSTALLED_STATE_AUTHORITY_SOURCE_ROOT') ?: __DIR__.'/../../app';
    require_once $authority.'/Contracts/InstalledStateHostAdmission.php';
    require_once $authority.'/Platform/Modules/InstalledState/PostgresInstalledStateScopeAuthority.php';
    require_once getenv('INSTALLED_STATE_HOST_CLIENT_SOURCE') ?: __DIR__.'/../../app/Platform/Modules/InstalledState/HostInstalledStateAdmission.php';
    require_once __DIR__.'/../../app/Providers/InstalledStateServiceProvider.php';

    final class InstalledStateServiceProviderTest extends TestCase
    {
        private InstalledStateProviderApplication $application;

        private InstalledStateProviderAdmission $admission;

        private InstalledStateProviderConnector $connector;

        protected function setUp(): void
        {
            InstalledStateProviderFilesystem::reset();
            $this->application = new InstalledStateProviderApplication;
            $this->application->instance('config', new Repository([
                'ai' => ['installation_id' => '10000000-0000-4000-8000-000000000100'],
                'database' => ['connections' => ['pgsql' => [
                    'driver' => 'pgsql', 'host' => 'same-approved-db', 'port' => '5432', 'database' => 'same-approved-database',
                    'username' => 'platform_migrator', 'password' => 'ordinary-fixture-password',
                    'url' => 'pgsql://forbidden-url', 'user' => 'forbidden-user', 'read' => ['host' => 'replica'], 'write' => ['host' => 'writer'],
                    'connect_via_database' => 'other-database', 'connect_via_port' => 9999,
                    'server_options' => ['role' => 'platform_migrator'], 'options' => [PDO::ATTR_PERSISTENT => true],
                    'application_name' => 'other-client', 'sslmode' => 'verify-full', 'sslrootcert' => '/existing/root.crt',
                    'sslcert' => '/existing/client.crt', 'sslkey' => '/existing/client.key',
                ]]],
            ]));
            Application::setInstance($this->application);
            (new InstalledStateServiceProvider($this->application))->register();
            $this->admission = new InstalledStateProviderAdmission;
            $this->connector = new InstalledStateProviderConnector;
            $this->application->instance(InstalledStateHostAdmission::class, $this->admission);
            $this->application->instance(PostgresConnector::class, $this->connector);
        }

        protected function tearDown(): void
        {
            InstalledStateProviderFilesystem::$active = false;
            Application::setInstance(null);
        }

        private function unavailable(): RuntimeException
        {
            try {
                $this->application->make(PostgresInstalledStateScopeAuthority::class);
                self::fail('Expected fail-closed factory.');
            } catch (RuntimeException $error) {
                self::assertSame('installed_state_connection_unavailable', $error->getMessage());
                self::assertNull($error->getPrevious());

                return $error;
            }
        }

        public function test_register_is_lazy_and_http_resolution_never_reads_a_secret_or_opens_a_database(): void
        {
            self::assertSame([], InstalledStateProviderFilesystem::$events);
            self::assertSame(0, $this->connector->calls);
            $this->application->console = false;
            $this->unavailable();
            self::assertSame([], InstalledStateProviderFilesystem::$events);
            self::assertSame(0, $this->admission->checks);
            self::assertSame(0, $this->connector->calls);
        }

        public function test_actual_host_client_is_a_lazy_singleton_without_io(): void
        {
            $application = new InstalledStateProviderApplication;
            (new InstalledStateServiceProvider($application))->register();
            $first = $application->make(InstalledStateHostAdmission::class);
            self::assertInstanceOf(HostInstalledStateAdmission::class, $first);
            self::assertSame($first, $application->make(InstalledStateHostAdmission::class));
            self::assertSame([], InstalledStateProviderFilesystem::$events);
        }

        public function test_one_instance_alias_and_fixed_private_connection_use_no_app_credentials_or_replica_configuration(): void
        {
            $authority = $this->application->make(PostgresInstalledStateScopeAuthority::class);
            self::assertSame($authority, $this->application->make(InstalledStateScopeAuthority::class));
            self::assertSame($authority, $this->application->make(PostgresInstalledStateScopeAuthority::class));
            self::assertSame(1, $this->connector->calls);
            self::assertSame(2, $this->admission->checks);
            $private = $this->connector->configuration;
            self::assertSame(PostgresInstalledStateScopeAuthority::ROLE, $private['username']);
            self::assertSame(str_repeat('a', 64), $private['password']); // Synthetic fixture, never a real credential.
            self::assertSame('same-approved-db', $private['host']);
            self::assertSame('same-approved-database', $private['database']);
            self::assertSame('verify-full', $private['sslmode']);
            self::assertSame('/existing/client.key', $private['sslkey']);
            self::assertSame('aiblue-installed-state', $private['application_name']);
            self::assertSame(['default_transaction_read_only' => 'on', 'row_security' => 'on'], $private['server_options']);
            self::assertSame([PDO::ATTR_PERSISTENT => false], $private['options']);
            foreach (['url', 'user', 'read', 'write', 'connect_via_database', 'connect_via_port'] as $forbidden) {
                self::assertArrayNotHasKey($forbidden, $private);
            }
            $connection = (new ReflectionProperty($authority, 'connection'))->getValue($authority);
            self::assertSame('', $connection->getTablePrefix());
            self::assertSame('installed_state', $connection->getName());
            self::assertSame('same-approved-database', $connection->getDatabaseName());
            self::assertArrayNotHasKey('password', $connection->getConfig());
            self::assertStringNotContainsString(str_repeat('a', 64), json_encode($connection->getConfig(), JSON_THROW_ON_ERROR));
            self::assertSame('ordinary-fixture-password', $this->application['config']->get('database.connections.pgsql.password'));
            self::assertSame('admission', InstalledStateProviderFilesystem::$events[0]);
            self::assertSame('connect', end(InstalledStateProviderFilesystem::$events));
            self::assertContains('close', InstalledStateProviderFilesystem::$events);
        }

        public function test_denied_host_prevents_file_access_and_revocation_before_connect_prevents_database_access(): void
        {
            $this->admission->failAt = 1;
            $this->unavailable();
            self::assertSame(['admission'], InstalledStateProviderFilesystem::$events);
            self::assertSame(0, $this->connector->calls);
            InstalledStateProviderFilesystem::reset();
            $this->admission->checks = 0;
            $this->admission->failAt = 2;
            $this->unavailable();
            self::assertSame(0, $this->connector->calls);
            self::assertContains('read:129', InstalledStateProviderFilesystem::$events);
            self::assertContains('close', InstalledStateProviderFilesystem::$events);
        }

        public function test_file_absence_type_uid_modes_bounds_and_directory_write_permissions_fail_closed(): void
        {
            $cases = [false];
            foreach ([['uid' => 82], ['mode' => 0120400], ['mode' => 0100644], ['mode' => 0100660], ['mode' => 01002400], ['size' => 129], ['size' => 63]] as $change) {
                $cases[] = [...InstalledStateProviderFilesystem::$file, ...$change];
            }
            foreach ($cases as $file) {
                InstalledStateProviderFilesystem::$file = $file;
                $this->unavailable();
                self::assertSame(0, $this->connector->calls);
                InstalledStateProviderFilesystem::reset();
            }
            foreach ([['uid' => 82], ['mode' => 0040770], ['mode' => 0120755]] as $change) {
                InstalledStateProviderFilesystem::$directory = [...InstalledStateProviderFilesystem::$directory, ...$change];
                $this->unavailable();
                self::assertSame(0, $this->connector->calls);
                InstalledStateProviderFilesystem::reset();
            }
        }

        public function test_open_failure_file_replacement_and_malformed_contents_fail_without_connecting(): void
        {
            InstalledStateProviderFilesystem::$open = false;
            $this->unavailable();
            InstalledStateProviderFilesystem::reset();
            InstalledStateProviderFilesystem::$openedInfo = [...InstalledStateProviderFilesystem::$file, 'ino' => 99];
            $this->unavailable();
            self::assertContains('close', InstalledStateProviderFilesystem::$events);
            InstalledStateProviderFilesystem::reset();
            InstalledStateProviderFilesystem::$changedPath = [...InstalledStateProviderFilesystem::$file, 'mode' => 0120400];
            $this->unavailable();
            foreach ([str_repeat('g', 64), str_repeat('a', 63), str_repeat('a', 64)."\n\n", str_repeat('a', 129), str_repeat('a', 64)."\0"] as $contents) {
                InstalledStateProviderFilesystem::reset();
                InstalledStateProviderFilesystem::$contents = $contents;
                $this->unavailable();
                self::assertContains('close', InstalledStateProviderFilesystem::$events);
                self::assertSame(0, $this->connector->calls);
            }
        }

        public function test_root_0400_or_0640_and_single_newline_are_accepted_by_metadata_fixture_only(): void
        {
            InstalledStateProviderFilesystem::$file['mode'] = 0100400;
            InstalledStateProviderFilesystem::$file['size'] = 65;
            InstalledStateProviderFilesystem::$contents .= "\n";
            self::assertInstanceOf(PostgresInstalledStateScopeAuthority::class, $this->application->make(InstalledStateScopeAuthority::class));
            self::assertSame(str_repeat('a', 64), $this->connector->configuration['password']);
        }

        public function test_bad_installation_or_database_configuration_never_reads_private_credentials(): void
        {
            $this->application['config']->set('ai.installation_id', 'not-an-installation');
            $this->unavailable();
            self::assertSame([], InstalledStateProviderFilesystem::$events);
            $this->application['config']->set('ai.installation_id', '10000000-0000-4000-8000-000000000100');
            $this->application['config']->set('database.connections.pgsql.driver', 'mysql');
            $this->unavailable();
            self::assertSame(['admission'], InstalledStateProviderFilesystem::$events);
            self::assertSame(0, $this->connector->calls);
            $this->application['config']->set('database.connections.pgsql.driver', 'pgsql');
            foreach ([['port', '5432;user=other'], ['sslkey', ['not-a-path']]] as [$field, $value]) {
                InstalledStateProviderFilesystem::reset();
                $original = $this->application['config']->get('database.connections.pgsql.'.$field);
                $this->application['config']->set('database.connections.pgsql.'.$field, $value);
                $this->unavailable();
                self::assertSame(['admission'], InstalledStateProviderFilesystem::$events);
                self::assertSame(0, $this->connector->calls);
                $this->application['config']->set('database.connections.pgsql.'.$field, $original);
            }
        }

        public function test_connector_exception_drops_sensitive_details_and_never_falls_back(): void
        {
            $this->connector->fail = true;
            $error = $this->unavailable();
            self::assertStringNotContainsString(str_repeat('a', 64), (string) $error);
            self::assertSame(1, $this->connector->calls);
            self::assertFalse($this->application->bound('db'));
        }

        public function test_missing_secret_produces_only_the_commands_existing_fixed_failure_json(): void
        {
            InstalledStateProviderFilesystem::$file = false;
            $command = new CommunityInstalledState;
            $output = new BufferedOutput;
            $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
            self::assertSame(1, $command->handle());
            self::assertSame('{"schema":"aiblue.community-installed-state.v2","error":"installed_state_unavailable"}', trim($output->fetch()));
            self::assertSame(0, $this->connector->calls);
        }
    }

    final class InstalledStateProviderApplication extends Application
    {
        public bool $console = true;

        public function runningInConsole(): bool
        {
            return $this->console;
        }
    }

    final class InstalledStateProviderAdmission implements InstalledStateHostAdmission
    {
        public int $checks = 0;

        public ?int $failAt = null;

        public function assertActive(string $installationId): void
        {
            InstalledStateProviderFilesystem::$events[] = 'admission';
            $this->checks++;
            if ($this->checks === $this->failAt) {
                throw new RuntimeException('fixture host rejection');
            }
        }
    }

    final class InstalledStateProviderConnector extends PostgresConnector
    {
        public int $calls = 0;

        public array $configuration = [];

        public bool $fail = false;

        public function connect(array $config): PDO
        {
            InstalledStateProviderFilesystem::$events[] = 'connect';
            $this->calls++;
            $this->configuration = $config;
            if ($this->fail) {
                throw new RuntimeException('Fixture connector sensitive detail '.$config['password']);
            }

            return new InstalledStateProviderPDO;
        }
    }

    final class InstalledStateProviderPDO extends PDO
    {
        public function __construct() {} // No native connection; real PG is separately qualified.
    }

    final class InstalledStateProviderFilesystem
    {
        public static bool $active = false;

        public static array $events = [];

        public static array|false $file;

        public static array $directory;

        public static ?array $openedInfo = null;

        public static ?array $changedPath = null;

        public static bool $open = true;

        public static string $contents;

        private static int $fileStats = 0;

        public static function reset(): void
        {
            self::$active = true;
            self::$events = [];
            self::$file = ['uid' => 0, 'mode' => 0100640, 'size' => 64, 'dev' => 1, 'ino' => 2, 'mtime' => 1, 'ctime' => 1];
            self::$directory = ['uid' => 0, 'mode' => 0040750];
            self::$openedInfo = null;
            self::$changedPath = null;
            self::$open = true;
            self::$contents = str_repeat('a', 64); // Deliberately nonrandom synthetic fixture only.
            self::$fileStats = 0;
        }

        public static function stat(string $path): array|false
        {
            if ($path === '/run/aiblue-updates') {
                self::$events[] = 'directory';

                return self::$directory;
            }
            if ($path !== '/run/aiblue-updates/installed-state-db-password') {
                throw new RuntimeException('Fixture refused unexpected path.');
            }
            self::$events[] = 'file';
            self::$fileStats++;

            return self::$fileStats > 1 && self::$changedPath !== null ? self::$changedPath : self::$file;
        }
    }
}
