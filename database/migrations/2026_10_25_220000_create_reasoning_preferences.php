<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_reasoning_preferences', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->foreignId('created_by')->constrained('users');
            $t->string('provider', 20);
            $t->string('model', 100);
            $t->string('selection', 60);
            $t->timestamps();
            $t->unique(['project_id', 'created_by', 'provider', 'model']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
        });
        DB::statement('ALTER TABLE ai_reasoning_preferences ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_reasoning_preferences FORCE ROW LEVEL SECURITY');
        $c = "tenant_id::text=current_setting('platform.tenant_id',true) AND created_by::text=current_setting('platform.user_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_reasoning_preferences.tenant_id AND m.workspace_id=ai_reasoning_preferences.workspace_id AND m.user_id=ai_reasoning_preferences.created_by)";
        DB::statement("CREATE POLICY scoped_access ON ai_reasoning_preferences USING ({$c}) WITH CHECK ({$c})");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_reasoning_preferences');
    }
};
