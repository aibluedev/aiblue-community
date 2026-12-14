<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Installation identity, like users: no tenant is selected before login.
        // Resource/tenant membership is deliberately not stored or granted here.
        Schema::create('identity_providers', function (Blueprint $t) {
            $t->string('provider')->primary();
            $t->boolean('enabled')->default(false);
            $t->string('client_id')->default('');
            $t->text('client_secret')->nullable();
            $t->uuid('version');
            $t->timestamps();
        });
        foreach (['google', 'github'] as $provider) {
            DB::table('identity_providers')->insert(['provider' => $provider, 'version' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::create('connected_identities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('provider');
            $t->string('subject', 255);
            $t->timestamps();
            $t->unique(['provider', 'subject']);
            $t->unique(['user_id', 'provider']);
        });
        Schema::create('identity_flows', function (Blueprint $t) {
            $t->string('state_hash', 64)->primary();
            $t->string('session_hash', 64);
            $t->string('provider');
            $t->uuid('configuration_version');
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->timestamp('expires_at')->index();
            $t->timestamp('consumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_flows');
        Schema::dropIfExists('connected_identities');
        Schema::dropIfExists('identity_providers');
    }
};
