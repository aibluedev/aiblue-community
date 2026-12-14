<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_core_bindings', function (Blueprint $table) {
            $table->string('authorization_digest', 64)->nullable();
            $table->timestamp('expires_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Keep nullable expiry: rollback must not rewrite or delete a retained pilot binding.
        Schema::table('ai_core_bindings', fn (Blueprint $table) => $table->dropColumn('authorization_digest'));
    }
};
