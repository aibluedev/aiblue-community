<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('official_module_states', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('version');
            $table->boolean('active')->default(false);
            $table->uuid('revision');
            $table->timestampTz('updated_at');
        });
    }

    public function down(): void
    {
        if (app()->environment('testing')) {
            Schema::dropIfExists('official_module_states');

            return;
        }
        throw new RuntimeException('Module state is persistent; use forward repair, not deletion.');
    }
};
