<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_module_licenses', function (Blueprint $t) {
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('product');
            $t->uuid('order_id');
            $t->uuid('grant_id');
            $t->text('envelope');
            $t->primary(['tenant_id', 'product']);
            $t->unique(['tenant_id', 'grant_id']);
            $t->unique('order_id');
        });
        Schema::create('tenant_module_assignments', function (Blueprint $t) {
            $t->uuid('tenant_id');
            $t->uuid('grant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id')->nullable();
            $t->foreign(['tenant_id', 'grant_id'])->references(['tenant_id', 'grant_id'])->on('tenant_module_licenses')->cascadeOnDelete();
            $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces')->cascadeOnDelete();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects')->cascadeOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX tenant_module_assignment_scope ON tenant_module_assignments (tenant_id,grant_id,workspace_id,project_id) NULLS NOT DISTINCT');
        foreach (['tenant_module_licenses', 'tenant_module_assignments'] as $table) {
            DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            $scope = "tenant_id::text = current_setting('platform.tenant_id', true)";
            $admin = "exists (select 1 from tenant_memberships m where m.tenant_id=$table.tenant_id and m.user_id::text=current_setting('platform.user_id',true) and m.role='admin')";
            DB::statement("CREATE POLICY tenant_read ON $table FOR SELECT USING ($scope)");
            DB::statement("CREATE POLICY tenant_admin ON $table FOR ALL USING ($scope AND $admin) WITH CHECK ($scope AND $admin)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_module_assignments');
        Schema::dropIfExists('tenant_module_licenses');
    }
};
