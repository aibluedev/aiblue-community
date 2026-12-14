<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Like the existing run/processing directories, this immutable identity
        // avoids recursive RLS evaluation of credit_executions from its own policy.
        Schema::create('credit_accounting_lineage', function (Blueprint $t) {
            $t->uuid('execution_id')->primary();
            $t->foreign('execution_id')->references('id')->on('credit_executions');
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->unsignedBigInteger('principal_id');
            $t->uuid('run_id')->nullable();
            $t->uuid('operation_id')->nullable();
            $t->uuid('account_id')->nullable();
            $t->boolean('debit_enabled');
        });
        DB::statement("INSERT INTO credit_accounting_lineage SELECT id,tenant_id,workspace_id,project_id,principal_id,run_id,operation_id,NULLIF(snapshot->>'account_id','')::uuid,(snapshot->>'debit_enabled')::boolean FROM credit_executions");
        DB::statement('ALTER TABLE credit_accounting_lineage ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE credit_accounting_lineage FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY credit_lineage_read ON credit_accounting_lineage FOR SELECT USING (tenant_id::text=current_setting('platform.tenant_id',true) AND principal_id::text=current_setting('platform.user_id',true))");
        DB::statement('CREATE TRIGGER credit_lineage_immutable BEFORE UPDATE OR DELETE ON credit_accounting_lineage FOR EACH ROW EXECUTE FUNCTION foundation_immutable()');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.platform_credit_account_created() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $$
            BEGIN
                INSERT INTO public.credit_accounting_lineage VALUES(NEW.id,NEW.tenant_id,NEW.workspace_id,NEW.project_id,NEW.principal_id,NEW.run_id,NEW.operation_id,NULLIF(NEW.snapshot->>'account_id','')::uuid,(NEW.snapshot->>'debit_enabled')::boolean);
                RETURN NEW;
            END $$;
            CREATE TRIGGER credit_account_lineage AFTER INSERT ON credit_executions FOR EACH ROW EXECUTE FUNCTION public.platform_credit_account_created();
            SQL);
        Schema::table('credit_reservations', fn (Blueprint $t) => $t->jsonb('policy_release_evidence')->nullable());
        Schema::table('credit_settlements', fn (Blueprint $t) => $t->jsonb('outbox_evidence')->nullable());
        foreach (['credit_usage_receipts', 'credit_reservations'] as $table) {
            DB::statement("CREATE UNIQUE INDEX {$table}_outcome_lineage ON {$table}(tenant_id,workspace_id,execution_id,id)");
        }
        Schema::create('credit_policy_outcome_acks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('execution_id');
            $t->uuid('receipt_id')->nullable()->unique();
            $t->uuid('reservation_id')->nullable()->unique();
            $t->string('policy_sha256', 64);
            $t->string('evidence_sha256', 64);
            $t->timestampTz('created_at');
            $t->foreign(['tenant_id', 'workspace_id', 'execution_id', 'receipt_id'], 'policy_ack_receipt_lineage')->references(['tenant_id', 'workspace_id', 'execution_id', 'id'])->on('credit_usage_receipts');
            $t->foreign(['tenant_id', 'workspace_id', 'execution_id', 'reservation_id'], 'policy_ack_reservation_lineage')->references(['tenant_id', 'workspace_id', 'execution_id', 'id'])->on('credit_reservations');
        });
        DB::statement('ALTER TABLE credit_policy_outcome_acks ADD CHECK (num_nonnulls(receipt_id,reservation_id) = 1)');
        DB::statement('CREATE TRIGGER policy_ack_immutable BEFORE UPDATE OR DELETE ON credit_policy_outcome_acks FOR EACH ROW EXECUTE FUNCTION foundation_immutable()');
        Schema::create('credit_accounting_authorizations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('execution_id');
            $t->uuid('receipt_id')->nullable();
            $t->uuid('reservation_id')->nullable();
            $t->unsignedBigInteger('actor_id');
            $t->unsignedBigInteger('principal_id');
            $t->uuid('account_id')->nullable();
            $t->string('snapshot_sha256', 64);
            $t->string('request_transaction');
            $t->timestampTz('created_at');
            $t->foreign(['tenant_id', 'workspace_id', 'execution_id', 'receipt_id'], 'accounting_authorization_receipt')->references(['tenant_id', 'workspace_id', 'execution_id', 'id'])->on('credit_usage_receipts');
            $t->foreign(['tenant_id', 'workspace_id', 'execution_id', 'reservation_id'], 'accounting_authorization_release')->references(['tenant_id', 'workspace_id', 'execution_id', 'id'])->on('credit_reservations');
        });
        DB::statement('ALTER TABLE credit_accounting_authorizations ADD CHECK (num_nonnulls(receipt_id,reservation_id) = 1)');
        DB::statement('CREATE TRIGGER accounting_authorization_immutable BEFORE UPDATE OR DELETE ON credit_accounting_authorizations FOR EACH ROW EXECUTE FUNCTION foundation_immutable()');
        DB::statement('ALTER TABLE credit_accounting_authorizations ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE credit_accounting_authorizations FORCE ROW LEVEL SECURITY');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.platform_credit_accounting_operator(t uuid,w uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog AS $fn$
                SELECT t::text=current_setting('platform.tenant_id',true) AND EXISTS(
                    SELECT 1 FROM public.users u JOIN public.tenant_memberships tm ON tm.user_id=u.id AND tm.tenant_id=t
                    JOIN public.workspace_memberships wm ON wm.user_id=u.id AND wm.tenant_id=t AND wm.workspace_id=w
                    WHERE u.id::text=current_setting('platform.user_id',true) AND u.account_status='active'
                    AND u.is_operator AND u.two_factor_confirmed_at IS NOT NULL AND tm.role='admin' AND wm.access_status='active');
            $fn$;
            CREATE OR REPLACE FUNCTION public.platform_credit_operator_authorized(t uuid,w uuid,e uuid,origin uuid,kind text,principal bigint,account uuid,digest text) RETURNS boolean
            LANGUAGE sql STABLE SET search_path=pg_catalog AS $fn$
                SELECT public.platform_credit_accounting_operator(t,w) AND EXISTS(
                    SELECT 1 FROM public.credit_accounting_authorizations a
                    WHERE a.id::text=current_setting('platform.credit_receipt_authorization',true)
                    AND a.actor_id::text=current_setting('platform.user_id',true) AND a.tenant_id=t AND a.workspace_id=w
                    AND a.execution_id=e AND a.principal_id=principal AND a.account_id IS NOT DISTINCT FROM account
                    AND a.snapshot_sha256=digest AND a.request_transaction=pg_current_xact_id()::text
                    AND ((kind='receipt' AND a.receipt_id=origin) OR (kind='release' AND a.reservation_id=origin)));
            $fn$;
            SQL);
        DB::statement("CREATE POLICY explicit_accounting_actor ON credit_accounting_authorizations USING (actor_id::text=current_setting('platform.user_id',true) AND public.platform_credit_accounting_operator(tenant_id,workspace_id)) WITH CHECK (actor_id::text=current_setting('platform.user_id',true) AND public.platform_credit_accounting_operator(tenant_id,workspace_id))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.platform_credit_accounting_access(t uuid,w uuid,execution uuid) RETURNS boolean
            LANGUAGE sql STABLE SET search_path=pg_catalog AS $fn$
                SELECT t::text=current_setting('platform.tenant_id',true) AND EXISTS(
                    SELECT 1 FROM public.credit_accounting_lineage e
                    WHERE e.execution_id=execution AND e.tenant_id=t AND e.workspace_id=w
                    AND e.principal_id::text=current_setting('platform.user_id',true)
                    AND ((e.run_id IS NOT NULL AND public.platform_run_account_access(t,w,e.project_id,e.run_id,NULL))
                        OR (e.operation_id IS NOT NULL AND public.platform_processing_account_access(t,w,e.project_id,e.operation_id)))
                );
            $fn$;
            CREATE OR REPLACE FUNCTION public.platform_credit_funding_account_access(account uuid) RETURNS boolean
            LANGUAGE sql STABLE SET search_path=pg_catalog AS $fn$
                SELECT EXISTS(SELECT 1 FROM public.credit_accounting_lineage e
                    WHERE e.account_id=account AND e.debit_enabled
                    AND public.platform_credit_accounting_access(e.tenant_id,e.workspace_id,e.execution_id));
            $fn$;
            SQL);
        // Add only incurred-usage accounting permissions. No new admission, delete,
        // purchase grant or general workspace/project browsing permission is added.
        foreach (['credit_executions' => 'id', 'credit_reservations' => 'execution_id', 'credit_usage_receipts' => 'execution_id', 'credit_settlements' => 'execution_id'] as $table => $execution) {
            $scope = "public.platform_credit_accounting_access(tenant_id,workspace_id,{$execution})";
            DB::statement("CREATE POLICY incurred_credit_read ON {$table} FOR SELECT USING ({$scope})");
            if ($table === 'credit_executions') {
                // PostgreSQL FOR UPDATE also requires an UPDATE USING policy.
                // The immutable trigger and false write check still forbid edits.
                DB::statement("CREATE POLICY incurred_credit_lock ON {$table} FOR UPDATE USING ({$scope}) WITH CHECK (false)");
            } elseif ($table === 'credit_reservations') {
                DB::statement("CREATE POLICY incurred_credit_update ON {$table} FOR UPDATE USING ({$scope}) WITH CHECK ({$scope})");
            } elseif (in_array($table, ['credit_usage_receipts', 'credit_settlements'], true)) {
                DB::statement("CREATE POLICY incurred_credit_insert ON {$table} FOR INSERT WITH CHECK ({$scope})");
            }
        }
        DB::statement('CREATE POLICY incurred_funding_read ON plan_accounts FOR SELECT USING (public.platform_credit_funding_account_access(id))');
        DB::statement('CREATE POLICY incurred_funding_update ON plan_accounts FOR UPDATE USING (public.platform_credit_funding_account_access(id)) WITH CHECK (public.platform_credit_funding_account_access(id))');
        DB::statement("CREATE POLICY incurred_debit_read ON credit_entries FOR SELECT USING (kind='provider_usage' AND delta<=0 AND public.platform_credit_funding_account_access(account_id))");
        DB::statement("CREATE POLICY incurred_debit_insert ON credit_entries FOR INSERT WITH CHECK (kind='provider_usage' AND delta<=0 AND actor_id::text=current_setting('platform.user_id',true) AND public.platform_credit_funding_account_access(account_id))");
        DB::statement('ALTER TABLE credit_policy_outcome_acks ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE credit_policy_outcome_acks FORCE ROW LEVEL SECURITY');
        $scope = "tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS(SELECT 1 FROM credit_executions e WHERE e.id=credit_policy_outcome_acks.execution_id AND e.tenant_id=credit_policy_outcome_acks.tenant_id AND e.workspace_id=credit_policy_outcome_acks.workspace_id)";
        DB::statement("CREATE POLICY policy_ack_scope ON credit_policy_outcome_acks USING ({$scope}) WITH CHECK ({$scope})");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.platform_credit_release_evidence_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.policy_release_evidence IS NOT NULL AND NEW.policy_release_evidence IS DISTINCT FROM OLD.policy_release_evidence THEN
                    RAISE EXCEPTION 'credit_release_evidence_immutable';
                END IF;
                IF NEW.policy_release_evidence IS NOT NULL AND NEW.state <> 'released' THEN
                    RAISE EXCEPTION 'credit_release_evidence_requires_release';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER credit_release_evidence_immutable BEFORE UPDATE ON credit_reservations
                FOR EACH ROW EXECUTE FUNCTION public.platform_credit_release_evidence_immutable();
            SQL);
    }

    public function down(): void
    {
        if (! app()->environment('testing') || config('database.connections.migrator.database') !== 'aiblue_platform_test') {
            throw new RuntimeException('Retain incurred-usage lineage; use reviewed forward recovery.');
        }
        DB::statement('DROP FUNCTION public.platform_credit_operator_authorized(uuid,uuid,uuid,uuid,text,bigint,uuid,text)');
        Schema::dropIfExists('credit_accounting_authorizations');
        DB::statement('DROP FUNCTION public.platform_credit_accounting_operator(uuid,uuid)');
        Schema::dropIfExists('credit_policy_outcome_acks');
        DB::statement('DROP TRIGGER credit_release_evidence_immutable ON credit_reservations');
        DB::statement('DROP FUNCTION public.platform_credit_release_evidence_immutable()');
        foreach (['credit_executions', 'credit_reservations', 'credit_usage_receipts', 'credit_settlements'] as $table) {
            DB::statement("DROP POLICY incurred_credit_read ON {$table}");
        }
        DB::statement('DROP POLICY incurred_credit_lock ON credit_executions');
        DB::statement('DROP POLICY incurred_credit_update ON credit_reservations');
        foreach (['credit_usage_receipts', 'credit_settlements'] as $table) {
            DB::statement("DROP POLICY incurred_credit_insert ON {$table}");
        }
        DB::statement('DROP POLICY incurred_funding_read ON plan_accounts');
        DB::statement('DROP POLICY incurred_funding_update ON plan_accounts');
        DB::statement('DROP POLICY incurred_debit_read ON credit_entries');
        DB::statement('DROP POLICY incurred_debit_insert ON credit_entries');
        DB::statement('DROP FUNCTION public.platform_credit_funding_account_access(uuid)');
        DB::statement('DROP FUNCTION public.platform_credit_accounting_access(uuid,uuid,uuid)');
        DB::statement('DROP TRIGGER credit_account_lineage ON credit_executions');
        DB::statement('DROP FUNCTION public.platform_credit_account_created()');
        Schema::dropIfExists('credit_accounting_lineage');
        foreach (['credit_usage_receipts', 'credit_reservations'] as $table) {
            DB::statement("DROP INDEX {$table}_outcome_lineage");
        }
        Schema::table('credit_reservations', fn (Blueprint $t) => $t->dropColumn('policy_release_evidence'));
        Schema::table('credit_settlements', fn (Blueprint $t) => $t->dropColumn('outbox_evidence'));
    }
};
