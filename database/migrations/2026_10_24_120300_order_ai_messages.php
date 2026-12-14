<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A database sequence orders messages even when application timestamps tie.
        DB::statement('ALTER TABLE ai_messages ADD COLUMN ordinal bigint GENERATED ALWAYS AS IDENTITY');
        DB::statement('CREATE UNIQUE INDEX ai_message_ordinal ON ai_messages (ordinal)');
        DB::statement('CREATE INDEX ai_conversation_order ON ai_messages (tenant_id, workspace_id, conversation_id, ordinal)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_messages DROP COLUMN ordinal');
    }
};
