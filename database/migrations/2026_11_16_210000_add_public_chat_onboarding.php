<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_management_settings', fn (Blueprint $table) => $table->jsonb('public_chat_starter')->nullable());
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('public_chat_eligible')->default(false);
            $table->uuid('public_chat_workspace_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['public_chat_eligible', 'public_chat_workspace_id']));
        Schema::table('user_management_settings', fn (Blueprint $table) => $table->dropColumn('public_chat_starter'));
    }
};
