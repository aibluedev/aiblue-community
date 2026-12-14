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
        // Installation-global operator settings, never tenant-owned financial records.
        Schema::create('installation_settings', function (Blueprint $t) {
            $t->unsignedSmallInteger('id')->primary();
            $t->uuid('version');
            $t->string('default_currency', 3);
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        DB::statement('ALTER TABLE installation_settings ADD CONSTRAINT installation_singleton CHECK (id=1)');
        DB::table('installation_settings')->insert(['id' => 1, 'version' => (string) Str::uuid(), 'default_currency' => 'USD', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('installation_settings');
    }
};
