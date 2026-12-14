<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = ['ai_processing_settings', 'ai_processing_operations', 'ai_processing_usage', 'ai_source_indexes', 'ai_embeddings'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->timestamps();
                $t->unique(['tenant_id', 'workspace_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
                if ($name === 'ai_processing_settings') {
                    $t->string('feature', 32);
                    $t->string('backend', 32);
                    $t->string('model', 100);
                    $t->integer('dimensions')->default(512);
                    $t->integer('generation')->default(1);
                    $t->boolean('enabled')->default(false);
                    $t->bigInteger('budget_limit')->default(0);
                    $t->bigInteger('used')->default(0);
                    $t->bigInteger('reserved')->default(0);
                    $t->unique(['workspace_id', 'feature']);
                } else {
                    $t->uuid('project_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                    if ($name === 'ai_processing_operations') {
                        $t->foreignId('principal_id')->constrained('users');
                        $t->string('feature', 32);
                        $t->string('mutation_key', 80);
                        $t->string('input_hash', 64);
                        $t->uuid('setting_id');
                        $t->integer('generation');
                        $t->text('payload');
                        $t->text('result')->nullable();
                        $t->string('state', 24)->default('queued');
                        $t->bigInteger('held');
                        $t->string('error_code', 100)->nullable();
                        $t->unique(['project_id', 'principal_id', 'feature', 'mutation_key']);
                    } elseif ($name === 'ai_processing_usage') {
                        $t->uuid('operation_id')->unique();
                        $t->bigInteger('units');
                        $t->text('usage');
                        $t->string('basis', 60);
                        $t->foreign(['tenant_id', 'workspace_id', 'operation_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_processing_operations');
                    } elseif ($name === 'ai_source_indexes') {
                        $t->uuid('source_id');
                        $t->uuid('setting_id');
                        $t->integer('generation');
                        $t->string('status', 24)->default('queued');
                        $t->integer('processed')->default(0);
                        $t->integer('total')->default(0);
                        $t->text('remote')->nullable();
                        $t->string('error_code', 100)->nullable();
                        $t->unique(['source_id', 'setting_id', 'generation']);
                        $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'source_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_sources');
                    } else {
                        $t->uuid('source_id');
                        $t->uuid('chunk_id');
                        $t->uuid('setting_id');
                        $t->integer('generation');
                        $t->integer('dimensions');
                        $t->text('vector');
                        $t->unique(['chunk_id', 'setting_id', 'generation']);
                        $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'chunk_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_chunks');
                    }
                }
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $c = "tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.tenant_id={$name}.tenant_id AND m.workspace_id={$name}.workspace_id AND m.user_id::text=current_setting('platform.user_id',true))";
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$c}) WITH CHECK ({$c})");
        }
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_processing_usage FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        DB::statement("CREATE INDEX ai_chunks_keyword ON ai_chunks USING gin(to_tsvector('simple', content))");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ai_chunks_keyword');
        foreach (array_reverse($this->tables) as $t) {
            Schema::dropIfExists($t);
        }
    }
};
