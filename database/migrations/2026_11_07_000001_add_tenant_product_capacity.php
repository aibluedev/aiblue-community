<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_projects', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });
        DB::statement('DROP INDEX ai_one_default_project');
        DB::statement('CREATE UNIQUE INDEX ai_one_default_project ON ai_projects (workspace_id,COALESCE(default_owner_id,0)) WHERE is_default AND archived_at IS NULL');
        DB::statement('CREATE INDEX ai_projects_active_capacity ON ai_projects (tenant_id) WHERE archived_at IS NULL');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.platform_tenant_capacity_counts(t uuid)
            RETURNS TABLE (workspaces bigint, projects bigint)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
              SELECT (SELECT count(*) FROM public.workspaces w WHERE w.tenant_id=t),
                     (SELECT count(*) FROM public.ai_projects p WHERE p.tenant_id=t AND p.archived_at IS NULL)
              WHERE t::text=current_setting('platform.tenant_id',true)
              AND EXISTS (
                SELECT 1 FROM public.tenant_memberships m
                JOIN public.users u ON u.id=m.user_id AND u.account_status='active'
                WHERE m.tenant_id=t AND m.user_id::text=current_setting('platform.user_id',true)
              );
            $fn$;
            REVOKE ALL ON FUNCTION public.platform_tenant_capacity_counts(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.platform_tenant_capacity_counts(uuid) TO platform_runtime;
            SQL);
    }

    public function down(): void
    {
        if (! app()->environment('testing') && DB::table('ai_projects')->whereNotNull('archived_at')->exists()) {
            throw new RuntimeException('Archived project state requires forward recovery.');
        }

        DB::statement('DROP FUNCTION public.platform_tenant_capacity_counts(uuid)');
        DB::statement('DROP INDEX ai_projects_active_capacity');
        DB::statement('DROP INDEX ai_one_default_project');
        Schema::table('ai_projects', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
        DB::statement('CREATE UNIQUE INDEX ai_one_default_project ON ai_projects (workspace_id,COALESCE(default_owner_id,0)) WHERE is_default');
    }
};
