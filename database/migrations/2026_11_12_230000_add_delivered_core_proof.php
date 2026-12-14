<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_core_entitlements', function (Blueprint $table): void {
            // Existing row-level security and immutability also cover this signed envelope.
            $table->text('delivered_proof')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_core_entitlements', fn (Blueprint $table) => $table->dropColumn('delivered_proof'));
    }
};
