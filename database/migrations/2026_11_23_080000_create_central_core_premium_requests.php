<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_premium_request_intents', function (Blueprint $table) {
            $table->uuid('tenant');
            $table->uuid('workspace');
            $table->uuid('installation');
            $table->primary(['tenant', 'workspace', 'installation']);
        });
        Schema::create('central_core_premium_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('installation');
            $table->uuid('tenant');
            $table->uuid('workspace');
            $table->char('key_digest', 64);
            $table->string('status', 12);
            $table->timestampTz('created_at');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->unique(['installation', 'tenant', 'workspace', 'key_digest']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('central_core_premium_requests');
        Schema::dropIfExists('core_premium_request_intents');
    }
};
