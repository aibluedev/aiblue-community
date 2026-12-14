<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_core_bindings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->unique(['tenant_id', 'workspace_id', 'id']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
            $t->string('package_id', 100);
            $t->string('version', 100);
            $t->string('digest', 64);
            $t->bigInteger('bytes');
            $t->string('activation')->default('evaluation');
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('activated_by')->constrained('users');
            $t->timestamps();
        });
        DB::statement('ALTER TABLE ai_core_bindings ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_core_bindings FORCE ROW LEVEL SECURITY');
        $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = ai_core_bindings.tenant_id AND m.workspace_id = ai_core_bindings.workspace_id AND m.user_id::text = current_setting('platform.user_id', true))";
        DB::statement("CREATE POLICY scoped_access ON ai_core_bindings USING ({$condition}) WITH CHECK ({$condition})");
        Schema::table('ai_projects', function (Blueprint $t) {
            $t->uuid('core_binding_id')->nullable();
            $t->foreign(['tenant_id', 'workspace_id', 'core_binding_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_core_bindings');
        });
        DB::statement("CREATE OR REPLACE FUNCTION ai_core_binding_immutable() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF (to_jsonb(NEW) - ''revoked_at'' - ''updated_at'') IS DISTINCT FROM (to_jsonb(OLD) - ''revoked_at'' - ''updated_at'') OR OLD.revoked_at IS NOT NULL THEN RAISE EXCEPTION ''immutable_core_activation''; END IF; RETURN NEW; END'");
        DB::statement('CREATE TRIGGER immutable_activation BEFORE UPDATE ON ai_core_bindings FOR EACH ROW EXECUTE FUNCTION ai_core_binding_immutable()');
        DB::statement('CREATE TRIGGER immutable_record BEFORE DELETE ON ai_core_bindings FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
    }

    public function down(): void
    {
        Schema::table('ai_projects', function (Blueprint $t) {
            $t->dropForeign(['tenant_id', 'workspace_id', 'core_binding_id']);
            $t->dropColumn('core_binding_id');
        });
        Schema::dropIfExists('ai_core_bindings');
        DB::statement('DROP FUNCTION IF EXISTS ai_core_binding_immutable()');
    }
};
