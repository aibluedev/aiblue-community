<?php

namespace App\Platform\Modules\InstalledState;

use App\Contracts\InstalledStateHostAdmission;
use App\Contracts\InstalledStateScopeAuthority;
use Closure;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;

/** Complete metadata enumeration using one dedicated, read-only PostgreSQL snapshot. */
final class PostgresInstalledStateScopeAuthority implements InstalledStateScopeAuthority
{
    public const ROLE = 'platform_installed_state';

    public const PURPOSE = 'community:installed-state';

    public const SETTING = 'aiblue.installed_state_purpose';

    public const POLICY = 'installed_state_inventory_select';

    private const POLICY_EXPRESSION = "(current_setting('aiblue.installed_state_purpose'::text, true) = 'community:installed-state'::text)";

    private const TABLES = ['tenants', 'workspaces', 'ai_projects', 'official_module_states', 'tenant_module_licenses', 'tenant_module_assignments'];

    private const SCOPED = ['workspaces', 'ai_projects', 'tenant_module_licenses', 'tenant_module_assignments'];

    // Exact original read-only delegate body. VOLATILE because it temporarily restores
    // caller context; it performs no table writes/external actions and first checks access.
    private const READONLY_DELEGATE_SHA256 = 'd624f1cecc09ccc925d77ce5f555a4547bfca231e2559a0d8216bc152ed92152';

    private const PROJECT_READ_POLICY_SHA256 = '5c9e350281bf86af828905c7ab98af935398c2b6b20b7c4a8b8617e83e882b42';

    private static ?self $activeAuthority = null;

    private ?PDO $snapshotPdo = null;

    private ?string $snapshotIdentity = null;

