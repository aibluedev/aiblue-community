<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_operator')->default(false);
        });
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('tenant_memberships', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->primary(['tenant_id', 'user_id']);
        });
        Schema::create('workspaces', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->unique(['tenant_id', 'id']);
            $table->timestamps();
        });
        Schema::create('workspace_memberships', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('workspace_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'user_id'])->on('tenant_memberships')->cascadeOnDelete();
            $table->primary(['workspace_id', 'user_id']);
        });
        Schema::create('invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('workspace_id');
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces')->cascadeOnDelete();
            $table->string('email');
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by')->constrained('users');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });
        // Foundation resource envelope, not the future M2 conversation/run schema.
        Schema::create('workspace_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('workspace_id');
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces')->cascadeOnDelete();
            $table->string('kind');
            $table->string('title');
            $table->text('body')->default('');
            $table->timestamps();
            $table->index(['tenant_id', 'workspace_id', 'kind']);
        });
        if (DB::getDriverName() === 'pgsql') {
            foreach (['workspaces', 'workspace_memberships', 'workspace_records'] as $table) {
                DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                DB::statement("CREATE POLICY tenant_isolation ON {$table} USING (
                    tenant_id::text = current_setting('platform.tenant_id', true)
                    AND EXISTS (SELECT 1 FROM tenant_memberships m WHERE m.tenant_id = {$table}.tenant_id
                    AND m.user_id::text = current_setting('platform.user_id', true))
                ) WITH CHECK (
                    tenant_id::text = current_setting('platform.tenant_id', true)
                    AND EXISTS (SELECT 1 FROM tenant_memberships m WHERE m.tenant_id = {$table}.tenant_id
                    AND m.user_id::text = current_setting('platform.user_id', true))
                )");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_records');
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('workspace_memberships');
        Schema::dropIfExists('workspaces');
        Schema::dropIfExists('tenant_memberships');
        Schema::dropIfExists('tenants');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_operator'));
    }
};
