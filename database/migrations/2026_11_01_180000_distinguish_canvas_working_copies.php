<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_documents', function (Blueprint $table) {
            $table->boolean('working_copy')->default(false);
            $table->boolean('following_run')->default(false);
            $table->uuid('origin_run_id')->nullable();
            $table->foreign(['tenant_id', 'workspace_id', 'origin_run_id'], 'canvas_run_origin')->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
        });
    }

    public function down(): void
    {
        Schema::table('project_documents', function (Blueprint $table) {
            $table->dropForeign('canvas_run_origin');
            $table->dropColumn(['working_copy', 'following_run', 'origin_run_id']);
        });
    }
};
