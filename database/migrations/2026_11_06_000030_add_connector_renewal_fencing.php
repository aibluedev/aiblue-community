<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connector_accounts', function (Blueprint $t) {
            $t->string('renewal_state', 30)->nullable();
            $t->uuid('renewal_claim')->nullable();
            $t->uuid('credential_revision')->nullable();
        });
        Schema::table('connector_oauth_states', function (Blueprint $t) {
            $t->uuid('expected_generation')->nullable();
            $t->timestampTz('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! app()->environment('testing') || config('database.connections.migrator.database') !== 'aiblue_platform_test') {
            throw new RuntimeException('Persistent credentials require forward repair.');
        }
        Schema::table('connector_accounts', fn (Blueprint $t) => $t->dropColumn(['renewal_state', 'renewal_claim', 'credential_revision']));
        Schema::table('connector_oauth_states', fn (Blueprint $t) => $t->dropColumn(['expected_generation', 'completed_at']));
    }
};
