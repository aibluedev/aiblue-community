<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_websites', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->unique(['tenant_id', 'workspace_id', 'id']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
            $t->foreignId('created_by')->constrained('users');
            $t->text('url');
            $t->unique(['tenant_id', 'workspace_id', 'project_id', 'id'], 'website_project_identity');
            $t->string('url_digest', 64);
            $t->unique(['project_id', 'url_digest']);
            $t->text('configuration');
            $t->uuid('lock_version');
            $t->uuid('operation');
            $t->string('status', 24);
            $t->boolean('enabled')->default(true);
            $t->uuid('current_version_id')->nullable();
            $t->uuid('pending_version_id')->nullable();
            $t->text('last_error')->nullable();
            $t->string('preview_digest', 64)->nullable();
            $t->unsignedInteger('preview_bytes')->default(0);
            $t->text('selected_pages')->nullable();
            $t->timestampTz('removed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_website_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('website_id');
            $t->unique(['tenant_id', 'workspace_id', 'id']);
            $t->unique(['tenant_id', 'workspace_id', 'project_id', 'website_id', 'id'], 'website_version_identity');
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'website_id'], 'website_version_project')->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_websites');
            $t->foreignId('created_by')->constrained('users');
            $t->uuid('operation')->unique();
            $t->text('manifest');
            $t->string('digest', 64);
            $t->timestamps();
        });
        foreach (['ai_websites', 'ai_website_versions'] as $name) {
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = {$name}.tenant_id AND m.workspace_id = {$name}.workspace_id AND m.user_id::text = current_setting('platform.user_id', true) AND m.access_status = 'active')";
            DB::statement("CREATE POLICY scoped_access ON {$name} USING ({$condition}) WITH CHECK ({$condition})");
        }
        DB::statement('CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON ai_website_versions FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        Schema::table('ai_websites', function (Blueprint $t) {
            foreach (['current_version_id', 'pending_version_id'] as $column) {
                $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'id', $column], 'website_'.$column)->references(['tenant_id', 'workspace_id', 'project_id', 'website_id', 'id'])->on('ai_website_versions');
            }
        });
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->uuid('website_id')->nullable();
            $t->uuid('website_version_id')->nullable();
            $t->string('website_page_key', 64)->nullable();
            $t->unique(['website_version_id', 'website_page_key'], 'website_source_page_once');
            $t->foreign(['tenant_id', 'workspace_id', 'project_id', 'website_id', 'website_version_id'], 'source_website_version')->references(['tenant_id', 'workspace_id', 'project_id', 'website_id', 'id'])->on('ai_website_versions');
        });
        DB::statement("ALTER TABLE ai_sources ADD CONSTRAINT website_source_pair CHECK ((website_id IS NULL) = (website_version_id IS NULL) AND (website_id IS NULL) = (website_page_key IS NULL) AND (website_id IS NULL OR (kind = 'knowledge' AND conversation_id IS NULL)))");
    }

    public function down(): void
    {
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->dropForeign('source_website_version');
            $t->dropUnique('website_source_page_once');
        });
        DB::statement('ALTER TABLE ai_sources DROP CONSTRAINT website_source_pair');
        Schema::table('ai_sources', fn (Blueprint $t) => $t->dropColumn(['website_id', 'website_version_id', 'website_page_key']));
        Schema::table('ai_websites', function (Blueprint $t) {
            $t->dropForeign('website_current_version_id');
            $t->dropForeign('website_pending_version_id');
        });
        Schema::dropIfExists('ai_website_versions');
        Schema::dropIfExists('ai_websites');
    }
};
