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
        Schema::table('users', function (Blueprint $t) {
            $t->string('account_status')->default('active');
            $t->string('phone', 40)->nullable();
            $t->string('country', 2)->nullable();
            $t->string('language', 8)->default('pt_BR');
            $t->timestamp('last_login_at')->nullable();
            $t->unsignedInteger('management_version')->default(1);
        });
        Schema::table('workspace_memberships', function (Blueprint $t) {
            $t->string('role')->default('member');
            $t->string('access_status')->default('active');
        });
        Schema::create('user_management_settings', function (Blueprint $t) {
            $t->unsignedInteger('id')->primary();
            $t->string('registration_policy')->default('invitation');
            $t->unsignedInteger('version')->default(1);
        });
        DB::table('user_management_settings')->insert(['id' => 1]);
        Schema::create('profile_fields', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->string('label', 80);
            $t->string('type');
            $t->boolean('required')->default(false);
            $t->string('visibility')->default('self');
            $t->boolean('active')->default(true);
            $t->jsonb('options');
            $t->unsignedInteger('version')->default(1);
        });
        Schema::create('user_profile_values', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('field_key', 40);
            $t->foreign('field_key')->references('key')->on('profile_fields');
            $t->jsonb('value');
            $t->primary(['user_id', 'field_key']);
        });
        Schema::create('foundation_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->boolean('manual_paid')->default(false);
            $t->jsonb('capabilities');
            $t->unsignedInteger('version')->default(1);
            $t->boolean('is_free')->default(false);
        });
        // Partial uniqueness: many custom plans, exactly one protected Free row.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX foundation_free_plan ON foundation_plans (is_free) WHERE is_free = true');
        }
        DB::table('foundation_plans')->insert(['id' => (string) Str::uuid(), 'name' => 'Free', 'is_free' => true, 'capabilities' => json_encode(array_fill_keys(['chat', 'documents', 'knowledge', 'voice', 'sharing'], true))]);
        Schema::create('plan_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained();
            $t->string('scope_key');
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->foreign('tenant_id')->references('id')->on('tenants');
            $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
            $t->uuid('plan_id');
            $t->foreign('plan_id')->references('id')->on('foundation_plans');
            $t->jsonb('plan_snapshot');
            $t->bigInteger('credit_balance')->default(0);
            $t->unique(['user_id', 'scope_key']);
            $t->unique(['tenant_id', 'workspace_id', 'id']);
        });
        Schema::create('credit_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id');
            $t->foreign('account_id')->references('id')->on('plan_accounts');
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->bigInteger('delta');
            $t->bigInteger('balance_after');
            $t->string('reason', 240);
            $t->string('idempotency_key', 100);
            $t->string('request_hash', 64);
            $t->unsignedBigInteger('actor_id');
            $t->timestamp('created_at');
            $t->unique(['account_id', 'idempotency_key']);
        });
        Schema::create('management_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->unsignedInteger('schema_version')->default(1);
            $t->unsignedBigInteger('subject_user_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->string('idempotency_key', 100)->unique();
            $t->string('request_hash', 64);
            $t->jsonb('data');
            $t->timestamp('created_at');
        });
        Schema::create('foundation_payment_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('provider', 60);
            $t->string('external_id', 100);
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->unsignedBigInteger('subject_user_id');
            $t->string('request_hash', 64);
            $t->jsonb('data');
            $t->timestamp('created_at');
            $t->unique(['provider', 'external_id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            foreach (['plan_accounts', 'credit_entries', 'management_events', 'foundation_payment_events'] as $table) {
                $scope = "tenant_id IS NULL OR (tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM tenant_memberships m WHERE m.tenant_id = {$table}.tenant_id AND m.user_id::text = current_setting('platform.user_id', true)) AND (workspace_id IS NULL OR EXISTS (SELECT 1 FROM workspace_memberships w WHERE w.workspace_id = {$table}.workspace_id AND w.user_id::text = current_setting('platform.user_id', true) AND w.access_status = 'active')))";
                DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                DB::statement("CREATE POLICY management_scope ON {$table} USING ({$scope}) WITH CHECK ({$scope})");
            }
            DB::statement("CREATE OR REPLACE FUNCTION foundation_immutable() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'immutable foundation ledger'; END; \$\$");
            foreach (['credit_entries', 'management_events', 'foundation_payment_events'] as $table) {
                DB::statement("CREATE TRIGGER immutable_records BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION foundation_immutable()");
            }
            DB::statement('ALTER TABLE plan_accounts ADD CONSTRAINT nonnegative_credits CHECK (credit_balance >= 0)');
        }
    }

    public function down(): void
    {
        foreach (['foundation_payment_events', 'management_events', 'credit_entries', 'plan_accounts', 'foundation_plans', 'user_profile_values', 'profile_fields', 'user_management_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS foundation_immutable()');
        }
        Schema::table('workspace_memberships', fn (Blueprint $t) => $t->dropColumn(['role', 'access_status']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['account_status', 'phone', 'country', 'language', 'last_login_at', 'management_version']));
    }
};
