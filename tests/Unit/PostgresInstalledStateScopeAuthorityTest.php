<?php

namespace Tests\Unit;

use App\Contracts\InstalledStateHostAdmission;
use App\Platform\Modules\InstalledState\InstalledStateScope;
use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

$reference = getenv('INSTALLED_STATE_REFERENCE_ROOT') ?: __DIR__.'/../../app';
foreach (['Contracts/InstalledStateScopeAuthority.php', 'Platform/Modules/InstalledState/InstalledStateScope.php', 'Platform/Modules/InstalledState/InstalledStateSnapshot.php'] as $file) {
    require_once $reference.'/'.$file;
}
require_once __DIR__.'/../../app/Contracts/InstalledStateHostAdmission.php';
require_once __DIR__.'/../../app/Platform/Modules/InstalledState/PostgresInstalledStateScopeAuthority.php';

/** Existing public migrations, real PostgreSQL/RLS, no application identity/session. */
final class PostgresInstalledStateScopeAuthorityTest extends TestCase
{
    private static PDO $admin;

    private static string $dsn;

    private PostgresConnection $connection;

    private InstalledStateFixtureAdmission $admission;

    private PostgresInstalledStateScopeAuthority $authority;

    public static function setUpBeforeClass(): void
    {
        $socket = getenv('INSTALLED_STATE_TEST_SOCKET');
        if (! is_string($socket) || ! str_starts_with($socket, '/private/tmp/installed-state-pg.') || ! is_dir($socket) || (fileperms($socket) & 0077) !== 0) {
            self::markTestSkipped('Explicit owner-only disposable PostgreSQL fixture required.');
        }
        self::$dsn = 'pgsql:host='.$socket.';port=56449;dbname=aiblue_platform_test';
        self::$admin = self::pdo('platform_migrator');
        $state = self::$admin->query("SELECT current_database() AS db,current_setting('listen_addresses') AS listeners")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('aiblue_platform_test', $state['db']);
        self::assertSame('', $state['listeners']);
    }

    protected function setUp(): void
    {
        self::$admin->exec('TRUNCATE public.tenants CASCADE');
        self::$admin->exec('DELETE FROM public.official_module_states');
        $this->put('INSERT INTO tenants(id,name) VALUES(?,?),(?,?),(?,?)', [self::id(1), 'One', self::id(2), 'Two', self::id(3), 'No workspace']);
        $this->put('INSERT INTO workspaces(id,tenant_id,name) VALUES(?,?,?),(?,?,?)', [self::id(11), self::id(1), 'One', self::id(12), self::id(2), 'Two']);
        foreach ([[21, 1, 11], [22, 1, 11], [23, 2, 12]] as [$project, $tenant, $workspace]) {
            $this->put("INSERT INTO ai_projects(id,tenant_id,workspace_id,name,brand,created_at,updated_at,archived_at) VALUES(?,?,?,?,'{}',now(),now(),?)", [self::id($project), self::id($tenant), self::id($workspace), 'Fixture', $project === 22 ? '2026-01-01' : null]);
        }
        $this->put('INSERT INTO official_module_states(id,version,active,revision,updated_at) VALUES(?,?,?,?,now()),(?,?,?,?,now())', ['official.fixture', '1.0.0', 'true', self::id(40), 'official.inactive', '0.9.0', 'false', self::id(41)]);
        $this->admission = new InstalledStateFixtureAdmission;
        $this->connection = $this->connection();
        $this->authority = new PostgresInstalledStateScopeAuthority($this->connection, $this->admission, self::id(100));
    }

