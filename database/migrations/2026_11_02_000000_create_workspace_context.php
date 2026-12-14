<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_workspace_contexts', 'ai_workspace_context_versions', 'ai_workspace_context_drafts', 'ai_workspace_context_events', 'ai_workspace_context_mutations'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->unique(['tenant_id', 'workspace_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
                if ($name === 'ai_workspace_contexts') {
                    $t->unique(['tenant_id', 'workspace_id']);
                    $t->uuid('active_version_id')->nullable();
                    $t->bigInteger('lock_version')->default(1);
                    $t->foreignId('activated_by')->nullable()->constrained('users');
                    $t->timestamp('activated_at')->nullable();
                } else {
                    $t->uuid('context_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'context_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_workspace_contexts');
                    $t->foreignId('created_by')->constrained('users');
                    if ($name === 'ai_workspace_context_versions') {
                        $t->integer('number');
                        $t->integer('schema_version');
                        $t->text('content');
                        $t->string('digest', 64);
                        $t->unique(['context_id', 'number']);
                    } elseif ($name === 'ai_workspace_context_mutations') {
                        $t->string('mutation_key', 80);
                        $t->string('request_hash', 64);
                        $t->jsonb('result');
                        $t->unique(['context_id', 'created_by', 'mutation_key'], 'workspace_context_mutation_identity');
                    } else {
                        $t->uuid('version_id')->nullable();
                        $t->foreign(['tenant_id', 'workspace_id', 'version_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_workspace_context_versions');
                        if ($name === 'ai_workspace_context_drafts') {
                            $t->bigInteger('lock_version')->default(1);
                            $t->bigInteger('base_revision');
                            $t->unique(['context_id', 'created_by']);
                        } else {
                            $t->string('action', 40);
                            $t->bigInteger('revision');
                        }
                    }
                }
                $t->timestamps();
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = {$name}.tenant_id AND m.workspace_id = {$name}.workspace_id AND m.user_id::text = current_setting('platform.user_id', true) AND m.access_status = 'active')";
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
        }
        Schema::table('ai_workspace_contexts', fn (Blueprint $t) => $t->foreign(['tenant_id', 'workspace_id', 'active_version_id'], 'workspace_context_active_version')->references(['tenant_id', 'workspace_id', 'id'])->on('ai_workspace_context_versions'));
        foreach (['ai_workspace_context_versions', 'ai_workspace_context_events', 'ai_workspace_context_mutations'] as $name) {
            DB::statement("CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON {$name} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
        }
    }

    public function down(): void
    {
        Schema::table('ai_workspace_contexts', fn (Blueprint $t) => $t->dropForeign('workspace_context_active_version'));
        foreach (['ai_workspace_context_mutations', 'ai_workspace_context_events', 'ai_workspace_context_drafts', 'ai_workspace_context_versions', 'ai_workspace_contexts'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
