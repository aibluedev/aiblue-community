<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_credentials', function (Blueprint $t) {
            $t->bigInteger('token_limit')->default(1000000);
            $t->bigInteger('budget_used')->default(0);
            $t->bigInteger('budget_reserved')->default(0);
        });
        Schema::table('ai_holds', fn (Blueprint $t) => $t->string('provider')->default('openai'));
        // All earlier runs used OpenAI. Preserve consumption and in-flight reservations.
        DB::statement("UPDATE ai_credentials c SET budget_used = COALESCE((SELECT SUM(u.units) FROM ai_usage u WHERE u.tenant_id = c.tenant_id AND u.workspace_id = c.workspace_id), 0), budget_reserved = COALESCE((SELECT SUM(h.units) FROM ai_holds h WHERE h.tenant_id = c.tenant_id AND h.workspace_id = c.workspace_id AND h.state = 'held'), 0) WHERE c.provider = 'openai'");
        DB::statement('UPDATE ai_credentials SET token_limit = GREATEST(token_limit, budget_used + budget_reserved)');
        DB::statement('ALTER TABLE ai_credentials ADD CONSTRAINT ai_provider_budget_valid CHECK (token_limit >= 0 AND budget_used >= 0 AND budget_reserved >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_credentials DROP CONSTRAINT ai_provider_budget_valid');
        Schema::table('ai_credentials', fn (Blueprint $t) => $t->dropColumn(['token_limit', 'budget_used', 'budget_reserved']));
        Schema::table('ai_holds', fn (Blueprint $t) => $t->dropColumn('provider'));
    }
};
