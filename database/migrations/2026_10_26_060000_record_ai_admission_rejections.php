<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_admission_rejections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('conversation_id');
            $t->foreignId('actor_id')->constrained('users');
            $t->string('reason', 100);
            $t->string('idempotency_sha256', 64);
            $t->jsonb('diagnostics');
            $t->timestamps();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
            $t->foreign(['tenant_id', 'workspace_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_conversations');
            $t->index(['tenant_id', 'workspace_id', 'project_id', 'created_at']);
        });
        DB::statement('ALTER TABLE ai_admission_rejections ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_admission_rejections FORCE ROW LEVEL SECURITY');
        $condition = "tenant_id::text=current_setting('platform.tenant_id',true) AND actor_id::text=current_setting('platform.user_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_admission_rejections.tenant_id AND m.workspace_id=ai_admission_rejections.workspace_id AND m.user_id::text=current_setting('platform.user_id',true))";
        DB::statement("CREATE POLICY scoped_access ON ai_admission_rejections USING ({$condition}) WITH CHECK ({$condition})");
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_admission_rejections FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_admission_rejections');
    }
};
