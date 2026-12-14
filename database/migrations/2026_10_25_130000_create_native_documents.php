<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_sources', fn (Blueprint $t) => $t->unique(['tenant_id', 'workspace_id', 'project_id', 'id'], 'ai_source_project_identity'));
        Schema::table('ai_messages', fn (Blueprint $t) => $t->unique(['tenant_id', 'workspace_id', 'conversation_id', 'id'], 'ai_message_origin_identity'));
        Schema::table('ai_conversations', fn (Blueprint $t) => $t->unique(['tenant_id', 'workspace_id', 'project_id', 'id'], 'ai_conversation_project_identity'));
        foreach (['document_folders', 'project_documents', 'document_revisions'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id');
                $t->uuid('workspace_id');
                $t->uuid('project_id');
                $t->unique(['tenant_id', 'workspace_id', 'project_id', 'id']);
                $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
                if ($name === 'document_folders') {
                    $t->uuid('parent_id')->nullable();
                    $t->string('name', 160);
                    $t->timestamp('trashed_at')->nullable();
                    $t->foreignId('created_by')->constrained('users');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'parent_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('document_folders');
                } elseif ($name === 'project_documents') {
                    $t->uuid('folder_id')->nullable();
                    $t->string('title', 160);
                    $t->string('kind');
                    $t->uuid('current_revision_id')->nullable();
                    $t->bigInteger('lock_version')->default(1);
                    $t->timestamp('trashed_at')->nullable();
                    $t->foreignId('created_by')->constrained('users');
                    $t->string('creation_key', 80);
                    $t->string('creation_hash', 64);
                    $t->unique(['workspace_id', 'created_by', 'creation_key']);
                    $t->uuid('origin_conversation_id')->nullable();
                    $t->uuid('origin_message_id')->nullable();
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'folder_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('document_folders');
                    $t->foreign(['tenant_id', 'workspace_id', 'origin_conversation_id', 'origin_message_id'], 'document_response_origin')->references(['tenant_id', 'workspace_id', 'conversation_id', 'id'])->on('ai_messages');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'origin_conversation_id'], 'document_conversation_origin')->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_conversations');
                } else {
                    $t->uuid('document_id');
                    $t->unsignedInteger('number');
                    $t->unique(['document_id', 'number']);
                    $t->unique(['tenant_id', 'workspace_id', 'project_id', 'document_id', 'id'], 'document_revision_identity');
                    $t->string('title', 160);
                    $t->string('format');
                    $t->text('object_key')->nullable();
                    $t->uuid('source_version')->nullable();
                    $t->text('search_text');
                    $t->string('checksum', 64);
                    $t->bigInteger('bytes');
                    $t->foreignId('created_by')->constrained('users');
                    $t->string('reason');
                    $t->string('mutation_key', 80);
                    $t->unique(['document_id', 'mutation_key']);
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'document_id'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('project_documents');
                    $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'source_version'])->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_sources');
                }
                $t->timestamps();
            });
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = {$name}.tenant_id AND m.workspace_id = {$name}.workspace_id AND m.user_id::text = current_setting('platform.user_id', true))";
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
        }
        Schema::table('project_documents', fn (Blueprint $t) => $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'id', 'current_revision_id'], 'document_current_revision')->references(['tenant_id', 'workspace_id', 'project_id', 'document_id', 'id'])->on('document_revisions'));
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->uuid('document_revision_id')->nullable();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'document_revision_id'], 'source_document_revision')->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('document_revisions');
        });
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON document_revisions FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        DB::statement("ALTER TABLE project_documents ADD CHECK (kind IN ('editable','upload') AND lock_version > 0 AND ((origin_message_id IS NULL) = (origin_conversation_id IS NULL)))");
        DB::statement('ALTER TABLE document_revisions ADD CHECK (bytes >= 0 AND bytes <= 5242880 AND number > 0 AND ((object_key IS NULL) <> (source_version IS NULL)))');
    }

    public function down(): void
    {
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->dropForeign('source_document_revision');
            $t->dropColumn('document_revision_id');
        });
        Schema::table('project_documents', fn (Blueprint $t) => $t->dropForeign('document_current_revision'));
        Schema::dropIfExists('document_revisions');
        Schema::dropIfExists('project_documents');
        Schema::dropIfExists('document_folders');
        Schema::table('ai_sources', fn (Blueprint $t) => $t->dropUnique('ai_source_project_identity'));
        Schema::table('ai_messages', fn (Blueprint $t) => $t->dropUnique('ai_message_origin_identity'));
        Schema::table('ai_conversations', fn (Blueprint $t) => $t->dropUnique('ai_conversation_project_identity'));
    }
};
