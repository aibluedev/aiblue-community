<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversations', fn (Blueprint $t) => $t->boolean('scoped_execution')->default(false));
        $tables = ['ai_execution_envelopes', 'ai_execution_allocations'];
        foreach ($tables as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->uuid('project_id');
                $t->foreignId('principal_id')->constrained('users');
                $t->timestampsTz();
                $t->timestampTz('closed_at')->nullable();
                $t->text('snapshot');
                $t->string('digest', 64);
                $t->unique(['tenant_id', 'workspace_id', 'project_id', 'principal_id', 'id'], $t->getTable().'_identity');
                $t->foreign(['tenant_id', 'workspace_id', 'project_id'], $t->getTable().'_project')->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
            });
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            $scope = "tenant_id::text = current_setting('platform.tenant_id', true)
                AND principal_id::text = current_setting('platform.user_id', true)
                AND public.platform_project_role(tenant_id,workspace_id,project_id) IS NOT NULL";
            DB::statement("CREATE POLICY scoped_owner ON {$table} USING ({$scope}) WITH CHECK ({$scope})");
        }
        Schema::table('ai_execution_envelopes', function (Blueprint $t) {
            $t->string('module', 100);
            $t->uuid('operation');
            $t->string('request_hash', 64);
            $t->unique(['project_id', 'module', 'operation']);
        });
        Schema::table('ai_execution_allocations', function (Blueprint $t) {
            $t->uuid('envelope_id');
            $t->string('stage', 40);
            $t->uuid('run_id')->nullable()->unique();
            $t->unique(['envelope_id', 'stage']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'principal_id', 'envelope_id'], 'ai_execution_allocations_envelope')
                ->references(['tenant_id', 'workspace_id', 'project_id', 'principal_id', 'id'])->on('ai_execution_envelopes');
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'run_id'], 'ai_execution_allocations_run')
                ->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_runs');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_execution_allocations');
        Schema::dropIfExists('ai_execution_envelopes');
        Schema::table('ai_conversations', fn (Blueprint $t) => $t->dropColumn('scoped_execution'));
    }
};
