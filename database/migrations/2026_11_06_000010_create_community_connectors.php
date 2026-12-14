<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['connector_accounts', 'connector_items', 'connector_oauth_states'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->uuid('project_id');
                $t->unique(['tenant_id', 'workspace_id', 'project_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                if ($name === 'connector_accounts') {
                    $t->string('provider', 30);
                    $t->foreignId('created_by')->constrained('users');
                    $t->text('credentials')->nullable();
                    $t->jsonb('selection')->default('[]');
                    $t->string('status', 30)->default('connected');
                    $t->uuid('generation');
                    $t->unique(['project_id', 'provider']);
                } elseif ($name === 'connector_items') {
                    $t->uuid('account_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'account_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('connector_accounts');
                    $t->string('remote_key', 64);
                    $t->jsonb('selection');
                    $t->uuid('generation');
                    $t->uuid('source_id')->nullable();
                    $t->boolean('enabled')->default(true);
                    $t->unique(['account_id', 'remote_key']);
                } else {
                    $t->string('provider', 30);
                    $t->foreignId('created_by')->constrained('users');
                    $t->string('state_hash', 64)->unique();
                    $t->string('session_hash', 64);
                    $t->text('verifier');
                    $t->timestampTz('expires_at');
                    $t->timestampTz('consumed_at')->nullable();
                }
                $t->timestampsTz();
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text=current_setting('platform.tenant_id',true) AND public.platform_project_role(tenant_id,workspace_id,project_id) IS NOT NULL";
            DB::statement("CREATE POLICY connector_scope ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
            $write = "public.platform_project_role(tenant_id,workspace_id,project_id)='manager'";
            foreach (['INSERT' => 'WITH CHECK', 'UPDATE' => 'USING', 'DELETE' => 'USING'] as $operation => $clause) {
                DB::statement("CREATE POLICY connector_{$operation} ON {$name} AS RESTRICTIVE FOR {$operation} {$clause} ({$write})");
            }
        }
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->uuid('connector_item_id')->nullable();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'connector_item_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('connector_items');
        });
        // Reuse the existing role resolver for a publishing delegate without
        // widening the caller's context. Always restore the setting, even on error.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.platform_connector_delegate(t uuid,w uuid,p uuid,u bigint) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $fn$
DECLARE previous text; allowed boolean;
BEGIN
 IF public.platform_project_role(t,w,p) IS NULL THEN RETURN false; END IF;
 previous:=current_setting('platform.user_id',true);
 BEGIN
  PERFORM set_config('platform.user_id',u::text,true);
  allowed:=COALESCE(public.platform_project_role(t,w,p)='manager',false);
 EXCEPTION WHEN OTHERS THEN
  PERFORM set_config('platform.user_id',COALESCE(previous,''),true);
  RAISE;
 END;
 PERFORM set_config('platform.user_id',COALESCE(previous,''),true);
 RETURN allowed;
END $fn$;
SQL);
    }

    public function down(): void
    {
        if (! app()->environment('testing') || config('database.connections.migrator.database') !== 'aiblue_platform_test') {
            throw new RuntimeException('Connector records are persistent; use forward repair.');
        }
        DB::statement('DROP FUNCTION IF EXISTS public.platform_connector_delegate(uuid,uuid,uuid,bigint)');
        Schema::table('ai_sources', fn (Blueprint $t) => $t->dropForeign(['tenant_id', 'workspace_id', 'project_id', 'connector_item_id']));
        Schema::table('ai_sources', fn (Blueprint $t) => $t->dropColumn('connector_item_id'));
        foreach (['connector_oauth_states', 'connector_items', 'connector_accounts'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
