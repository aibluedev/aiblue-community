<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const WORKSPACE_PRIVATE = ['workspace_records', 'ai_workspace_contexts', 'ai_workspace_context_versions', 'ai_workspace_context_drafts', 'ai_workspace_context_events', 'ai_workspace_context_mutations'];

    private const DIRECT = ['ai_admission_rejections', 'ai_chunks', 'ai_configuration_events', 'ai_conversation_preferences', 'ai_conversation_shares', 'ai_conversations', 'ai_core_bindings', 'ai_embeddings', 'ai_holds', 'ai_instruction_drafts', 'ai_memories', 'ai_memory_preferences', 'ai_processing_operations', 'ai_processing_usage', 'ai_profiles', 'ai_project_context_versions', 'ai_project_contexts', 'ai_project_managers', 'ai_reasoning_preferences', 'ai_retrievals', 'ai_runs', 'ai_source_indexes', 'ai_sources', 'ai_stop_intents', 'ai_usage', 'ai_website_versions', 'ai_websites', 'audio_recording_segments', 'audio_recordings', 'credit_executions', 'document_folders', 'document_revisions', 'document_storage_accounts', 'project_documents'];

    private const INDIRECT = [
        'ai_messages' => ['conversation_id', 'ai_conversations'],
        'ai_attempts' => ['run_id', 'ai_runs'],
        'ai_events' => ['run_id', 'ai_runs'],
        'ai_dispatch_claims' => ['run_id', 'ai_runs'],
        'ai_memory_events' => ['memory_id', 'ai_memories'],
        'ai_memory_versions' => ['memory_id', 'ai_memories'],
        'ai_memory_index_exclusions' => ['memory_id', 'ai_memories'],
        'credit_reservations' => ['execution_id', 'credit_executions'],
        'credit_settlements' => ['execution_id', 'credit_executions'],
        'credit_usage_receipts' => ['execution_id', 'credit_executions'],
    ];

    private static function predicate(string $table, ?string $alias = null): ?string
    {
        $a = $alias ?? $table;
        if (in_array($table, self::WORKSPACE_PRIVATE, true)) {
            return "public.platform_workspace_browse({$a}.tenant_id,{$a}.workspace_id)";
        }
        if ($table === 'ai_projects' || in_array($table, self::DIRECT, true)) {
            $p = $table === 'ai_projects' ? 'id' : 'project_id';
            $sql = "public.platform_project_role({$a}.tenant_id,{$a}.workspace_id,{$a}.{$p}) IS NOT NULL";
            // Settlement is a separate worker capability, never a general project grant.
            $run = match ($table) {
                'ai_projects', 'ai_conversations' => 'NULL',
                'ai_runs' => "{$a}.id",
                'ai_holds', 'ai_usage', 'credit_executions' => "{$a}.run_id",
                default => null,
            };
            if ($run !== null) {
                $conversation = $table === 'ai_conversations' ? "{$a}.id" : 'NULL';
                $present = $table === 'credit_executions' ? "{$a}.run_id IS NOT NULL AND " : '';
                $sql = "({$sql} OR ({$present}public.platform_run_account_access({$a}.tenant_id,{$a}.workspace_id,{$a}.{$p},{$run},{$conversation})))";
            }
            $operation = match ($table) {
                'ai_projects', 'audio_recordings', 'audio_recording_segments' => 'NULL',
                'ai_processing_operations' => "{$a}.id",
                'ai_processing_usage', 'credit_executions' => "{$a}.operation_id",
                default => null,
            };
            if ($operation !== null) {
                $present = $table === 'credit_executions' ? "{$a}.operation_id IS NOT NULL AND " : '';
                $sql = "({$sql} OR ({$present}public.platform_processing_account_access({$a}.tenant_id,{$a}.workspace_id,{$a}.{$p},{$operation})))";
            }
            if ($table === 'ai_conversations') {
                $sql .= " AND ({$a}.created_by::text=current_setting('platform.user_id',true) OR EXISTS(SELECT 1 FROM public.tenant_memberships administrator WHERE administrator.tenant_id={$a}.tenant_id AND administrator.user_id::text=current_setting('platform.user_id',true) AND administrator.role='admin'))";
            }
            if (in_array($table, ['ai_memories', 'ai_memory_preferences'], true)) {
                $sql = "(({$a}.project_id IS NULL AND public.platform_workspace_browse({$a}.tenant_id,{$a}.workspace_id)) OR ({$a}.project_id IS NOT NULL AND {$sql}))";
            }

            return $sql;
        }
        if (isset(self::INDIRECT[$table])) {
            [$key, $parent] = self::INDIRECT[$table];
            $parentAlias = 'participation_'.$table;
            $condition = self::predicate($parent, $parentAlias);

            return "EXISTS(SELECT 1 FROM {$parent} {$parentAlias} WHERE {$parentAlias}.id={$a}.{$key} AND {$parentAlias}.tenant_id={$a}.tenant_id AND {$parentAlias}.workspace_id={$a}.workspace_id AND {$condition})";
        }

        return null;
    }

    public function up(): void
    {
        $owner = DB::selectOne('SELECT rolsuper OR rolbypassrls AS trusted FROM pg_roles WHERE rolname=current_user');
        if (! $owner?->trusted) {
            throw new RuntimeException('Participation requires the existing trusted migrator role; never grant this capability to platform_runtime.');
        }
        Schema::table('ai_projects', fn (Blueprint $t) => $t->foreignId('default_owner_id')->nullable()->constrained('users'));
        DB::statement('DROP INDEX ai_one_default_project');
        DB::statement('CREATE UNIQUE INDEX ai_one_default_project ON ai_projects (workspace_id,COALESCE(default_owner_id,0)) WHERE is_default');
        Schema::table('workspace_memberships', fn (Blueprint $t) => $t->string('access_scope', 16)->default('full'));
        DB::statement("ALTER TABLE workspace_memberships ADD CHECK (access_scope IN ('full','project'))");
        foreach (['project_participants', 'project_teams', 'project_team_members', 'project_team_grants', 'project_access_settings', 'project_access_events'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->unique(['tenant_id', 'workspace_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
                if (in_array($name, ['project_participants', 'project_team_grants', 'project_access_settings'])) {
                    $t->uuid('project_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                }
                if (in_array($name, ['project_participants', 'project_team_members'])) {
                    $t->foreignId('user_id')->constrained('users');
                }
                if (in_array($name, ['project_team_members', 'project_team_grants'])) {
                    $t->uuid('team_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'team_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('project_teams');
                }
                if (in_array($name, ['project_participants', 'project_team_grants'])) {
                    $t->string('role', 16)->default('member');
                }
                switch ($name) {
                    case 'project_participants':
                        $t->string('origin', 40);
                        $t->timestampTz('revoked_at')->nullable();
                        $t->unique(['project_id', 'user_id']);
                        $t->index(['tenant_id', 'workspace_id', 'user_id', 'revoked_at']);
                        break;
                    case 'project_teams':
                        $t->string('name', 100);
                        $t->boolean('active')->default(true);
                        break;
                    case 'project_team_members':
                        $t->timestampTz('revoked_at')->nullable();
                        $t->unique(['team_id', 'user_id']);
                        $t->index(['user_id', 'revoked_at']);
                        break;
                    case 'project_team_grants':
                        $t->timestampTz('revoked_at')->nullable();
                        $t->unique(['team_id', 'project_id']);
                        break;
                    case 'project_access_settings':
                        $t->boolean('workspace_shared')->default(false);
                        $t->unique('project_id');
                        break;
                    case 'project_access_events':
                        $t->foreignId('actor_id')->nullable()->constrained('users');
                        $t->string('action', 80);
                        $t->jsonb('data');
                        break;
                }
                $t->unsignedInteger('version')->default(1);
                $t->timestamps();
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            // Only the existing trusted migrator can evaluate the closed SECURITY
            // DEFINER grant predicates. The runtime role has no ownership/bypass.
            $condition = "tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id={$name}.tenant_id AND m.workspace_id={$name}.workspace_id AND m.user_id::text=current_setting('platform.user_id',true) AND m.access_status='active')";
            DB::statement("CREATE POLICY participation_tenant ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
        }
        foreach (['project_participants', 'project_team_grants'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD CHECK (role IN ('member','manager'))");
        }
        DB::statement('CREATE TRIGGER immutable_participation_event BEFORE UPDATE OR DELETE ON project_access_events FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        Schema::table('invitations', function (Blueprint $t) {
            $t->uuid('project_id')->nullable();
            $t->string('project_role', 16)->nullable();
            $t->timestampTz('declined_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
        });
        DB::statement("ALTER TABLE invitations ADD CHECK ((project_id IS NULL AND project_role IS NULL) OR (project_id IS NOT NULL AND project_role IS NOT NULL AND project_role IN ('member','manager')))");
        // One explicit snapshot grant for each existing member/project. No future
        // project wildcard, no historical run/profile/accounting rewrite.
        DB::statement('INSERT INTO project_access_settings(id,tenant_id,workspace_id,project_id,created_at,updated_at) SELECT gen_random_uuid(),tenant_id,workspace_id,id,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP FROM ai_projects');
        DB::statement("INSERT INTO project_participants(id,tenant_id,workspace_id,project_id,user_id,role,origin,created_at,updated_at) SELECT gen_random_uuid(),p.tenant_id,p.workspace_id,p.id,m.user_id,CASE WHEN EXISTS(SELECT 1 FROM ai_project_managers g WHERE g.project_id=p.id AND g.user_id=m.user_id AND g.revoked_at IS NULL) THEN 'manager' ELSE 'member' END,'legacy_workspace_snapshot',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP FROM ai_projects p JOIN workspace_memberships m ON m.tenant_id=p.tenant_id AND m.workspace_id=p.workspace_id");
        DB::statement("INSERT INTO project_access_events(id,tenant_id,workspace_id,actor_id,action,data,created_at,updated_at) SELECT gen_random_uuid(),tenant_id,workspace_id,NULL,'migration.legacy_project_grants',jsonb_build_object('migration','2026_11_05_000000','projects',count(DISTINCT project_id),'grants',count(*)),CURRENT_TIMESTAMP,CURRENT_TIMESTAMP FROM project_participants GROUP BY tenant_id,workspace_id");
        Schema::create('project_run_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('conversation_id');
            $t->foreignId('principal_id')->constrained('users');
            $t->foreign(['tenant_id', 'workspace_id', 'id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
        });
        DB::statement('INSERT INTO project_run_accounts SELECT id,tenant_id,workspace_id,project_id,conversation_id,principal_id FROM ai_runs');
        DB::statement('ALTER TABLE project_run_accounts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE project_run_accounts FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY settlement_lineage ON project_run_accounts USING (tenant_id::text=current_setting('platform.tenant_id',true) AND principal_id::text=current_setting('platform.user_id',true)) WITH CHECK (false)");
        DB::statement('CREATE TRIGGER immutable_run_account BEFORE UPDATE OR DELETE ON project_run_accounts FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        Schema::create('project_processing_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->foreignId('principal_id')->constrained('users');
            $t->foreign(['tenant_id', 'workspace_id', 'id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_processing_operations');
        });
        DB::statement('INSERT INTO project_processing_accounts SELECT id,tenant_id,workspace_id,project_id,principal_id FROM ai_processing_operations');
        DB::statement('ALTER TABLE project_processing_accounts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE project_processing_accounts FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY settlement_lineage ON project_processing_accounts USING (tenant_id::text=current_setting('platform.tenant_id',true) AND principal_id::text=current_setting('platform.user_id',true)) WITH CHECK (false)");
        DB::statement('CREATE TRIGGER immutable_processing_account BEFORE UPDATE OR DELETE ON project_processing_accounts FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.platform_project_role(t uuid,w uuid,p uuid) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
 SELECT CASE WHEN EXISTS(SELECT 1 FROM public.tenant_memberships tm WHERE tm.tenant_id=t AND tm.user_id::text=current_setting('platform.user_id',true) AND tm.role='admin')
 OR EXISTS(SELECT 1 FROM public.workspace_memberships a WHERE a.tenant_id=t AND a.workspace_id=w AND a.user_id::text=current_setting('platform.user_id',true) AND a.role='admin' AND a.access_scope='full' AND a.access_status='active') THEN 'manager'
 ELSE (SELECT g.role FROM (
 SELECT d.role FROM public.project_participants d WHERE d.tenant_id=t AND d.workspace_id=w AND d.project_id=p AND d.user_id::text=current_setting('platform.user_id',true) AND d.revoked_at IS NULL
 UNION ALL SELECT a.role FROM public.project_team_grants a JOIN public.project_teams team ON team.id=a.team_id AND team.tenant_id=t AND team.workspace_id=w AND team.active JOIN public.project_team_members m ON m.team_id=team.id AND m.tenant_id=t AND m.workspace_id=w AND m.user_id::text=current_setting('platform.user_id',true) AND m.revoked_at IS NULL WHERE a.tenant_id=t AND a.workspace_id=w AND a.project_id=p AND a.revoked_at IS NULL
 UNION ALL SELECT 'member' FROM public.project_access_settings s JOIN public.workspace_memberships m ON m.tenant_id=t AND m.workspace_id=w AND m.user_id::text=current_setting('platform.user_id',true) AND m.access_scope='full' WHERE s.tenant_id=t AND s.workspace_id=w AND s.project_id=p AND s.workspace_shared
 ) g ORDER BY CASE g.role WHEN 'manager' THEN 0 ELSE 1 END LIMIT 1) END
 WHERE t::text=current_setting('platform.tenant_id',true)
 AND EXISTS(SELECT 1 FROM public.users u WHERE u.id::text=current_setting('platform.user_id',true) AND u.account_status='active')
 AND EXISTS(SELECT 1 FROM public.workspace_memberships m WHERE m.tenant_id=t AND m.workspace_id=w AND m.user_id::text=current_setting('platform.user_id',true) AND m.access_status='active')
 AND EXISTS(SELECT 1 FROM public.tenant_memberships m WHERE m.tenant_id=t AND m.user_id::text=current_setting('platform.user_id',true));
$fn$;
CREATE OR REPLACE FUNCTION public.platform_project_recipient(t uuid,w uuid,p uuid,u bigint) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
 SELECT public.platform_project_role(t,w,p) IS NOT NULL
 AND EXISTS(SELECT 1 FROM public.users person JOIN public.tenant_memberships tm ON tm.user_id=person.id AND tm.tenant_id=t JOIN public.workspace_memberships wm ON wm.user_id=person.id AND wm.tenant_id=t AND wm.workspace_id=w AND wm.access_status='active' WHERE person.id=u AND person.account_status='active' AND (
 tm.role='admin' OR (wm.role='admin' AND wm.access_scope='full')
 OR EXISTS(SELECT 1 FROM public.project_participants d WHERE d.tenant_id=t AND d.workspace_id=w AND d.project_id=p AND d.user_id=u AND d.revoked_at IS NULL)
 OR EXISTS(SELECT 1 FROM public.project_team_grants g JOIN public.project_teams team ON team.id=g.team_id AND team.tenant_id=t AND team.workspace_id=w AND team.active JOIN public.project_team_members member ON member.team_id=team.id AND member.tenant_id=t AND member.workspace_id=w AND member.user_id=u AND member.revoked_at IS NULL WHERE g.tenant_id=t AND g.workspace_id=w AND g.project_id=p AND g.revoked_at IS NULL)
 OR (wm.access_scope='full' AND EXISTS(SELECT 1 FROM public.project_access_settings s WHERE s.tenant_id=t AND s.workspace_id=w AND s.project_id=p AND s.workspace_shared))));
$fn$;
CREATE OR REPLACE FUNCTION public.platform_workspace_association_removed() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $fn$
BEGIN
 UPDATE public.project_participants SET revoked_at=CURRENT_TIMESTAMP,version=version+1,updated_at=CURRENT_TIMESTAMP WHERE tenant_id=OLD.tenant_id AND workspace_id=OLD.workspace_id AND user_id=OLD.user_id AND revoked_at IS NULL;
 UPDATE public.project_team_members SET revoked_at=CURRENT_TIMESTAMP,version=version+1,updated_at=CURRENT_TIMESTAMP WHERE tenant_id=OLD.tenant_id AND workspace_id=OLD.workspace_id AND user_id=OLD.user_id AND revoked_at IS NULL;
 INSERT INTO public.project_access_events(id,tenant_id,workspace_id,actor_id,action,data,created_at,updated_at) VALUES(gen_random_uuid(),OLD.tenant_id,OLD.workspace_id,NULLIF(current_setting('platform.user_id',true),'')::bigint,'workspace.association.removed',jsonb_build_object('user_id',OLD.user_id),CURRENT_TIMESTAMP,CURRENT_TIMESTAMP);
 RETURN OLD;
END $fn$;
CREATE TRIGGER revoke_removed_workspace_association BEFORE DELETE ON public.workspace_memberships FOR EACH ROW EXECUTE FUNCTION public.platform_workspace_association_removed();
CREATE OR REPLACE FUNCTION public.platform_workspace_browse(t uuid,w uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
 SELECT t::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM public.workspace_memberships m JOIN public.users u ON u.id=m.user_id AND u.account_status='active' WHERE m.tenant_id=t AND m.workspace_id=w AND m.user_id::text=current_setting('platform.user_id',true) AND m.access_status='active' AND m.access_scope='full');
$fn$;
CREATE OR REPLACE FUNCTION public.platform_run_account_access(t uuid,w uuid,p uuid,r uuid,c uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
 SELECT EXISTS(SELECT 1 FROM public.project_run_accounts a WHERE a.tenant_id=t AND a.workspace_id=w AND a.project_id=p AND a.id::text=current_setting('platform.accounting_run',true) AND a.principal_id::text=current_setting('platform.user_id',true) AND a.tenant_id::text=current_setting('platform.tenant_id',true) AND (r IS NULL OR r=a.id) AND (c IS NULL OR c=a.conversation_id));
$fn$;
CREATE OR REPLACE FUNCTION public.platform_processing_account_access(t uuid,w uuid,p uuid,o uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
 SELECT EXISTS(SELECT 1 FROM public.project_processing_accounts a WHERE a.tenant_id=t AND a.workspace_id=w AND a.project_id=p AND a.id::text=current_setting('platform.accounting_operation',true) AND a.principal_id::text=current_setting('platform.user_id',true) AND a.tenant_id::text=current_setting('platform.tenant_id',true) AND (o IS NULL OR o=a.id));
$fn$;
CREATE OR REPLACE FUNCTION public.platform_processing_account_created() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $fn$
BEGIN
 INSERT INTO public.project_processing_accounts VALUES(NEW.id,NEW.tenant_id,NEW.workspace_id,NEW.project_id,NEW.principal_id);
 RETURN NEW;
END $fn$;
CREATE TRIGGER processing_account_lineage AFTER INSERT ON public.ai_processing_operations FOR EACH ROW EXECUTE FUNCTION public.platform_processing_account_created();
CREATE OR REPLACE FUNCTION public.platform_run_account_created() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $fn$
BEGIN
 INSERT INTO public.project_run_accounts VALUES(NEW.id,NEW.tenant_id,NEW.workspace_id,NEW.project_id,NEW.conversation_id,NEW.principal_id);
 RETURN NEW;
END $fn$;
CREATE TRIGGER run_account_lineage AFTER INSERT ON public.ai_runs FOR EACH ROW EXECUTE FUNCTION public.platform_run_account_created();
CREATE OR REPLACE FUNCTION public.platform_account_identity_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog AS $fn$
BEGIN
 IF (NEW.tenant_id,NEW.workspace_id,NEW.project_id,NEW.principal_id) IS DISTINCT FROM (OLD.tenant_id,OLD.workspace_id,OLD.project_id,OLD.principal_id) THEN RAISE EXCEPTION 'immutable_execution_scope'; END IF;
 IF TG_TABLE_NAME='ai_runs' THEN
  IF NEW.conversation_id IS DISTINCT FROM OLD.conversation_id THEN RAISE EXCEPTION 'immutable_execution_scope'; END IF;
 END IF;
 RETURN NEW;
END $fn$;
CREATE TRIGGER execution_scope_immutable BEFORE UPDATE ON public.ai_runs FOR EACH ROW EXECUTE FUNCTION public.platform_account_identity_immutable();
CREATE TRIGGER execution_scope_immutable BEFORE UPDATE ON public.ai_processing_operations FOR EACH ROW EXECUTE FUNCTION public.platform_account_identity_immutable();
CREATE OR REPLACE FUNCTION public.platform_project_created() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $fn$
DECLARE actor bigint;
BEGIN
 INSERT INTO public.project_access_settings(id,tenant_id,workspace_id,project_id,created_at,updated_at) VALUES(gen_random_uuid(),NEW.tenant_id,NEW.workspace_id,NEW.id,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP);
 actor:=NULLIF(current_setting('platform.user_id',true),'')::bigint;
 IF actor IS NOT NULL AND NEW.tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM public.workspace_memberships m WHERE m.tenant_id=NEW.tenant_id AND m.workspace_id=NEW.workspace_id AND m.user_id=actor AND m.access_status='active') THEN
 INSERT INTO public.project_participants(id,tenant_id,workspace_id,project_id,user_id,role,origin,created_at,updated_at) VALUES(gen_random_uuid(),NEW.tenant_id,NEW.workspace_id,NEW.id,actor,'manager','creator',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP);
 END IF;
 RETURN NEW;
END $fn$;
CREATE TRIGGER project_initial_participation AFTER INSERT ON public.ai_projects FOR EACH ROW EXECUTE FUNCTION public.platform_project_created();
SQL);
        foreach (['project_participants', 'project_teams', 'project_team_members', 'project_team_grants', 'project_access_settings', 'project_access_events'] as $table) {
            $admin = "public.platform_project_role(tenant_id,workspace_id,NULL)='manager'";
            $projectRead = 'public.platform_project_role(tenant_id,workspace_id,project_id) IS NOT NULL';
            $read = match ($table) {
                'project_participants', 'project_team_grants', 'project_access_settings' => $projectRead,
                'project_teams' => "({$admin}) OR EXISTS(SELECT 1 FROM project_team_grants g WHERE g.team_id=project_teams.id AND g.tenant_id=project_teams.tenant_id AND g.workspace_id=project_teams.workspace_id AND g.revoked_at IS NULL AND public.platform_project_role(g.tenant_id,g.workspace_id,g.project_id) IS NOT NULL)",
                'project_team_members' => "({$admin}) OR user_id::text=current_setting('platform.user_id',true)",
                default => $admin,
            };
            $write = in_array($table, ['project_participants', 'project_access_settings']) ? "public.platform_project_role(tenant_id,workspace_id,project_id)='manager'" : ($table === 'project_access_events' ? "({$admin}) OR public.platform_project_role(tenant_id,workspace_id,NULLIF(data->>'project_id','')::uuid)='manager'" : $admin);
            DB::statement("CREATE POLICY participation_read ON {$table} AS RESTRICTIVE FOR SELECT USING ({$read})");
            DB::statement("CREATE POLICY participation_insert ON {$table} AS RESTRICTIVE FOR INSERT WITH CHECK ({$write})");
            DB::statement("CREATE POLICY participation_update ON {$table} AS RESTRICTIVE FOR UPDATE USING ({$write}) WITH CHECK ({$write})");
            DB::statement("CREATE POLICY participation_delete ON {$table} AS RESTRICTIVE FOR DELETE USING ({$write})");
        }
        DB::statement('CREATE POLICY project_participation_create ON ai_projects AS RESTRICTIVE FOR INSERT WITH CHECK (public.platform_workspace_browse(tenant_id,workspace_id))');
        // Restrictive project predicates AND with existing tenant/ownership rules.
        // Also applied by Scope when tests use the trusted migration connection.
        $tables = ['ai_projects', ...self::DIRECT, ...self::WORKSPACE_PRIVATE, ...array_keys(self::INDIRECT)];
        foreach ($tables as $table) {
            $condition = self::predicate($table);
            if ($table === 'ai_projects') {
                DB::statement("CREATE POLICY project_participation_read ON {$table} AS RESTRICTIVE FOR SELECT USING ({$condition})");
            } else {
                DB::statement("CREATE POLICY project_participation_read ON {$table} AS RESTRICTIVE USING ({$condition}) WITH CHECK ({$condition})");
            }
        }

    }

    public function down(): void
    {
        if (! app()->environment('testing') || config('database.connections.migrator.database') !== 'aiblue_platform_test') {
            throw new RuntimeException('Forward-only participation migration: restore through the verified recovery process; never discard access audit data.');
        }
        // Synthetic DatabaseMigrations teardown only. Production recovery uses a
        // complete verified backup; removing policies alone would broaden access.
        foreach (['ai_projects', ...self::DIRECT, ...self::WORKSPACE_PRIVATE, ...array_keys(self::INDIRECT)] as $table) {
            DB::statement("DROP POLICY IF EXISTS project_participation_read ON {$table}");
        }
        foreach (['project_participants', 'project_teams', 'project_team_members', 'project_team_grants', 'project_access_settings', 'project_access_events'] as $table) {
            foreach (['read', 'insert', 'update', 'delete'] as $operation) {
                DB::statement("DROP POLICY participation_{$operation} ON {$table}");
            }
        }
        DB::statement('DROP POLICY project_participation_create ON ai_projects');
        DB::statement('DROP TRIGGER project_initial_participation ON ai_projects');
        DB::statement('DROP TRIGGER run_account_lineage ON ai_runs');
        DB::statement('DROP TRIGGER execution_scope_immutable ON ai_runs');
        DB::statement('DROP TRIGGER execution_scope_immutable ON ai_processing_operations');
        DB::statement('DROP FUNCTION public.platform_account_identity_immutable()');
        DB::statement('DROP FUNCTION public.platform_project_created()');
        DB::statement('DROP FUNCTION public.platform_run_account_created()');
        DB::statement('DROP FUNCTION public.platform_run_account_access(uuid,uuid,uuid,uuid,uuid)');
        DB::statement('DROP FUNCTION public.platform_processing_account_access(uuid,uuid,uuid,uuid)');
        DB::statement('DROP TRIGGER processing_account_lineage ON ai_processing_operations');
        DB::statement('DROP FUNCTION public.platform_processing_account_created()');
        foreach (['project_access_events', 'project_access_settings', 'project_team_grants', 'project_team_members', 'project_teams', 'project_participants', 'project_run_accounts', 'project_processing_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP TRIGGER revoke_removed_workspace_association ON workspace_memberships');
        DB::statement('DROP FUNCTION public.platform_workspace_association_removed()');
        DB::statement('DROP FUNCTION public.platform_project_recipient(uuid,uuid,uuid,bigint)');
        DB::statement('DROP FUNCTION public.platform_project_role(uuid,uuid,uuid)');
        DB::statement('DROP FUNCTION public.platform_workspace_browse(uuid,uuid)');
        Schema::table('invitations', function (Blueprint $t) {
            $t->dropForeign(['tenant_id', 'workspace_id', 'project_id']);
            $t->dropColumn(['project_id', 'project_role', 'declined_at', 'revoked_at']);
        });
        Schema::table('workspace_memberships', fn (Blueprint $t) => $t->dropColumn('access_scope'));
        Schema::table('ai_projects', function (Blueprint $t) {
            $t->dropConstrainedForeignId('default_owner_id');
        });

    }
};
