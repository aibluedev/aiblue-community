<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_projects', function (Blueprint $t) {
            $t->boolean('is_default')->default(false);
        });
        DB::statement('CREATE UNIQUE INDEX ai_one_default_project ON ai_projects (workspace_id) WHERE is_default');
        Schema::table('ai_credentials', function (Blueprint $t) {
            $t->string('default_model', 100)->nullable();
        });
        // Preserve the owner's existing first explicit selection; never upgrade models silently.
        DB::statement("UPDATE ai_credentials SET default_model = models->0->>'id' WHERE jsonb_array_length(models) > 0");
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->timestamp('detached_at')->nullable();
            $t->uuid('promoted_from')->nullable()->unique();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'promoted_from'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_sources');
        });
        // Existing knowledge keeps its visibility. A legacy optional conversation association is not its ACL.
        DB::statement("UPDATE ai_sources SET conversation_id = NULL WHERE kind = 'knowledge'");
        DB::statement("ALTER TABLE ai_sources ADD CONSTRAINT ai_source_scope CHECK ((kind = 'knowledge' AND conversation_id IS NULL) OR (kind = 'attachment' AND conversation_id IS NOT NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_sources DROP CONSTRAINT ai_source_scope');
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->dropForeign(['tenant_id', 'workspace_id', 'project_id', 'promoted_from']);
            $t->dropColumn(['detached_at', 'promoted_from']);
        });
        Schema::table('ai_credentials', fn (Blueprint $t) => $t->dropColumn('default_model'));
        Schema::table('ai_projects', fn (Blueprint $t) => $t->dropColumn('is_default'));
    }
};
