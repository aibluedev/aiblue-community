<?php

namespace Tests\Unit;

use App\Console\Commands\CommunityInstalledState;
use App\Contracts\InstalledExtensionStateReader;
use App\Contracts\InstalledStateHostAdmission;
use App\Platform\AI\PrivateRuntimePackage;
use App\Platform\Modules\InstalledState\InstalledStateAggregator;
use App\Platform\Modules\InstalledState\InstalledStateScope;
use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;
use Closure;
use Illuminate\Config\Repository;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

$reference = getenv('INSTALLED_STATE_REFERENCE_ROOT') ?: __DIR__.'/../../app';
foreach (['Contracts/InstalledExtensionStateReader.php', 'Contracts/InstalledStateScopeAuthority.php', 'Platform/Modules/InstalledState/InstalledStateScope.php', 'Platform/Modules/InstalledState/InstalledStateSnapshot.php'] as $file) {
    require_once $reference.'/'.$file;
}
$authority = getenv('INSTALLED_STATE_AUTHORITY_SOURCE_ROOT') ?: __DIR__.'/../../app';
require_once $authority.'/Contracts/InstalledStateHostAdmission.php';
require_once $authority.'/Platform/Modules/InstalledState/PostgresInstalledStateScopeAuthority.php';
require_once getenv('INSTALLED_STATE_RIGHTS_SOURCE') ?: __DIR__.'/../../app/Platform/Modules/ModuleRights.php';
foreach (['Platform/AI/PrivateRuntimePackage.php', 'Platform/Modules/InstalledState/InstalledStateAggregator.php', 'Console/Commands/CommunityInstalledState.php'] as $file) {
    require_once __DIR__.'/../../app/'.$file;
}

/** Original synthetic fixtures, NOT official Core, grants or commercial acceptance. */
final class InstalledStateRuntimeV2Test extends TestCase
{
    private static PDO $admin;

    private static string $dsn;

    private string $root;

    private Application $app;

    private RuntimeV2Connection $connection;

    private PostgresInstalledStateScopeAuthority $authority;

    /** @var array<string,RuntimeV2Reader> */
    private array $readers;

