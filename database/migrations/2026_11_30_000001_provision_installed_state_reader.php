<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'tenants', 'workspaces', 'ai_projects', 'official_module_states',
        'tenant_module_licenses', 'tenant_module_assignments',
    ];

    private const MEMBERSHIP_COLUMNS = [
        'tenant_memberships' => 'tenant_id, user_id, role',
        'workspace_memberships' => 'tenant_id, workspace_id, user_id',
    ];

    private const PURPOSE = "current_setting('aiblue.installed_state_purpose', true) = 'community:installed-state'";

    private const PROJECT_POLICY = '((platform_project_role(tenant_id, workspace_id, id) IS NOT NULL) OR platform_run_account_access(tenant_id, workspace_id, id, NULL::uuid, NULL::uuid) OR platform_processing_account_access(tenant_id, workspace_id, id, NULL::uuid))';

    private const READER_PROJECT_POLICY_SHA256 = '5c9e350281bf86af828905c7ab98af935398c2b6b20b7c4a8b8617e83e882b42';

    private function projectPolicy(): string
    {
        DB::statement('SET LOCAL search_path TO pg_catalog, public');
        $policy = DB::selectOne(<<<'SQL'
            SELECT pg_get_expr(polqual, polrelid) AS expression
            FROM pg_policy WHERE polrelid = 'public.ai_projects'::regclass
              AND polname = 'project_participation_read' AND polcmd = 'r' AND NOT polpermissive
              AND polroles = ARRAY[0::oid] AND polwithcheck IS NULL
            SQL);

        return $policy->expression ?? '';
    }

    public function up(): void
    {
        if ($this->projectPolicy() !== self::PROJECT_POLICY) {
            throw new RuntimeException('Installed-state provisioning requires the original project policy.');
        }
        $csv = DB::selectOne(<<<'SQL'
            SELECT bool_and(acl.grantor = p.proowner AND acl.privilege_type = 'EXECUTE'
                     AND (acl.grantee = p.proowner
                          OR (acl.grantee IN (0::oid, runtime.oid) AND NOT acl.is_grantable)))
                   AND bool_or(acl.grantee = p.proowner)
                   AND bool_or(acl.grantee IN (0::oid, runtime.oid)) AS compatible
            FROM pg_proc AS p
            CROSS JOIN pg_roles AS runtime
            CROSS JOIN LATERAL aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) AS acl
            WHERE p.oid = 'public.purge_expired_user_csv()'::regprocedure
              AND runtime.rolname = 'platform_runtime' AND p.proowner <> runtime.oid AND p.prosecdef
            SQL);
        // A schema rebuild can leave the function with the already-hardened ACL.
        if (! $csv?->compatible) {
            throw new RuntimeException('Installed-state provisioning requires the original or hardened CSV function privileges.');
        }

        DB::unprepared(<<<'SQL'
            DO $provision$
            DECLARE reader record;
            BEGIN
                SELECT * INTO reader FROM pg_roles WHERE rolname = 'platform_installed_state';
                IF NOT FOUND THEN
                    CREATE ROLE platform_installed_state NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;
                ELSIF reader.rolcanlogin OR reader.rolsuper OR reader.rolcreatedb OR reader.rolcreaterole
                    OR reader.rolinherit OR reader.rolreplication OR reader.rolbypassrls
                    OR EXISTS (SELECT 1 FROM pg_auth_members WHERE member = reader.oid OR roleid = reader.oid)
                    OR EXISTS (SELECT 1 FROM pg_database WHERE datdba = reader.oid)
                    OR EXISTS (SELECT 1 FROM pg_namespace WHERE nspowner = reader.oid)
                    OR EXISTS (SELECT 1 FROM pg_class WHERE relowner = reader.oid) THEN
                    RAISE EXCEPTION 'Unqualified existing installed-state role';
                END IF;
                EXECUTE format('GRANT CONNECT ON DATABASE %I TO platform_installed_state', current_database());
            END $provision$;
            GRANT USAGE ON SCHEMA public TO platform_installed_state;
            GRANT EXECUTE ON FUNCTION public.purge_expired_user_csv() TO platform_runtime;
            REVOKE EXECUTE ON FUNCTION public.purge_expired_user_csv() FROM PUBLIC;
            SQL);

        foreach (self::TABLES as $table) {
            DB::statement("GRANT SELECT ON public.{$table} TO platform_installed_state");
        }
        foreach (self::MEMBERSHIP_COLUMNS as $table => $columns) {
            DB::statement("GRANT SELECT ({$columns}) ON public.{$table} TO platform_installed_state");
        }
        foreach ([...self::TABLES, ...array_keys(self::MEMBERSHIP_COLUMNS)] as $table) {
            DB::statement("CREATE POLICY installed_state_inventory_select ON public.{$table} FOR SELECT TO platform_installed_state USING (".self::PURPOSE.')');
        }

        DB::statement("ALTER POLICY project_participation_read ON public.ai_projects USING (CASE WHEN current_user::text = 'platform_installed_state' THEN ".self::PURPOSE.' ELSE '.self::PROJECT_POLICY.' END)');
    }

    public function down(): void
    {
        $reader = DB::selectOne("SELECT NOT rolcanlogin AS inactive FROM pg_roles WHERE rolname = 'platform_installed_state'");
        if (! $reader?->inactive || hash('sha256', $this->projectPolicy()) !== self::READER_PROJECT_POLICY_SHA256) {
            throw new RuntimeException('An active or modified installed-state reader requires checkpoint recovery.');
        }

        DB::statement('ALTER POLICY project_participation_read ON public.ai_projects USING ('.self::PROJECT_POLICY.')');
        foreach ([...self::TABLES, ...array_keys(self::MEMBERSHIP_COLUMNS)] as $table) {
            DB::statement("DROP POLICY installed_state_inventory_select ON public.{$table}");
        }
        foreach (self::TABLES as $table) {
            DB::statement("REVOKE SELECT ON public.{$table} FROM platform_installed_state");
        }
        foreach (self::MEMBERSHIP_COLUMNS as $table => $columns) {
            DB::statement("REVOKE SELECT ({$columns}) ON public.{$table} FROM platform_installed_state");
        }

        // Restore only this database's privileges. The disabled cluster role
        // can be used by another database provisioned by the installer.
        // Retain the restrictive CSV ACL when reversing the observer schema.
        DB::unprepared(<<<'SQL'
            REVOKE USAGE ON SCHEMA public FROM platform_installed_state;
            DO $unprovision$
            BEGIN
                EXECUTE format('REVOKE CONNECT ON DATABASE %I FROM platform_installed_state', current_database());
            END $unprovision$;
            SQL);
    }
};
