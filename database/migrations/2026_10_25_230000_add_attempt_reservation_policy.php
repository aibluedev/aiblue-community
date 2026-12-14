<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing accepted work retains its exact upfront reservation contract.
        Schema::table('ai_runs', fn (Blueprint $t) => $t->string('reservation_policy', 40)->default('upfront-v1'));
        Schema::table('ai_attempts', fn (Blueprint $t) => $t->bigInteger('reserved_units')->nullable());
    }

    public function down(): void
    {
        Schema::table('ai_attempts', fn (Blueprint $t) => $t->dropColumn('reserved_units'));
        Schema::table('ai_runs', fn (Blueprint $t) => $t->dropColumn('reservation_policy'));
    }
};
