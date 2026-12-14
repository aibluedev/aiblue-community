<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_documents', function (Blueprint $table): void {
            $table->uuid('managed_conversation_id')->nullable();
            $table->foreign(['tenant_id', 'workspace_id', 'project_id', 'managed_conversation_id'], 'document_managed_conversation')
                ->references(['tenant_id', 'workspace_id', 'project_id', 'id'])->on('ai_conversations');
        });
    }

    public function down(): void
    {
        Schema::table('project_documents', function (Blueprint $table): void {
            $table->dropForeign('document_managed_conversation');
            $table->dropColumn('managed_conversation_id');
        });
    }
};
