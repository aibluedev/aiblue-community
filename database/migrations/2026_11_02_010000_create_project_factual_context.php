<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_project_contexts', 'ai_project_context_versions'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->uuid('project_id');
                $t->unique(['tenant_id', 'workspace_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                if ($name === 'ai_project_contexts') {
                    $t->unique(['tenant_id', 'workspace_id', 'project_id']);
                    $t->uuid('active_version_id')->nullable();
                    $t->bigInteger('lock_version')->default(1);
                } else {
                    $t->foreignId('created_by')->constrained('users');
                    $t->integer('number');
                    $t->bigInteger('base_revision');
                    $t->text('content');
                    $t->string('digest', 64);
                    $t->unique(['project_id', 'number']);
                }
                $t->timestamps();
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = {$name}.tenant_id AND m.workspace_id = {$name}.workspace_id AND m.user_id::text = current_setting('platform.user_id', true) AND m.access_status = 'active')";
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
        }
        Schema::table('ai_project_contexts', fn (Blueprint $t) => $t->foreign(['tenant_id', 'workspace_id', 'active_version_id'], 'project_context_active_version')->references(['tenant_id', 'workspace_id', 'id'])->on('ai_project_context_versions'));
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_project_context_versions FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
    }

    public function down(): void
    {
        Schema::table('ai_project_contexts', fn (Blueprint $t) => $t->dropForeign('project_context_active_version'));
        Schema::dropIfExists('ai_project_context_versions');
        Schema::dropIfExists('ai_project_contexts');
    }
};
