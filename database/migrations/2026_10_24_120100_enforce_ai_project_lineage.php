<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_profiles', 'ai_conversations', 'ai_runs', 'ai_sources', 'ai_chunks'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_project_identity UNIQUE (tenant_id, workspace_id, project_id, id)");
        }
        foreach ([['ai_runs', 'conversation_id', 'ai_conversations'], ['ai_runs', 'profile_id', 'ai_profiles'], ['ai_sources', 'conversation_id', 'ai_conversations'], ['ai_chunks', 'source_id', 'ai_sources'], ['ai_retrievals', 'chunk_id', 'ai_chunks'], ['ai_retrievals', 'run_id', 'ai_runs'], ['ai_holds', 'run_id', 'ai_runs'], ['ai_usage', 'run_id', 'ai_runs']] as [$table, $column, $parent]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_lineage FOREIGN KEY (tenant_id, workspace_id, project_id, {$column}) REFERENCES {$parent}(tenant_id, workspace_id, project_id, id)");
        }
        DB::statement('ALTER TABLE ai_projects ADD CONSTRAINT published_profile_lineage FOREIGN KEY (tenant_id, workspace_id, id, published_profile) REFERENCES ai_profiles(tenant_id, workspace_id, project_id, id)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_projects DROP CONSTRAINT published_profile_lineage');
        foreach ([['ai_runs', 'conversation_id'], ['ai_runs', 'profile_id'], ['ai_sources', 'conversation_id'], ['ai_chunks', 'source_id'], ['ai_retrievals', 'chunk_id'], ['ai_retrievals', 'run_id'], ['ai_holds', 'run_id'], ['ai_usage', 'run_id']] as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_{$column}_lineage");
        }
        foreach (['ai_profiles', 'ai_conversations', 'ai_runs', 'ai_sources', 'ai_chunks'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_project_identity");
        }
    }
};
