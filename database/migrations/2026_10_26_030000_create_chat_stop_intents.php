<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_stop_intents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('conversation_id');
            $t->foreignId('principal_id')->constrained('users');
            $t->string('mutation_key', 80);
            $t->timestamps();
            $t->unique(['workspace_id', 'principal_id', 'mutation_key']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_conversations');
        });
        DB::statement('ALTER TABLE ai_stop_intents ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_stop_intents FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY scoped_access ON ai_stop_intents USING (tenant_id::text=current_setting('platform.tenant_id',true) AND principal_id::text=current_setting('platform.user_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_stop_intents.tenant_id AND m.workspace_id=ai_stop_intents.workspace_id AND m.user_id=ai_stop_intents.principal_id)) WITH CHECK (tenant_id::text=current_setting('platform.tenant_id',true) AND principal_id::text=current_setting('platform.user_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_stop_intents.tenant_id AND m.workspace_id=ai_stop_intents.workspace_id AND m.user_id=ai_stop_intents.principal_id))");
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_stop_intents FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_stop_intents');
    }
};
