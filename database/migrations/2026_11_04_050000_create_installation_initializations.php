<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installation_initializations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('users');
            $table->timestampTz('created_at');
        });
        DB::statement('CREATE TRIGGER immutable_initialization BEFORE UPDATE OR DELETE ON installation_initializations FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('installation_initializations');
    }
};
