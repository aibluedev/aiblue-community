<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_memories', 'ai_memory_versions', 'ai_memory_events', 'ai_memory_preferences'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->unique(['tenant_id', 'workspace_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
                if (in_array($name, ['ai_memories', 'ai_memory_preferences'], true)) {
                    $t->foreignId('owner_id')->constrained('users');
                    $t->uuid('project_id')->nullable();
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                    $t->bigInteger('lock_version')->default(1);
                    if ($name === 'ai_memories') {
                        $t->string('scope', 20);
                        $t->string('status', 20)->default('draft');
                        $t->uuid('active_version_id')->nullable();
                        $t->timestamp('expires_at')->nullable();
                    } else {
                        $t->boolean('personal')->default(false);
                        $t->boolean('project')->default(false);
                        $t->boolean('workspace')->default(false);
                        $t->unique(['tenant_id', 'workspace_id', 'project_id', 'owner_id'], 'memory_preference_identity');
                    }
                } else {
                    $t->uuid('memory_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'memory_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_memories');
                    $t->foreignId('created_by')->constrained('users');
                    if ($name === 'ai_memory_versions') {
                        $t->integer('number');
                        $t->text('content');
                        $t->text('search_terms');
                        $t->string('digest', 64);
                        $t->string('index_key_id', 64);
                        $t->unique(['memory_id', 'number']);
                    } else {
                        $t->string('action', 30);
                        $t->string('mutation_key', 80);
                        $t->string('request_hash', 64);
                        $t->jsonb('result');
                        $t->unique(['workspace_id', 'created_by', 'mutation_key'], 'memory_mutation_identity');
                    }
                }
                $t->timestamps();
            });
        }
        DB::statement("ALTER TABLE ai_memory_versions ADD COLUMN search tsvector GENERATED ALWAYS AS (to_tsvector('simple', search_terms)) STORED");
        DB::statement('CREATE INDEX memory_search ON ai_memory_versions USING GIN(search)');
        Schema::table('ai_memories', fn (Blueprint $t) => $t->foreign(['tenant_id', 'workspace_id', 'active_version_id'], 'memory_active_version')->references(['tenant_id', 'workspace_id', 'id'])->on('ai_memory_versions'));
        foreach (['ai_memories', 'ai_memory_versions', 'ai_memory_events', 'ai_memory_preferences'] as $name) {
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $scope = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = {$name}.tenant_id AND m.workspace_id = {$name}.workspace_id AND m.user_id::text = current_setting('platform.user_id', true) AND m.access_status = 'active')";
            $privacy = match ($name) {
                'ai_memories' => "(scope <> 'personal' OR owner_id::text = current_setting('platform.user_id', true))",
                'ai_memory_preferences' => "owner_id::text = current_setting('platform.user_id', true)",
                default => "EXISTS (SELECT 1 FROM ai_memories x WHERE x.tenant_id = {$name}.tenant_id AND x.workspace_id = {$name}.workspace_id AND x.id = {$name}.memory_id)",
            };
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$scope} AND {$privacy}) WITH CHECK ({$scope} AND {$privacy})");
        }
        foreach (['ai_memory_versions', 'ai_memory_events'] as $name) {
            DB::statement("CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON {$name} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
        }
    }

    public function down(): void
    {
        Schema::table('ai_memories', fn (Blueprint $t) => $t->dropForeign('memory_active_version'));
        foreach (['ai_memory_preferences', 'ai_memory_events', 'ai_memory_versions', 'ai_memories'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
