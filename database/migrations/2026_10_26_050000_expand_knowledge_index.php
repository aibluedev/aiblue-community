<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_sources', function (Blueprint $t) {
            $t->uuid('document_id')->nullable();
            $t->index(['tenant_id', 'workspace_id', 'project_id', 'document_id']);
        });
        // Legacy sources retain their IDs and contents; null means its own logical document.
        DB::statement("ALTER TABLE ai_chunks ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (to_tsvector('simple'::regconfig, content)) STORED");
        DB::statement('CREATE INDEX ai_chunks_search_vector_gin ON ai_chunks USING GIN (search_vector)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ai_chunks_search_vector_gin');
        Schema::table('ai_chunks', fn (Blueprint $t) => $t->dropColumn('search_vector'));
        Schema::table('ai_sources', fn (Blueprint $t) => $t->dropColumn('document_id'));
    }
};
