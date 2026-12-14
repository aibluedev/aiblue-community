<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_share_policies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id')->unique();
            $t->boolean('allow_unlisted')->default(false);
            $t->timestamps();
        });
        Schema::create('ai_conversation_shares', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('conversation_id');
            $t->foreignId('created_by')->constrained('users');
            $t->string('token_hash', 64)->unique();
            $t->text('token');
            $t->text('snapshot');
            $t->string('audience', 16);
            $t->jsonb('recipients');
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestamps();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_conversations');
        });
        foreach (['ai_share_policies', 'ai_conversation_shares'] as $table) {
            DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY scoped_access ON $table USING (tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=$table.tenant_id AND m.workspace_id=$table.workspace_id AND m.user_id::text=current_setting('platform.user_id',true))) WITH CHECK (tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=$table.tenant_id AND m.workspace_id=$table.workspace_id AND m.user_id::text=current_setting('platform.user_id',true)))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_conversation_shares');
        Schema::dropIfExists('ai_share_policies');
    }
};
