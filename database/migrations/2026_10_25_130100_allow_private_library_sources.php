<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ai_sources DROP CONSTRAINT ai_source_scope');
        DB::statement("ALTER TABLE ai_sources ADD CONSTRAINT ai_source_scope CHECK ((kind IN ('knowledge','library') AND conversation_id IS NULL) OR (kind = 'attachment' AND conversation_id IS NOT NULL))");
    }

    public function down(): void
    {
        // Retain the additive discriminator: narrowing it would invalidate stored originals.
        // A production downgrade requires forward repair; it must not delete or republish library data.
    }
};
