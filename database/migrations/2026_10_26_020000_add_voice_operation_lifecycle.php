<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_processing_operations', function (Blueprint $t) {
            $t->boolean('cancel_requested')->default(false);
            $t->timestampTz('lease_until')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->index(['feature', 'state', 'lease_until']);
            $t->foreign(['tenant_id', 'workspace_id', 'setting_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_processing_settings');
        });
    }

    public function down(): void
    {
        Schema::table('ai_processing_operations', function (Blueprint $t) {
            $t->dropForeign(['tenant_id', 'workspace_id', 'setting_id']);
            $t->dropIndex(['feature', 'state', 'lease_until']);
            $t->dropColumn(['cancel_requested', 'lease_until', 'expires_at']);
        });
    }
};
