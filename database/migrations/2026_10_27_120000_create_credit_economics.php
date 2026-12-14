<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_accounts', fn (Blueprint $t) => $t->bigInteger('credit_reserved')->default(0));
        Schema::table('credit_entries', fn (Blueprint $t) => $t->string('kind')->default('manual'));
        Schema::create('credit_rate_cards', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('family_id');
            $t->unsignedInteger('version');
            $t->string('provider');
            $t->string('api');
            $t->string('model', 160);
            $t->string('currency', 3);
            $t->timestampTz('effective_from');
            $t->timestampTz('effective_until');
            $t->jsonb('prices');
            $t->jsonb('response_models');
            $t->string('service_tier')->default('standard');
            $t->unsignedBigInteger('input_ceiling');
            $t->boolean('synthetic')->default(false);
            $t->string('source_reference', 500);
            $t->unsignedBigInteger('created_by');
            $t->timestampTz('created_at');
            $t->unique(['family_id', 'version']);
            $t->index(['provider', 'api', 'model', 'currency']);
        });
        Schema::create('credit_pricing_policies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('family_id');
            $t->unsignedInteger('version');
            $t->string('name', 100);
            $t->string('kind');
            $t->boolean('debit_enabled');
            $t->string('currency', 3);
            $t->unsignedInteger('markup_bps')->default(30000);
            $t->string('rounding');
            $t->decimal('credit_value_nanos', 30, 0);
            $t->bigInteger('max_credits_per_attempt');
            $t->string('account_scope');
            $t->boolean('waive_free')->default(false);
            $t->timestampTz('effective_from');
            $t->timestampTz('effective_until');
            $t->jsonb('excluded_costs');
            $t->string('override_reason', 500)->nullable();
            $t->string('license_reference', 240)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestampTz('created_at');
            $t->unique(['family_id', 'version']);
        });
        Schema::create('credit_policy_bindings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id')->unique();
            $t->uuid('policy_id')->nullable();
            $t->foreign('policy_id')->references('id')->on('credit_pricing_policies');
            $t->unsignedInteger('version')->default(1);
            $t->timestampTz('created_at');
            $t->timestampTz('updated_at');
        });
        Schema::create('credit_executions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->unsignedBigInteger('principal_id');
            $t->uuid('project_id');
            $t->uuid('run_id')->nullable()->unique();
            $t->uuid('operation_id')->nullable()->unique();
            $t->jsonb('snapshot');
            $t->string('digest', 64);
            $t->timestampTz('created_at');
        });
        Schema::create('credit_reservations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('execution_id');
            $t->foreign('execution_id')->references('id')->on('credit_executions');
            $t->string('attempt_key', 160)->unique();
            $t->uuid('account_id')->nullable();
            $t->foreign('account_id')->references('id')->on('plan_accounts');
            $t->uuid('attempt_id')->nullable();
            $t->bigInteger('units')->default(0);
            $t->string('state')->default('held');
            $t->string('reason')->nullable();
            $t->timestampTz('created_at');
            $t->timestampTz('updated_at');
        });
        Schema::create('credit_usage_receipts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('execution_id');
            $t->foreign('execution_id')->references('id')->on('credit_executions');
            $t->string('attempt_key', 160);
            $t->string('receipt_hash', 64);
            $t->jsonb('normalized');
            $t->jsonb('quote');
            $t->string('basis');
            $t->string('reference', 240)->nullable();
            $t->timestampTz('created_at');
            $t->unique(['attempt_key', 'receipt_hash']);
        });
        Schema::create('credit_settlements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('execution_id');
            $t->foreign('execution_id')->references('id')->on('credit_executions');
            $t->string('attempt_key', 160)->unique();
            $t->uuid('receipt_id');
            $t->foreign('receipt_id')->references('id')->on('credit_usage_receipts');
            $t->uuid('entry_id')->nullable();
            $t->foreign('entry_id')->references('id')->on('credit_entries');
            $t->string('currency', 3);
            $t->decimal('cost_nanos', 30, 0);
            $t->decimal('sale_nanos', 30, 0);
            $t->bigInteger('credits');
            $t->boolean('debit_enabled');
            $t->timestampTz('created_at');
        });
        foreach (['credit_policy_bindings', 'credit_executions', 'credit_reservations', 'credit_usage_receipts', 'credit_settlements'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
                $t->unique(['tenant_id', 'workspace_id', 'id']);
            });
        }
        if (DB::getDriverName() === 'pgsql') {
            foreach (['credit_policy_bindings', 'credit_executions', 'credit_reservations', 'credit_usage_receipts', 'credit_settlements'] as $table) {
                $scope = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM tenant_memberships m WHERE m.tenant_id = {$table}.tenant_id AND m.user_id::text = current_setting('platform.user_id', true)) AND EXISTS (SELECT 1 FROM workspace_memberships w WHERE w.workspace_id = {$table}.workspace_id AND w.user_id::text = current_setting('platform.user_id', true) AND w.access_status = 'active')";
                DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                DB::statement("CREATE POLICY credit_scope ON {$table} USING ({$scope}) WITH CHECK ({$scope})");
            }
            foreach (['credit_rate_cards', 'credit_pricing_policies', 'credit_executions', 'credit_usage_receipts', 'credit_settlements'] as $table) {
                DB::statement("CREATE TRIGGER credit_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION foundation_immutable()");
            }
            DB::statement('ALTER TABLE plan_accounts ADD CONSTRAINT valid_credit_reserve CHECK (credit_reserved >= 0 AND credit_reserved <= credit_balance)');
            DB::statement('ALTER TABLE credit_executions ADD CONSTRAINT credit_single_subject CHECK ((run_id IS NULL) <> (operation_id IS NULL))');
            foreach (['credit_reservations', 'credit_usage_receipts', 'credit_settlements'] as $table) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_lineage FOREIGN KEY (tenant_id, workspace_id, execution_id) REFERENCES credit_executions(tenant_id, workspace_id, id)");
            }
        }
    }

    public function down(): void
    {
        foreach (['credit_settlements', 'credit_usage_receipts', 'credit_reservations', 'credit_executions', 'credit_policy_bindings', 'credit_pricing_policies', 'credit_rate_cards'] as $table) {
            Schema::dropIfExists($table);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE plan_accounts DROP CONSTRAINT valid_credit_reserve');
        }
        Schema::table('credit_entries', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::table('plan_accounts', fn (Blueprint $t) => $t->dropColumn('credit_reserved'));
    }
};
