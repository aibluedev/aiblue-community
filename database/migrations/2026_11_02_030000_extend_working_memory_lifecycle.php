<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_memories', function (Blueprint $t) {
            $t->uuid('superseded_by')->nullable();
            $t->foreign(['tenant_id', 'workspace_id', 'superseded_by'], 'memory_replacement_scope')->references(['tenant_id', 'workspace_id', 'id'])->on('ai_memories');
        });
        DB::statement("ALTER TABLE ai_memories ADD CONSTRAINT working_memory_status CHECK (status IN ('draft','active','forgotten','proposed','corrected','disputed','superseded','restricted','expired','deleted'))");
        DB::statement('ALTER TABLE ai_memories ADD CONSTRAINT working_memory_replacement_not_self CHECK (superseded_by IS NULL OR superseded_by <> id)');
        Schema::table('ai_memory_versions', function (Blueprint $t) {
            $t->string('claim_key_hash', 64)->nullable()->index();
            $t->string('semantic_type', 40)->default('unclassified');
            $t->string('evidence_status', 30)->default('reported');
        });
        Schema::table('ai_memory_events', fn (Blueprint $t) => $t->text('note_ciphertext')->nullable());
        Schema::create('ai_memory_index_exclusions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('memory_id');
            $t->foreignId('created_by')->constrained('users');
            $t->string('reason', 30);
            $t->timestamps();
            $t->unique(['tenant_id', 'workspace_id', 'memory_id']);
            $t->foreign(['tenant_id', 'workspace_id', 'memory_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_memories');
        });
        DB::statement('ALTER TABLE ai_memory_index_exclusions ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_memory_index_exclusions FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY scoped_access ON ai_memory_index_exclusions USING (tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS (SELECT 1 FROM ai_memories m WHERE m.tenant_id=ai_memory_index_exclusions.tenant_id AND m.workspace_id=ai_memory_index_exclusions.workspace_id AND m.id=ai_memory_index_exclusions.memory_id)) WITH CHECK (tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS (SELECT 1 FROM ai_memories m WHERE m.tenant_id=ai_memory_index_exclusions.tenant_id AND m.workspace_id=ai_memory_index_exclusions.workspace_id AND m.id=ai_memory_index_exclusions.memory_id))");
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_memory_index_exclusions FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_memory_index_exclusions');
        DB::statement('ALTER TABLE ai_memories DROP CONSTRAINT working_memory_status');
        DB::statement('ALTER TABLE ai_memories DROP CONSTRAINT working_memory_replacement_not_self');
        Schema::table('ai_memory_events', fn (Blueprint $t) => $t->dropColumn('note_ciphertext'));
        Schema::table('ai_memory_versions', fn (Blueprint $t) => $t->dropColumn(['claim_key_hash', 'semantic_type', 'evidence_status']));
        Schema::table('ai_memories', function (Blueprint $t) {
            $t->dropForeign('memory_replacement_scope');
            $t->dropColumn('superseded_by');
        });
    }
};
