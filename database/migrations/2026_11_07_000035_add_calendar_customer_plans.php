<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_access_settings', function (Blueprint $table) {
            $table->jsonb('calendar_customer_plans')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('project_access_settings', function (Blueprint $table) {
            $table->dropColumn('calendar_customer_plans');
        });
    }
};