    public static function setUpBeforeClass(): void
    {
        $socket = getenv('INSTALLED_STATE_TEST_SOCKET');
        if (! is_string($socket) || ! str_starts_with($socket, '/private/tmp/installed-state-pg.') || ! is_dir($socket) || (fileperms($socket) & 0077) !== 0) {
            self::markTestSkipped('Explicit disposable PostgreSQL fixture required.');
        }
        self::$dsn = 'pgsql:host='.$socket.';port=56449;dbname=aiblue_platform_test';
        self::$admin = new PDO(self::$dsn, 'platform_migrator', null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('', self::$admin->query("SELECT current_setting('listen_addresses')")->fetchColumn());
    }

    protected function setUp(): void
    {
        self::$admin->exec('TRUNCATE tenants CASCADE; DELETE FROM official_module_states');
        $this->put('INSERT INTO tenants(id,name) VALUES(?,?)', [self::id(1), 'Synthetic metadata fixture']);
        $this->put('INSERT INTO workspaces(id,tenant_id,name) VALUES(?,?,?)', [self::id(2), self::id(1), 'Synthetic metadata fixture']);
        $this->put("INSERT INTO ai_projects(id,tenant_id,workspace_id,name,brand,created_at,updated_at) VALUES(?,?,?,?,'{}',now(),now())", [self::id(3), self::id(1), self::id(2), 'Synthetic metadata fixture']);
        $this->put('INSERT INTO official_module_states(id,version,active,revision,updated_at) VALUES(?,?,?,?,now()),(?,?,?,?,now())', ['official.fixture', '1.2.3', 'true', self::id(4), 'official.inactive', '0.0.1', 'false', self::id(5)]);
        $this->root = '/private/tmp/installed-state-v2-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/app/bootstrap/cache', 0700, true);
        mkdir($this->root.'/packages', 0700);
        $this->app = new Application($this->root.'/app');
        $this->app->instance('config', new Repository(['ai' => ['installation_id' => self::id(100), 'private_packages_path' => null], 'official_modules' => ['rights' => [], 'rights_directory' => null]]));
        Application::setInstance($this->app);
        $this->connection = new RuntimeV2Connection(new PDO(self::$dsn, 'platform_installed_state', null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]), 'aiblue_platform_test', '', ['driver' => 'pgsql']);
        $admission = new class implements InstalledStateHostAdmission
        {
            public function assertActive(string $installationId): void {} // Explicit fixture only.
        };
        $this->authority = new PostgresInstalledStateScopeAuthority($this->connection, $admission, self::id(100));
        $this->app->instance(PostgresInstalledStateScopeAuthority::class, $this->authority);
        $this->readers = [];
        foreach (['official.fixture', 'official.inactive', 'official.available'] as $id) {
            $this->readers[$id] = new RuntimeV2Reader($id, $this->authority);
        }
    }

    protected function tearDown(): void
    {
        Application::setInstance(null);
        $this->remove($this->root);
    }

    private static function id(int $id): string
    {
        return sprintf('30000000-0000-4000-8000-%012d', $id);
    }

    private function put(string $sql, array $values): void
    {
        $statement = self::$admin->prepare($sql);
        $statement->execute($values);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path.'/'.$entry);
                }
            }
            rmdir($path);
        }
    }

    private function package(string $id = 'fixture-not-official-core', string $version = '0.0.1'): string
    {
        $directory = $this->root.'/packages/'.$id;
        mkdir($directory, 0700);
        $text = 'ORIGINAL SYNTHETIC TEST CONTENT. NOT OFFICIAL CORE. No provider call.';
        $manifest = ['schema_version' => 1, 'id' => $id, 'version' => $version, 'activation' => 'evaluation', 'release_status' => 'evaluation_candidate', 'sha256' => hash('sha256', $text), 'bytes' => strlen($text), 'fixture_notice' => 'Original synthetic metadata fixture, not official Core.'];
        file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        file_put_contents($directory.'/runtime-candidate.md', $text);
        $this->app['config']->set('ai.private_packages_path', $this->root.'/packages');

        return $manifest['sha256'];
    }

    private function observe(?array $readers = null): array
    {
        return (new InstalledStateAggregator($readers ?? $this->readers))->observeRuntime($this->authority);
    }

    private function failure(?array $readers = null): void
    {
        try {
            $this->observe($readers);
            self::fail('Expected inventory failure.');
        } catch (Throwable $failure) {
            self::assertNotSame('Expected inventory failure.', $failure->getMessage());
        }
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertFalse($this->connection->getPdo()->inTransaction());
    }

    public function test_runtime_dto_exact_metadata_active_bool_and_unused_available_reader(): void
    {
        $digest = $this->package();
        file_put_contents($this->app->getCachedConfigPath(), '<?php return ["synthetic_fixture"=>true];');
        $this->readers['official.available']->fail = true;
        $state = $this->observe();
        self::assertSame(['schema', 'installation_id', 'core_packages', 'extensions', 'preservation_targets'], array_keys($state));
        self::assertSame('aiblue.community-installed-state.v2', $state['schema']);
        self::assertSame(self::id(100), $state['installation_id']);
        self::assertSame(['fixture-not-official-core@0.0.1' => $digest], (array) $state['core_packages']);
        $extensions = (array) $state['extensions'];
        self::assertSame(['official.fixture', 'official.inactive'], array_keys($extensions));
        self::assertSame(['version', 'active', 'revision', 'configuration_sha256', 'rights_sha256'], array_keys($extensions['official.fixture']));
        self::assertSame('1.2.3', $extensions['official.fixture']['version']);
        self::assertTrue($extensions['official.fixture']['active']);
        self::assertFalse($extensions['official.inactive']['active']);
        self::assertSame(self::id(4), $extensions['official.fixture']['revision']);
        self::assertSame(0, $this->readers['official.available']->calls);
        self::assertSame(4, $this->readers['official.fixture']->calls);
        self::assertCount(2, $state['preservation_targets']);
        self::assertContains(['container_path' => realpath($this->root.'/packages'), 'kind' => 'directory', 'purpose' => 'private-core-state'], $state['preservation_targets']);
        self::assertContains(['container_path' => realpath($this->app->getCachedConfigPath()), 'kind' => 'file', 'purpose' => 'application-config-cache'], $state['preservation_targets']);
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('ORIGINAL SYNTHETIC', $json);
        self::assertStringNotContainsString('instructions', $json);
    }

    public function test_clean_community_core_and_extensions_are_empty_objects_without_inferring_installation(): void
    {
        self::$admin->exec('DELETE FROM official_module_states');
        foreach ($this->readers as $reader) {
            $reader->fail = true;
        }
        foreach ([null, ''] as $unconfigured) {
            foreach (['private_packages_path', 'owner_evaluation_proof_path', 'core_pilot_authorization_path', 'core_license_directory', 'core_premium_grant_path', 'core_auto_policy_path'] as $key) {
                $this->app['config']->set('ai.'.$key, $unconfigured);
            }
            $state = $this->observe();
            self::assertSame('{}', json_encode($state['core_packages']));
            self::assertSame('{}', json_encode($state['extensions']));
            self::assertSame([], $state['preservation_targets']);
            foreach ($this->readers as $reader) {
                self::assertSame(0, $reader->calls);
            }
        }
    }

    public function test_db_and_snapshot_sets_are_exact_and_missing_reader_fails_before_reads(): void
    {
        $this->failure([$this->readers['official.fixture']]);
        self::assertSame(0, $this->readers['official.fixture']->calls);
        foreach ([fn ($rows) => array_slice($rows, 1), fn ($rows) => [...$rows, clone $rows[0]]] as $fault) {
            $this->connection->stateFault = $fault;
            $this->failure();
            self::assertSame(0, $this->readers['official.fixture']->calls);
        }
        $this->connection->stateFault = static fn ($rows) => array_reverse($rows);
        self::assertSame(['official.fixture', 'official.inactive'], array_keys((array) $this->observe()['extensions']));
    }

    public function test_actual_rows_are_strictly_typed_not_string_false_or_unknown_versions(): void
    {
        foreach (['01.2.3', '1.0.0-beta', '1.2', '1000000000.0.0'] as $version) {
            $this->put('UPDATE official_module_states SET version=? WHERE id=?', [$version, 'official.fixture']);
            $this->failure();
            self::assertSame(0, $this->readers['official.fixture']->calls);
        }
        $this->put('UPDATE official_module_states SET version=? WHERE id=?', ['1.2.3', 'official.fixture']);
        foreach (['false', '0', true, null] as $active) {
            $this->connection->stateFault = static function ($rows) use ($active) {
                $rows[0]->active = $active;

                return $rows;
            };
            $this->failure();
        }
        $this->connection->stateFault = static function ($rows) {
            $rows[0]->revision = 'not-a-uuid';

            return $rows;
        };
        $this->failure();
    }

    public function test_explicit_colocated_state_is_preserved_and_multiple_purposes_are_not_dropped(): void
    {
        $this->package();
        $stateFile = $this->root.'/packages/grant.json';
        file_put_contents($stateFile, 'INERT SYNTHETIC STATE, NOT A GRANT OR LICENSE');
        $this->app['config']->set('ai.core_premium_grant_path', $stateFile);
        $this->app['config']->set('ai.owner_evaluation_proof_path', $stateFile);
        $this->app['config']->set('official_modules.rights', ['official.fixture' => $stateFile]);
        $state = $this->observe();
        $targets = array_values(array_filter($state['preservation_targets'], fn ($target) => $target['container_path'] === $stateFile));
        self::assertCount(2, $targets);
        self::assertSame(['module-rights', 'private-core-state'], array_column($targets, 'purpose'));
        self::assertSame('INERT SYNTHETIC STATE, NOT A GRANT OR LICENSE', file_get_contents($stateFile));
    }

    public function test_configured_missing_malformed_symlinked_storage_is_never_hidden_by_empty_core(): void
    {
        self::$admin->exec('DELETE FROM official_module_states');
        foreach ([$this->root.'/missing', false, [], $this->root.'/app'] as $configured) {
            $this->app['config']->set('ai.private_packages_path', $configured);
            $this->failure();
        }
        $this->package();
        file_put_contents($this->root.'/packages/unknown.json', 'NOT A PACKAGE');
        $this->failure();
        unlink($this->root.'/packages/unknown.json');
        symlink($this->root.'/packages', $this->root.'/link');
        $this->app['config']->set('ai.private_packages_path', $this->root.'/link');
        $this->failure();
        $this->app['config']->set('ai.private_packages_path', $this->root.'/packages');
        symlink($this->root.'/packages/fixture-not-official-core', $this->root.'/packages/link-package');
        $this->failure();
    }

    public function test_package_metadata_malformed_hash_ambiguous_key_or_excess_inventory_fails_closed(): void
    {
        $this->package();
        $file = $this->root.'/packages/fixture-not-official-core/manifest.json';
        $manifest = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        foreach ([['version' => ''], ['version' => '0.0.1@other'], ['sha256' => str_repeat('0', 64)], ['id' => 'different-id']] as $change) {
            file_put_contents($file, json_encode([...$manifest, ...$change], JSON_THROW_ON_ERROR));
            $this->failure();
        }
        file_put_contents($file, json_encode($manifest, JSON_THROW_ON_ERROR));
        for ($index = 1; $index <= 256; $index++) {
            $this->package('fixture-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT));
        }
        $this->failure();
    }

    public function test_core_projection_requires_active_installation_scope_and_command_never_exports_partial_state(): void
    {
        $this->package();
        try {
            (new PrivateRuntimePackage)->preservationInventory(new InstalledStateScope(self::id(100)));
            self::fail('Inactive projection accepted.');
        } catch (RuntimeException $e) {
            self::assertSame('installed_state_snapshot_inactive', $e->getMessage());
        }
        $this->authority->readSnapshot(function () {
            try {
                (new PrivateRuntimePackage)->preservationInventory(new InstalledStateScope(self::id(100), self::id(1)));
                self::fail('Tenant projection accepted.');
            } catch (RuntimeException $e) {
                self::assertSame('installed_state_installation_scope_required', $e->getMessage());
            }
        });
        foreach ($this->readers as $id => $reader) {
            $this->app->instance('runtime-test-'.$id, $reader);
            $this->app->tag('runtime-test-'.$id, 'installed-extension-state-readers');
        }
        $command = new CommunityInstalledState;
        $output = new BufferedOutput;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
        self::assertSame(0, $command->handle());
        self::assertSame('aiblue.community-installed-state.v2', json_decode(trim($output->fetch()), true, flags: JSON_THROW_ON_ERROR)['schema']);
        $this->readers['official.fixture']->fail = true;
        self::assertSame(1, $command->handle());
        self::assertSame('{"schema":"aiblue.community-installed-state.v2","error":"installed_state_unavailable"}', trim($output->fetch()));
    }
}

/** Real query results, fault-injected only after the exact runtime metadata SELECT. */
final class RuntimeV2Connection extends PostgresConnection
{
    public ?Closure $stateFault = null;

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $rows = parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        if ($this->stateFault !== null && str_contains($query, 'active::int AS active') && str_contains($query, 'FROM public.official_module_states')) {
            $rows = ($this->stateFault)($rows);
        }

        return $rows;
    }
}

final class RuntimeV2Reader implements InstalledExtensionStateReader
{
    public int $calls = 0;

    public bool $fail = false;

    public function __construct(private string $id, private PostgresInstalledStateScopeAuthority $authority) {}

    public function moduleId(): string
    {
        return $this->id;
    }

    public function read(InstalledStateScope $scope): array
    {
        $this->authority->assertActiveScope($scope);
        $this->calls++;
        if ($this->fail) {
            throw new RuntimeException('SYNTHETIC PRIVATE ERROR: never export instruction/rights content');
        }

        return ['configuration_sha256' => hash('sha256', 'configuration-'.$scope->key()), 'rights_sha256' => hash('sha256', 'rights-'.$scope->key())];
    }
}