    /** @var array<string,true> */
    private array $scopes = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly InstalledStateHostAdmission $admission,
        private readonly string $installationId,
    ) {
        new InstalledStateScope($installationId);
    }

    public function readSnapshot(Closure $read): mixed
    {
        if (PHP_SAPI !== 'cli' || self::$activeAuthority !== null || $this->connection->getDriverName() !== 'pgsql'
            || $this->connection->transactionLevel() !== 0 || $this->connection->getPdo()->inTransaction()) {
            throw new RuntimeException('installed_state_snapshot_context_invalid');
        }
        $this->admission->assertActive($this->installationId);
        self::$activeAuthority = $this;
        try {
            $this->connection->beginTransaction();
            $this->connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $this->connection->statement('SET LOCAL search_path TO pg_catalog, public');
            $this->connection->select('SELECT set_config(?, ?, true)', [self::SETTING, self::PURPOSE]);
            $this->snapshotPdo = $this->connection->getPdo();
            $this->assertDatabaseAuthority();
            $this->snapshotIdentity = $this->transactionIdentity();
            $snapshot = $this->enumerate();
            foreach ($snapshot->scopes as $scope) {
                $this->scopes[$scope->key()] = true;
            }
            $this->assertActiveScope(new InstalledStateScope($this->installationId));
            $result = $read($snapshot);
            $this->assertActiveScope(new InstalledStateScope($this->installationId));

            return $result;
        } finally {
            // A read never commits. Callback failures, transaction tampering and cancellation
            // discard the whole snapshot; no partial inventory is admitted by this class.
            $this->scopes = [];
            $this->snapshotIdentity = null;
            $this->snapshotPdo = null;
            try {
                if ($this->connection->transactionLevel() > 0) {
                    $this->connection->rollBack(0);
                }
            } finally {
                self::$activeAuthority = null;
            }
        }
    }

    public function assertActiveScope(InstalledStateScope $scope): void
    {
        $this->assertActive();
        if ($scope->installationId !== $this->installationId || ! isset($this->scopes[$scope->key()])) {
            throw new RuntimeException('installed_state_scope_not_admitted');
        }
    }

    public function readConnection(): Connection
    {
        $this->assertActive();

        return $this->connection;
    }

    private function assertActive(): void
    {
        if (self::$activeAuthority !== $this || $this->snapshotPdo === null || $this->snapshotIdentity === null
            || $this->connection->transactionLevel() !== 1 || $this->connection->getPdo() !== $this->snapshotPdo
            || ! $this->snapshotPdo->inTransaction()) {
            throw new RuntimeException('installed_state_snapshot_inactive');
        }
        $this->admission->assertActive($this->installationId);
        if (! hash_equals($this->snapshotIdentity, $this->transactionIdentity())) {
            throw new RuntimeException('installed_state_snapshot_changed');
        }
    }

    private function transactionIdentity(): string
    {
        $state = $this->connection->selectOne("SELECT current_user AS role, session_user AS login, current_setting('transaction_isolation') AS isolation, current_setting('transaction_read_only') AS readonly, current_setting(?, true) AS purpose, pg_backend_pid() AS backend, pg_current_xact_id()::text AS transaction_id, pg_current_snapshot()::text AS snapshot", [self::SETTING]);
        if ($state->role !== self::ROLE || $state->login !== self::ROLE || $state->isolation !== 'repeatable read'
            || $state->readonly !== 'on' || $state->purpose !== self::PURPOSE) {
            throw new RuntimeException('installed_state_snapshot_changed');
        }

        return $state->backend.':'.$state->transaction_id.':'.$state->snapshot;
    }

    private function assertDatabaseAuthority(): void
    {
        $role = $this->connection->selectOne('SELECT oid, rolname, rolsuper::int AS super, rolbypassrls::int AS bypass, rolcreaterole::int AS createrole, rolcreatedb::int AS createdb, rolreplication::int AS replication, rolinherit::int AS inherit FROM pg_roles WHERE rolname = current_user');
        if ($role === null || $role->rolname !== self::ROLE || $role->super || $role->bypass || $role->createrole || $role->createdb || $role->replication || $role->inherit
            || $this->count('SELECT count(*) AS n FROM pg_auth_members WHERE member = ? OR roleid = ?', [$role->oid, $role->oid]) !== 0
            || $this->count('SELECT count(*) AS n FROM pg_database WHERE datdba = ?', [$role->oid]) !== 0
            || $this->count("SELECT count(*) AS n FROM pg_namespace WHERE nspowner = ? OR (nspname !~ '^pg_' AND nspname <> 'information_schema' AND has_schema_privilege(oid, 'CREATE'))", [$role->oid]) !== 0
            || $this->count('SELECT count(*) AS n FROM pg_class WHERE relowner = ?', [$role->oid]) !== 0) {
            throw new RuntimeException('installed_state_database_role_invalid');
        }
        if ($this->count("SELECT count(*) AS n FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema' AND c.relkind IN ('r','p','v','m','f') AND (has_table_privilege(c.oid,'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') OR has_any_column_privilege(c.oid,'INSERT,UPDATE,REFERENCES'))") !== 0
            || $this->count("SELECT count(*) AS n FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname !~ '^pg_' AND CASE WHEN c.relkind='S' THEN has_sequence_privilege(c.oid,'SELECT,UPDATE,USAGE') ELSE false END") !== 0
        ) {
            throw new RuntimeException('installed_state_database_privileges_invalid');
        }
        $functions = $this->connection->select("SELECT n.nspname AS schema, p.proname AS name, pg_get_function_identity_arguments(p.oid) AS args, p.prosrc, l.lanname AS language, pg_get_function_result(p.oid) AS result, p.proconfig FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace JOIN pg_language l ON l.oid=p.prolang WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema' AND p.prokind IN ('f','p') AND p.prorettype NOT IN ('trigger'::regtype,'event_trigger'::regtype) AND p.prosecdef AND (p.provolatile='v' OR l.lanname NOT IN ('sql','plpgsql')) AND has_function_privilege(p.oid,'EXECUTE')");
        foreach ($functions as $function) {
            if ($function->schema !== 'public' || $function->name !== 'platform_connector_delegate'
                || $function->args !== 't uuid, w uuid, p uuid, u bigint' || $function->language !== 'plpgsql'
                || $function->result !== 'boolean' || $function->proconfig !== '{search_path=pg_catalog}'
                || ! hash_equals(self::READONLY_DELEGATE_SHA256, hash('sha256', $function->prosrc))) {
                throw new RuntimeException('installed_state_database_privileges_invalid');
            }
        }

        $relations = $this->connection->select("SELECT c.oid, n.nspname AS schema, c.relname AS name, c.relkind, c.relrowsecurity::int AS rls, c.relforcerowsecurity::int AS forced, has_table_privilege(c.oid,'SELECT')::int AS readable, has_schema_privilege(n.oid,'USAGE')::int AS schema_usage FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema' AND c.relkind IN ('r','p','v','m','f') AND (has_table_privilege(c.oid,'SELECT') OR has_any_column_privilege(c.oid,'SELECT'))");
        $observed = [];
        foreach ($relations as $relation) {
            $observed[$relation->schema.'.'.$relation->name] = true;
            $core = $relation->schema === 'public' && in_array($relation->name, self::TABLES, true);
            if ($relation->relkind !== 'r' || ($core && ! $relation->readable) || ! $relation->schema_usage
                || ($relation->schema === 'public' && in_array($relation->name, self::SCOPED, true) && (! $relation->rls || ! $relation->forced))
                || ($relation->rls && ! $relation->forced)) {
                throw new RuntimeException('installed_state_relation_authority_invalid');
            }
            // Module-owned ACLs, including narrow column grants, are authoritative.
            // No caller-supplied relation list or permission widening is accepted.
            $publicOrGrantable = $this->count("SELECT count(*) AS n FROM pg_class c CROSS JOIN LATERAL aclexplode(COALESCE(c.relacl,acldefault('r',c.relowner))) a WHERE c.oid=? AND a.privilege_type='SELECT' AND (a.grantee=0 OR (a.grantee=? AND a.is_grantable))", [$relation->oid, $role->oid]);
            $directTable = $this->count("SELECT count(*) AS n FROM pg_class c CROSS JOIN LATERAL aclexplode(COALESCE(c.relacl,acldefault('r',c.relowner))) a WHERE c.oid=? AND a.grantee=? AND a.privilege_type='SELECT' AND NOT a.is_grantable", [$relation->oid, $role->oid]);
            $badColumns = $this->count("SELECT count(*) AS n FROM pg_attribute col WHERE col.attrelid=? AND col.attnum>0 AND NOT col.attisdropped AND (EXISTS(SELECT 1 FROM aclexplode(col.attacl) a WHERE a.privilege_type='SELECT' AND (a.grantee=0 OR (a.grantee=? AND a.is_grantable))) OR (?=0 AND has_column_privilege(col.attrelid,col.attnum,'SELECT') AND NOT EXISTS(SELECT 1 FROM aclexplode(col.attacl) a WHERE a.grantee=? AND a.privilege_type='SELECT' AND NOT a.is_grantable)))", [$relation->oid, $role->oid, $directTable, $role->oid]);
            if ($publicOrGrantable !== 0 || $badColumns !== 0 || ($relation->readable && $directTable !== 1)) {
                throw new RuntimeException('installed_state_relation_grant_invalid');
            }
            $policy = $this->connection->selectOne('SELECT polcmd, polpermissive::int AS permissive, array_length(polroles,1) AS role_count, (?::oid = ANY(polroles))::int AS own_role, pg_get_expr(polqual,polrelid) AS qual, polwithcheck IS NULL AS no_check FROM pg_policy WHERE polrelid=? AND polname=?', [$role->oid, $relation->oid, self::POLICY]);
            if ($policy === null || $policy->polcmd !== 'r' || ! $policy->permissive || (int) $policy->role_count !== 1 || ! $policy->own_role || ! $policy->no_check
                || $policy->qual !== self::POLICY_EXPRESSION) {
                throw new RuntimeException('installed_state_scope_policy_invalid');
            }
            $restrictive = $this->connection->select("SELECT polname, polcmd, polroles::text AS roles, polwithcheck IS NULL AS no_check, pg_get_expr(polqual,polrelid) AS qual FROM pg_policy WHERE polrelid=? AND polcmd IN ('r','*') AND NOT polpermissive AND (0::oid=ANY(polroles) OR ?::oid=ANY(polroles))", [$relation->oid, $role->oid]);
            if ($relation->schema === 'public' && $relation->name === 'ai_projects' && count($restrictive) !== 1) {
                throw new RuntimeException('installed_state_scope_policy_invalid');
            }
            foreach ($restrictive as $restriction) {
                if ($relation->schema !== 'public' || $relation->name !== 'ai_projects' || $restriction->polname !== 'project_participation_read'
                    || $restriction->polcmd !== 'r' || $restriction->roles !== '{0}' || ! $restriction->no_check
                    || ! hash_equals(self::PROJECT_READ_POLICY_SHA256, hash('sha256', $restriction->qual))) {
                    throw new RuntimeException('installed_state_scope_policy_invalid');
                }
            }
        }
        foreach (self::TABLES as $table) {
            if (! isset($observed['public.'.$table])) {
                throw new RuntimeException('installed_state_relation_authority_invalid');
            }
        }
    }

    private function enumerate(): InstalledStateSnapshot
    {
        $scopes = [new InstalledStateScope($this->installationId)];
        foreach ($this->connection->select('SELECT id FROM public.tenants ORDER BY id') as $tenant) {
            $scopes[] = new InstalledStateScope($this->installationId, $tenant->id);
        }
        foreach ($this->connection->select('SELECT tenant_id,id FROM public.workspaces ORDER BY tenant_id,id') as $workspace) {
            $scopes[] = new InstalledStateScope($this->installationId, $workspace->tenant_id, $workspace->id);
        }
        foreach ($this->connection->select('SELECT tenant_id,workspace_id,id FROM public.ai_projects ORDER BY tenant_id,workspace_id,id') as $project) {
            $scopes[] = new InstalledStateScope($this->installationId, $project->tenant_id, $project->workspace_id, $project->id);
        }
        $modules = array_map(fn ($row) => $row->id, $this->connection->select('SELECT id FROM public.official_module_states ORDER BY id'));

        return new InstalledStateSnapshot($this->installationId, $modules, $scopes);
    }

    /** @param list<mixed> $bindings */
    private function count(string $sql, array $bindings = []): int
    {
        return (int) $this->connection->selectOne($sql, $bindings)->n;
    }
}
