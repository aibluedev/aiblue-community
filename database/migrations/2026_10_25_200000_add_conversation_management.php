<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversations', function (Blueprint $t) {
            $t->timestamp('trashed_at')->nullable();
            $t->bigInteger('run_epoch')->default(1);
            $t->boolean('title_customized')->default(false);
        });
        Schema::table('ai_runs', fn (Blueprint $t) => $t->bigInteger('conversation_epoch')->default(1));
        Schema::create('ai_conversation_preferences', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('conversation_id');
            $t->foreignId('created_by')->constrained('users');
            $t->boolean('pinned')->default(false);
            $t->timestamps();
            $t->unique(['conversation_id', 'created_by']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_conversations');
        });
        DB::statement('ALTER TABLE ai_conversation_preferences ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_conversation_preferences FORCE ROW LEVEL SECURITY');
        $c = "tenant_id::text=current_setting('platform.tenant_id',true) AND created_by::text=current_setting('platform.user_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_conversation_preferences.tenant_id AND m.workspace_id=ai_conversation_preferences.workspace_id AND m.user_id=ai_conversation_preferences.created_by)";
        DB::statement("CREATE POLICY scoped_access ON ai_conversation_preferences USING ({$c}) WITH CHECK ({$c})");
        DB::statement('ALTER TABLE ai_conversations ADD CHECK (run_epoch > 0)');
        DB::statement('ALTER TABLE ai_runs ADD CHECK (conversation_epoch > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_conversation_preferences');
        Schema::table('ai_runs', fn (Blueprint $t) => $t->dropColumn('conversation_epoch'));
        Schema::table('ai_conversations', fn (Blueprint $t) => $t->dropColumn(['trashed_at', 'run_epoch', 'title_customized']));
    }
};
