<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_project_managers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('user_id')->constrained('users');
            $t->foreignId('granted_by')->constrained('users');
            $t->timestamps();
            $t->unique(['project_id', 'user_id']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
        });
        DB::statement('ALTER TABLE ai_project_managers ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_project_managers FORCE ROW LEVEL SECURITY');
        $c = "tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_project_managers.tenant_id AND m.workspace_id=ai_project_managers.workspace_id AND m.user_id::text=current_setting('platform.user_id',true))";
        DB::statement("CREATE POLICY scoped_access ON ai_project_managers USING ({$c}) WITH CHECK ({$c})");
        Schema::create('ai_configuration_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->foreignId('actor_id')->constrained('users');
            $t->string('action', 60);
            $t->text('data');
            $t->timestamps();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
        });
        DB::statement('ALTER TABLE ai_configuration_events ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_configuration_events FORCE ROW LEVEL SECURITY');
        $auditCondition = str_replace('ai_project_managers', 'ai_configuration_events', $c);
        DB::statement("CREATE POLICY scoped_access ON ai_configuration_events USING ({$auditCondition}) WITH CHECK ({$auditCondition})");
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_configuration_events FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        Schema::table('ai_instruction_drafts', function (Blueprint $t) {
            $t->string('title', 100)->nullable();
            $t->uuid('base_profile_id')->nullable();
        });
        DB::statement('ALTER TABLE ai_instruction_drafts DROP CONSTRAINT IF EXISTS ai_instruction_drafts_check');
        DB::statement("ALTER TABLE ai_instruction_drafts ADD CONSTRAINT ai_instruction_drafts_kind_check CHECK (kind IN ('guided','advanced','assistant') AND lock_version>0)");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_configuration_events');
        Schema::dropIfExists('ai_project_managers');
        DB::statement('ALTER TABLE ai_instruction_drafts DROP CONSTRAINT IF EXISTS ai_instruction_drafts_kind_check');
        Schema::table('ai_instruction_drafts', fn (Blueprint $t) => $t->dropColumn(['title', 'base_profile_id']));
    }
};
