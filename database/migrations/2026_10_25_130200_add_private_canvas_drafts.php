<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_documents', fn (Blueprint $t) => $t->string('visibility')->default('project'));
        DB::statement("ALTER TABLE project_documents ADD CHECK (visibility IN ('private','project'))");
        $base = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = project_documents.tenant_id AND m.workspace_id = project_documents.workspace_id AND m.user_id::text = current_setting('platform.user_id', true))";
        $doc = $base." AND (visibility = 'project' OR created_by::text = current_setting('platform.user_id', true))";
        DB::statement("ALTER POLICY scoped_access ON project_documents USING ({$doc}) WITH CHECK ({$doc})");
        $rev = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM project_documents d WHERE d.tenant_id = document_revisions.tenant_id AND d.workspace_id = document_revisions.workspace_id AND d.project_id = document_revisions.project_id AND d.id = document_revisions.document_id)";
        DB::statement("ALTER POLICY scoped_access ON document_revisions USING ({$rev}) WITH CHECK ({$rev})");
        Schema::create('document_storage_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id')->unique();
            $t->bigInteger('used_bytes')->default(0);
            $t->unsignedInteger('used_documents')->default(0);
            $t->timestamps();
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
        });
        DB::statement('ALTER TABLE document_storage_accounts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE document_storage_accounts FORCE ROW LEVEL SECURITY');
        $quota = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = document_storage_accounts.tenant_id AND m.workspace_id = document_storage_accounts.workspace_id AND m.user_id::text = current_setting('platform.user_id', true))";
        DB::statement("CREATE POLICY scoped_access ON document_storage_accounts USING ({$quota}) WITH CHECK ({$quota})");
        DB::statement('ALTER TABLE document_storage_accounts ADD CHECK (used_bytes >= 0 AND used_documents >= 0)');
        foreach (DB::table('project_documents')->select('tenant_id', 'workspace_id', 'project_id')->distinct()->get() as $p) {
            DB::table('document_storage_accounts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $p->tenant_id, 'workspace_id' => $p->workspace_id, 'project_id' => $p->project_id, 'used_documents' => DB::table('project_documents')->where('project_id', $p->project_id)->count(), 'used_bytes' => DB::table('document_revisions')->where('project_id', $p->project_id)->sum('bytes'), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_storage_accounts');
        // Keep ownership policies while the parent document tables still exist in a partial rollback.
        // The 130000 rollback removes the native tables; a production downgrade needs forward repair.
    }
};
