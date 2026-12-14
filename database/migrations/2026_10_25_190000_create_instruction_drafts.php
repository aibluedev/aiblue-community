<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_instruction_drafts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->foreignId('created_by')->constrained('users');
            $t->string('kind');
            $t->bigInteger('lock_version')->default(1);
            $t->uuid('profile_id');
            $t->string('mutation_key', 80)->nullable();
            $t->string('mutation_hash', 64)->nullable();
            $t->timestamps();
            $t->unique(['project_id', 'created_by', 'kind']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'profile_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_profiles');
        });
        DB::statement('ALTER TABLE ai_instruction_drafts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_instruction_drafts FORCE ROW LEVEL SECURITY');
        $c = "tenant_id::text = current_setting('platform.tenant_id',true) AND created_by::text = current_setting('platform.user_id',true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_instruction_drafts.tenant_id AND m.workspace_id=ai_instruction_drafts.workspace_id AND m.user_id=ai_instruction_drafts.created_by)";
        DB::statement("CREATE POLICY scoped_access ON ai_instruction_drafts USING ({$c}) WITH CHECK ({$c})");
        DB::statement("ALTER TABLE ai_instruction_drafts ADD CHECK (kind IN ('guided','advanced') AND lock_version > 0)");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_instruction_drafts');
    }
};
