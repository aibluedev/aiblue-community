<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_runs', function (Blueprint $t) {
            $t->string('provider')->default('openai');
            $t->boolean('native_search_requested')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ai_runs', fn (Blueprint $t) => $t->dropColumn(['provider', 'native_search_requested']));
    }
};
