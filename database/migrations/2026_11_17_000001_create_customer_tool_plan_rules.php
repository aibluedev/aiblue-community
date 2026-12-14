<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_tool_plan_rules', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('workspace_id');
            $table->uuid('project_id')->nullable();
            $table->string('tool', 100);
            $table->jsonb('plans');
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects')->cascadeOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX customer_tool_plan_scope ON customer_tool_plan_rules (tenant_id, workspace_id, project_id, tool) NULLS NOT DISTINCT');
        DB::statement('ALTER TABLE customer_tool_plan_rules ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE customer_tool_plan_rules FORCE ROW LEVEL SECURITY');
        $tenant = "tenant_id::text = current_setting('platform.tenant_id', true)";
        $member = "EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = customer_tool_plan_rules.tenant_id AND m.workspace_id = customer_tool_plan_rules.workspace_id AND m.user_id::text = current_setting('platform.user_id', true) AND m.access_status = 'active')";
        $read = "(CASE WHEN project_id IS NULL THEN {$member} ELSE public.platform_project_role(tenant_id, workspace_id, project_id) IS NOT NULL END)";
        $write = "public.platform_project_role(tenant_id, workspace_id, project_id) = 'manager'";
        DB::statement("CREATE POLICY customer_tool_plan_read ON customer_tool_plan_rules FOR SELECT USING ({$tenant} AND {$read})");
        DB::statement("CREATE POLICY customer_tool_plan_insert ON customer_tool_plan_rules FOR INSERT WITH CHECK ({$tenant} AND {$write})");
        DB::statement("CREATE POLICY customer_tool_plan_update ON customer_tool_plan_rules FOR UPDATE USING ({$tenant} AND {$write}) WITH CHECK ({$tenant} AND {$write})");
        DB::statement("CREATE POLICY customer_tool_plan_delete ON customer_tool_plan_rules FOR DELETE USING ({$tenant} AND {$write})");
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_tool_plan_rules');
    }
};
