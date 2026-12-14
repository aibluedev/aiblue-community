<?php

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ConnectorMigrationLifecycleTest extends TestCase
{
    use DatabaseMigrations;

    public function test_second_fresh_schema_retains_the_connector_delegate_and_forced_rls(): void
    {
        // Only the disposable test database may exercise this destructive command.
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('aiblue_platform_test', DB::connection('migrator')->getDatabaseName());
        $definition = fn () => DB::connection('migrator')->selectOne(
            "SELECT pg_get_functiondef('public.platform_connector_delegate(uuid,uuid,uuid,bigint)'::regprocedure) AS definition",
        )->definition;
        $before = hash('sha256', $definition());

        // A fresh table schema leaves functions and their previously hardened ACLs in place.
        $this->artisan('migrate:fresh', ['--database' => 'migrator', '--force' => true])->assertExitCode(0);

        $this->assertSame($before, hash('sha256', $definition()));
        $csv = DB::connection('migrator')->selectOne(<<<'SQL'
            SELECT has_function_privilege('platform_runtime', p.oid, 'EXECUTE') AS runtime_allowed,
                   has_function_privilege('platform_installed_state', p.oid, 'EXECUTE') AS observer_allowed,
                   EXISTS (SELECT 1 FROM aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner)))
                           WHERE grantee = 0 AND privilege_type = 'EXECUTE') AS public_allowed
            FROM pg_proc AS p WHERE p.oid = 'public.purge_expired_user_csv()'::regprocedure
            SQL);
        $this->assertTrue($csv->runtime_allowed);
        $this->assertFalse($csv->observer_allowed);
        $this->assertFalse($csv->public_allowed);
        $tables = DB::connection('migrator')->select(
            "SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relname IN ('connector_accounts','connector_items','connector_oauth_states')"
        );
        $this->assertCount(3, $tables);
        foreach ($tables as $table) {
            $this->assertTrue($table->relrowsecurity, $table->relname);
            $this->assertTrue($table->relforcerowsecurity, $table->relname);
        }
    }

    public function test_observer_migration_rejects_an_additional_csv_executor(): void
    {
        $database = DB::connection('migrator');
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('aiblue_platform_test', $database->getDatabaseName());
        $migration = require database_path('migrations/2026_11_30_000001_provision_installed_state_reader.php');
        $database->beginTransaction();
        try {
            $migration->down();
            $database->statement('GRANT EXECUTE ON FUNCTION public.purge_expired_user_csv() TO platform_installed_state');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('requires the original or hardened CSV function privileges');
            $migration->up();
        } finally {
            $database->rollBack();
        }
    }
}