    private static function pdo(string $role): PDO
    {
        return new PDO(self::$dsn, $role, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function connection(string $role = 'platform_installed_state'): PostgresConnection
    {
        return new PostgresConnection(self::pdo($role), 'aiblue_platform_test', '', ['driver' => 'pgsql']);
    }

    private static function id(int $id): string
    {
        return sprintf('10000000-0000-4000-8000-%012d', $id);
    }

    private function put(string $sql, array $bindings): void
    {
        $statement = self::$admin->prepare($sql);
        $statement->execute($bindings);
    }

    private function denied(callable $action, ?string $code = null): void
    {
        try {
            $action();
            self::fail('Expected fail-closed denial.');
        } catch (RuntimeException $failure) {
            if ($code !== null) {
                self::assertSame($code, $failure->getMessage());
            } else {
                self::assertStringStartsWith('installed_state_', $failure->getMessage());
            }
        }
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertFalse($this->connection->getPdo()->inTransaction());
    }

    public function test_complete_scopes_inactive_modules_and_no_actor_with_one_repeatable_read_snapshot(): void
    {
        $count = $this->authority->readSnapshot(function ($snapshot) {
            self::assertCount(9, $snapshot->scopes);
            self::assertSame(['official.fixture', 'official.inactive'], $snapshot->moduleIds);
            $db = $this->authority->readConnection();
            self::assertSame($this->connection, $db);
            self::assertSame('repeatable read', $db->selectOne("SELECT current_setting('transaction_isolation') AS v")->v);
            self::assertSame('on', $db->selectOne("SELECT current_setting('transaction_read_only') AS v")->v);
            self::assertEmpty($db->selectOne("SELECT current_setting('platform.user_id',true) AS v")->v);
            self::assertEmpty($db->selectOne("SELECT current_setting('platform.tenant_id',true) AS v")->v);
            foreach ($snapshot->scopes as $scope) {
                $this->authority->assertActiveScope($scope);
            }
            self::assertCount(3, $db->select('SELECT id FROM public.ai_projects'));
            $this->put('INSERT INTO tenants(id,name) VALUES(?,?)', [self::id(4), 'Concurrent commit']);
            self::assertCount(3, $db->select('SELECT id FROM public.tenants'));

            return count($snapshot->scopes);
        });
        self::assertSame(9, $count);
        self::assertSame(4, (int) self::$admin->query('SELECT count(*) FROM tenants')->fetchColumn());
        self::assertSame(1, $this->admission->initialGrants); // Repeated active checks never consume.
        self::assertGreaterThan(9, $this->admission->checks);
        $this->denied(fn () => $this->authority->readConnection(), 'installed_state_snapshot_inactive');
        self::assertEmpty($this->connection->selectOne('SELECT current_setting(?,true) AS v', [PostgresInstalledStateScopeAuthority::SETTING])->v);
    }

    public function test_outside_wrong_scope_wrong_instance_nested_and_clone_are_denied(): void
    {
        $this->denied(fn () => $this->authority->assertActiveScope(new InstalledStateScope(self::id(100))), 'installed_state_snapshot_inactive');
        $this->authority->readSnapshot(function () {
            foreach ([new InstalledStateScope(self::id(101)), new InstalledStateScope(self::id(100), self::id(999))] as $scope) {
                try {
                    $this->authority->assertActiveScope($scope);
                    self::fail('Unknown scope was admitted.');
                } catch (RuntimeException $e) {
                    self::assertSame('installed_state_scope_not_admitted', $e->getMessage());
                }
            }
            $other = new PostgresInstalledStateScopeAuthority($this->connection(), $this->admission, self::id(100));
            foreach ([fn () => $other->readConnection(), fn () => (clone $this->authority)->readConnection(), fn () => $other->readSnapshot(fn () => null)] as $attempt) {
                try {
                    $attempt();
                    self::fail('Other/nested authority was admitted.');
                } catch (RuntimeException $e) {
                    self::assertStringStartsWith('installed_state_', $e->getMessage());
                }
            }
        });
    }

    public function test_callback_failure_rolls_back_and_clears_the_active_context(): void
    {
        try {
            $this->authority->readSnapshot(function () {
                $this->authority->readConnection();
                throw new RuntimeException('fixture_callback_failure');
            });
            self::fail('Callback failure swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame('fixture_callback_failure', $e->getMessage());
        }
        $this->denied(fn () => $this->authority->readConnection(), 'installed_state_snapshot_inactive');
    }

    public function test_admission_expiry_revocation_and_finalization_refuse_partial_results(): void
    {
        foreach (['expired', 'revoked', 'finalized'] as $reason) {
            $this->admission->failure = null;
            $this->denied(fn () => $this->authority->readSnapshot(function () use ($reason) {
                $this->admission->failure = $reason;
                $this->authority->readConnection();
            }), 'installed_state_admission_'.$reason);
        }
        $this->admission->failure = 'finalized';
        $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_admission_finalized');
    }

    public function test_transaction_commit_or_setting_tampering_is_rejected(): void
    {
        $this->denied(fn () => $this->authority->readSnapshot(function () {
            $this->authority->readConnection()->commit();
        }), 'installed_state_snapshot_inactive');
        $this->denied(fn () => $this->authority->readSnapshot(function () {
            $this->authority->readConnection()->select("SELECT set_config(?, 'wrong', true)", [PostgresInstalledStateScopeAuthority::SETTING]);
        }), 'installed_state_snapshot_changed');
        $this->denied(fn () => $this->authority->readSnapshot(function () {
            $pdo = $this->authority->readConnection()->getPdo();
            $pdo->rollBack();
            $pdo->beginTransaction();
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $pdo->exec("SELECT set_config('aiblue.installed_state_purpose','community:installed-state',true)");
        }), 'installed_state_snapshot_changed');
    }

    public function test_direct_writes_are_denied_and_do_not_change_rows(): void
    {
        try {
            $this->authority->readSnapshot(function () {
                $this->authority->readConnection()->statement("DELETE FROM public.tenants WHERE id='".self::id(1)."'");
            });
            self::fail('Write accepted.');
        } catch (Throwable $failure) {
            self::assertStringContainsString('SQLSTATE', $failure->getMessage());
        }
        self::assertSame(3, (int) self::$admin->query('SELECT count(*) FROM tenants')->fetchColumn());
        $this->denied(fn () => $this->authority->readConnection(), 'installed_state_snapshot_inactive');
    }

    public function test_runtime_migrator_superuser_bypass_and_role_membership_are_denied(): void
    {
        foreach (['platform_runtime', 'platform_migrator'] as $role) {
            $authority = new PostgresInstalledStateScopeAuthority($this->connection($role), $this->admission, self::id(100));
            $this->denied(fn () => $authority->readSnapshot(fn () => null), 'installed_state_database_role_invalid');
        }
        self::$admin->exec('ALTER ROLE platform_installed_state BYPASSRLS');
        try {
            $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_database_role_invalid');
        } finally {
            self::$admin->exec('ALTER ROLE platform_installed_state NOBYPASSRLS');
        }
        self::$admin->exec('CREATE ROLE installed_state_fixture_writer NOLOGIN; GRANT UPDATE ON tenants TO installed_state_fixture_writer; GRANT installed_state_fixture_writer TO platform_installed_state');
        try {
            $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_database_role_invalid');
        } finally {
            self::$admin->exec('REVOKE installed_state_fixture_writer FROM platform_installed_state; DROP OWNED BY installed_state_fixture_writer; DROP ROLE installed_state_fixture_writer');
        }
    }

    public function test_public_write_create_and_relation_schema_database_ownership_are_denied(): void
    {
        foreach ([['GRANT UPDATE(name) ON tenants TO PUBLIC', 'REVOKE UPDATE(name) ON tenants FROM PUBLIC'], ['GRANT CREATE ON SCHEMA public TO PUBLIC', 'REVOKE CREATE ON SCHEMA public FROM PUBLIC'], ['ALTER TABLE tenants OWNER TO platform_installed_state', 'ALTER TABLE tenants OWNER TO platform_migrator; GRANT SELECT ON tenants TO platform_installed_state'], ['ALTER SCHEMA public OWNER TO platform_installed_state', 'ALTER SCHEMA public OWNER TO pg_database_owner'], ['ALTER DATABASE aiblue_platform_test OWNER TO platform_installed_state', 'ALTER DATABASE aiblue_platform_test OWNER TO platform_migrator']] as [$bad, $undo]) {
            self::$admin->exec($bad);
            try {
                $this->denied(fn () => $this->authority->readSnapshot(fn () => null));
            } finally {
                self::$admin->exec($undo);
            }
        }
    }

    public function test_missing_narrowed_or_restrictive_scope_policy_is_rejected(): void
    {
        foreach ([['REVOKE SELECT ON official_module_states FROM platform_installed_state', 'GRANT SELECT ON official_module_states TO platform_installed_state'], ['ALTER POLICY installed_state_inventory_select ON tenants USING (false)', "ALTER POLICY installed_state_inventory_select ON tenants USING (current_setting('aiblue.installed_state_purpose',true)='community:installed-state')"], ['CREATE POLICY installed_state_fixture_filter ON tenants AS RESTRICTIVE FOR SELECT TO platform_installed_state USING(false)', 'DROP POLICY installed_state_fixture_filter ON tenants'], ['ALTER TABLE workspaces DISABLE ROW LEVEL SECURITY', 'ALTER TABLE workspaces ENABLE ROW LEVEL SECURITY']] as [$bad, $undo]) {
            self::$admin->exec($bad);
            try {
                $this->denied(fn () => $this->authority->readSnapshot(fn () => null));
            } finally {
                self::$admin->exec($undo);
            }
        }
    }

    public function test_required_project_restriction_cannot_be_removed_or_retargeted(): void
    {
        $original = (string) self::$admin->query("SELECT pg_get_expr(polqual,polrelid) FROM pg_policy WHERE polrelid='public.ai_projects'::regclass AND polname='project_participation_read'")->fetchColumn();
        self::$admin->exec('ALTER POLICY project_participation_read ON ai_projects TO platform_runtime');
        try {
            $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_scope_policy_invalid');
        } finally {
            self::$admin->exec('ALTER POLICY project_participation_read ON ai_projects TO PUBLIC');
        }
        self::$admin->exec('DROP POLICY project_participation_read ON ai_projects');
        try {
            $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_scope_policy_invalid');
        } finally {
            self::$admin->exec('CREATE POLICY project_participation_read ON ai_projects AS RESTRICTIVE FOR SELECT TO PUBLIC USING ('.$original.')');
        }
        $this->authority->readSnapshot(fn ($snapshot) => self::assertCount(9, $snapshot->scopes));
    }

    public function test_extra_relation_requires_direct_nongrantable_table_or_column_acl_and_exact_purpose(): void
    {
        self::$admin->exec("CREATE TABLE installed_state_fixture_extra(id integer PRIMARY KEY, public_config text, secret text); INSERT INTO installed_state_fixture_extra VALUES(1,'inert','hidden')");
        try {
            self::$admin->exec('GRANT SELECT(public_config) ON installed_state_fixture_extra TO platform_installed_state');
            $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_scope_policy_invalid');
            self::$admin->exec("CREATE POLICY installed_state_inventory_select ON installed_state_fixture_extra FOR SELECT TO platform_installed_state USING(current_setting('aiblue.installed_state_purpose',true)='community:installed-state')");
            $this->authority->readSnapshot(function ($snapshot) {
                self::assertCount(9, $snapshot->scopes);
                self::assertSame('inert', $this->authority->readConnection()->selectOne('SELECT public_config FROM installed_state_fixture_extra')->public_config);
            });
            try {
                $this->authority->readSnapshot(fn () => $this->authority->readConnection()->select('SELECT secret FROM installed_state_fixture_extra'));
                self::fail('Unapproved column read accepted.');
            } catch (Throwable $error) {
                self::assertStringContainsString('permission denied', $error->getMessage());
            }
            foreach ([['GRANT SELECT(secret) ON installed_state_fixture_extra TO PUBLIC', 'REVOKE SELECT(secret) ON installed_state_fixture_extra FROM PUBLIC'], ['GRANT SELECT(public_config) ON installed_state_fixture_extra TO platform_installed_state WITH GRANT OPTION', 'REVOKE GRANT OPTION FOR SELECT(public_config) ON installed_state_fixture_extra FROM platform_installed_state']] as [$bad, $undo]) {
                self::$admin->exec($bad);
                try {
                    $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_relation_grant_invalid');
                } finally {
                    self::$admin->exec($undo);
                }
            }
            self::$admin->exec('GRANT SELECT ON installed_state_fixture_extra TO platform_installed_state');
            $this->authority->readSnapshot(fn () => self::assertSame('hidden', $this->authority->readConnection()->selectOne('SELECT secret FROM installed_state_fixture_extra')->secret));
        } finally {
            self::$admin->exec('DROP TABLE installed_state_fixture_extra');
        }
    }

    public function test_known_mutable_definer_cannot_be_called_and_new_definer_write_is_rejected(): void
    {
        self::assertFalse((bool) self::$admin->query("SELECT has_function_privilege('platform_installed_state','public.purge_expired_user_csv()','EXECUTE')")->fetchColumn());
        self::$admin->exec("CREATE FUNCTION installed_state_fixture_definer() RETURNS integer LANGUAGE plpgsql SECURITY DEFINER AS 'BEGIN INSERT INTO public.tenants(id,name) VALUES(''10000000-0000-4000-8000-000000000099'',''inert definer write''); RETURN 1; END'");
        try {
            $this->denied(fn () => $this->authority->readSnapshot(fn () => null), 'installed_state_database_privileges_invalid');
            self::assertSame(1, (int) self::pdo('platform_installed_state')->query('SELECT installed_state_fixture_definer()')->fetchColumn()); // Shows why direct table grants alone are insufficient outside a snapshot.
            self::assertSame(4, (int) self::$admin->query('SELECT count(*) FROM tenants')->fetchColumn());
            self::$admin->exec('REVOKE EXECUTE ON FUNCTION installed_state_fixture_definer() FROM PUBLIC');
            $this->authority->readSnapshot(fn ($snapshot) => self::assertCount(10, $snapshot->scopes));
        } finally {
            self::$admin->exec('DROP FUNCTION installed_state_fixture_definer()');
        }
    }
}

/** Synthetic retained admission only; never bound or installed in product. */
final class InstalledStateFixtureAdmission implements InstalledStateHostAdmission
{
    public int $checks = 0;

    public int $initialGrants = 1;

    public ?string $failure = null;

    public function assertActive(string $installationId): void
    {
        $this->checks++;
        if ($installationId !== '10000000-0000-4000-8000-000000000100') {
            throw new RuntimeException('installed_state_admission_identity');
        }
        if ($this->failure !== null) {
            throw new RuntimeException('installed_state_admission_'.$this->failure);
        }
    }
}
