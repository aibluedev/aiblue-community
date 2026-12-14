<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_credentials', function (Blueprint $t) {
            $t->text('discovery')->nullable();
            $t->timestamp('generation_verified_at')->nullable();
            $t->string('generation_model', 100)->nullable();
            $t->text('generation_status')->nullable();
        });
        Schema::table('ai_attempts', fn (Blueprint $t) => $t->string('credential_fingerprint', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('ai_attempts', fn (Blueprint $t) => $t->dropColumn('credential_fingerprint'));
        Schema::table('ai_credentials', fn (Blueprint $t) => $t->dropColumn(['discovery', 'generation_verified_at', 'generation_model', 'generation_status']));
    }
};
