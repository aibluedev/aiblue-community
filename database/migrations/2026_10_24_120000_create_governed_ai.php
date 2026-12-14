<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = ['ai_projects', 'ai_profiles', 'ai_packages', 'ai_credentials', 'ai_conversations', 'ai_messages', 'ai_runs', 'ai_attempts', 'ai_events', 'ai_holds', 'ai_usage', 'ai_sources', 'ai_chunks', 'ai_retrievals'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->unique(['tenant_id', 'workspace_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
                if (in_array($name, ['ai_profiles', 'ai_conversations', 'ai_runs', 'ai_sources', 'ai_chunks', 'ai_retrievals', 'ai_holds', 'ai_usage'])) {
                    $t->uuid('project_id');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                }
                switch ($name) {
                    case 'ai_projects':
                        $t->string('name', 100);
                        $t->jsonb('brand');
                        $t->uuid('published_profile')->nullable();
                        $t->bigInteger('budget_limit')->default(100000);
                        $t->bigInteger('budget_used')->default(0);
                        $t->bigInteger('budget_reserved')->default(0);
                        break;
                    case 'ai_profiles':
                        $t->unsignedInteger('version');
                        $t->text('configuration');
                        $t->string('digest', 64);
                        $t->unique(['project_id', 'version']);
                        break;
                    case 'ai_packages':
                        $t->string('name', 100);
                        $t->string('kind');
                        $t->string('version', 40);
                        $t->text('configuration');
                        $t->string('digest', 64);
                        $t->boolean('approved')->default(false);
                        $t->unique(['workspace_id', 'name', 'version']);
                        break;
                    case 'ai_credentials':
                        $t->string('provider');
                        $t->text('secret');
                        $t->string('fingerprint', 16);
                        $t->jsonb('models');
                        $t->timestamp('verified_at')->nullable();
                        $t->boolean('spending_enabled')->default(false);
                        $t->unique(['workspace_id', 'provider']);
                        break;
                    case 'ai_conversations':
                        $t->string('title', 100);
                        $t->foreignId('created_by')->constrained('users');
                        break;
                    case 'ai_messages':
                        $t->uuid('conversation_id');
                        $t->foreign(['tenant_id', 'workspace_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_conversations');
                        $t->string('role');
                        $t->text('content');
                        $t->uuid('run_id')->nullable();
                        break;
                    case 'ai_runs':
                        $t->uuid('conversation_id');
                        $t->foreign(['tenant_id', 'workspace_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_conversations');
                        $t->foreignId('principal_id')->constrained('users');
                        $t->string('idempotency_key', 80);
                        $t->string('request_hash', 64);
                        $t->uuid('profile_id');
                        $t->text('snapshot');
                        $t->string('snapshot_digest', 64);
                        $t->string('state');
                        $t->text('output')->default('');
                        $t->string('error_code')->nullable();
                        $t->boolean('cancel_requested')->default(false);
                        $t->jsonb('metrics');
                        $t->timestamp('lease_until')->nullable();
                        $t->unique(['workspace_id', 'principal_id', 'idempotency_key']);
                        break;
                    case 'ai_attempts':
                        $t->uuid('run_id');
                        $t->foreign(['tenant_id', 'workspace_id', 'run_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
                        $t->unsignedInteger('step');
                        $t->uuid('fence');
                        $t->string('state');
                        $t->string('response_id')->nullable();
                        $t->jsonb('usage')->nullable();
                        $t->unique(['run_id', 'step']);
                        break;
                    case 'ai_events':
                        $t->uuid('run_id');
                        $t->foreign(['tenant_id', 'workspace_id', 'run_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
                        $t->unsignedInteger('sequence');
                        $t->string('type');
                        $t->jsonb('data');
                        $t->unique(['run_id', 'sequence']);
                        break;
                    case 'ai_holds':
                        $t->uuid('run_id')->unique();
                        $t->bigInteger('units');
                        $t->string('state');
                        $t->foreign(['tenant_id', 'workspace_id', 'run_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
                        break;
                    case 'ai_usage':
                        $t->uuid('run_id');
                        $t->uuid('attempt_id')->unique();
                        $t->jsonb('usage');
                        $t->bigInteger('units');
                        $t->string('basis');
                        $t->foreign(['tenant_id', 'workspace_id', 'run_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
                        $t->foreign(['tenant_id', 'workspace_id', 'attempt_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_attempts');
                        break;
                    case 'ai_sources':
                        $t->uuid('conversation_id')->nullable();
                        $t->foreign(['tenant_id', 'workspace_id', 'conversation_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_conversations');
                        $t->string('name', 160);
                        $t->string('kind');
                        $t->string('mime');
                        $t->string('checksum', 64);
                        $t->string('status');
                        $t->jsonb('coverage');
                        $t->foreignId('created_by')->constrained('users');
                        $t->string('object_key');
                        break;
                    case 'ai_chunks':
                        $t->uuid('source_id');
                        $t->foreign(['tenant_id', 'workspace_id', 'source_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_sources');
                        $t->unsignedInteger('page');
                        $t->unsignedInteger('position');
                        $t->text('content');
                        $t->string('checksum', 64);
                        break;
                    case 'ai_retrievals':
                        $t->uuid('run_id');
                        $t->uuid('chunk_id');
                        $t->foreign(['tenant_id', 'workspace_id', 'chunk_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_chunks');
                        $t->foreign(['tenant_id', 'workspace_id', 'run_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
                        break;
                }
                $t->timestamps();
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = {$name}.tenant_id AND m.workspace_id = {$name}.workspace_id AND m.user_id::text = current_setting('platform.user_id', true))";
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
        }
        DB::statement('ALTER TABLE ai_projects ADD CONSTRAINT ai_budget_valid CHECK (budget_limit >= 0 AND budget_used >= 0 AND budget_reserved >= 0)');
        DB::statement("CREATE OR REPLACE FUNCTION ai_immutable() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''immutable_ai_record''; END'");
        foreach (['ai_profiles', 'ai_packages', 'ai_messages', 'ai_events', 'ai_usage', 'ai_chunks', 'ai_retrievals'] as $table) {
            DB::statement("CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
        }
        DB::statement("CREATE OR REPLACE FUNCTION ai_snapshot_immutable() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF NEW.snapshot IS DISTINCT FROM OLD.snapshot OR NEW.snapshot_digest IS DISTINCT FROM OLD.snapshot_digest OR NEW.profile_id IS DISTINCT FROM OLD.profile_id THEN RAISE EXCEPTION ''immutable_snapshot''; END IF; RETURN NEW; END'");
        DB::statement('CREATE TRIGGER immutable_snapshot BEFORE UPDATE ON ai_runs FOR EACH ROW EXECUTE FUNCTION ai_snapshot_immutable()');
    }

    public function down(): void
    {
        foreach (array_reverse($this->tables) as $name) {
            Schema::dropIfExists($name);
        }
        DB::statement('DROP FUNCTION IF EXISTS ai_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS ai_snapshot_immutable()');
    }
};
