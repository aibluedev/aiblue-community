<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $owner = DB::selectOne('SELECT rolsuper OR rolbypassrls AS trusted FROM pg_roles WHERE rolname=current_user');
        if (! $owner?->trusted) {
            throw new RuntimeException('Scoped execution expiry requires the trusted migrator role.');
        }
        Schema::table('ai_execution_envelopes', function (Blueprint $t) {
            $t->timestampTz('expires_at')->nullable();
            $t->index(['closed_at', 'expires_at']);
        });
        Schema::table('ai_execution_allocations', function (Blueprint $t) {
            $t->uuid('hold_connection')->nullable();
            $t->uuid('hold_account')->nullable();
            $t->bigInteger('hold_units')->nullable();
            $t->bigInteger('hold_credits')->nullable();
        });
        // This accounting-only capability accepts no identifiers from callers. It never touches child runs or receipts.
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.ai_execution_allocations ADD CONSTRAINT scoped_tracked_hold
                CHECK ((hold_units IS NULL AND hold_credits IS NULL AND hold_connection IS NULL AND hold_account IS NULL)
                    OR (hold_units IS NOT NULL AND hold_units > 0 AND hold_credits IS NOT NULL AND hold_credits >= 0
                        AND hold_connection IS NOT NULL AND (hold_credits = 0 OR hold_account IS NOT NULL)));
            CREATE OR REPLACE FUNCTION public.guard_scoped_hold_lineage() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
            BEGIN
                IF ROW(OLD.hold_connection, OLD.hold_account, OLD.hold_units, OLD.hold_credits, OLD.snapshot, OLD.digest,
                       OLD.tenant_id, OLD.workspace_id, OLD.project_id, OLD.principal_id, OLD.envelope_id, OLD.stage)
                   IS DISTINCT FROM
                   ROW(NEW.hold_connection, NEW.hold_account, NEW.hold_units, NEW.hold_credits, NEW.snapshot, NEW.digest,
                       NEW.tenant_id, NEW.workspace_id, NEW.project_id, NEW.principal_id, NEW.envelope_id, NEW.stage)
                   OR (OLD.run_id IS NOT NULL AND OLD.run_id IS DISTINCT FROM NEW.run_id)
                   OR (OLD.closed_at IS NOT NULL AND OLD.closed_at IS DISTINCT FROM NEW.closed_at) THEN
                    RAISE EXCEPTION 'Scoped hold lineage is immutable';
                END IF;
                RETURN NEW;
            END
            $$;
            CREATE TRIGGER scoped_hold_lineage BEFORE UPDATE ON public.ai_execution_allocations
              FOR EACH ROW EXECUTE FUNCTION public.guard_scoped_hold_lineage();
            CREATE OR REPLACE FUNCTION public.expire_scoped_execution_holds() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
            DECLARE
                envelope record;
                allocation record;
                expired integer := 0;
            BEGIN
                FOR envelope IN
                    SELECT id, tenant_id, workspace_id, project_id, principal_id
                    FROM public.ai_execution_envelopes
                    WHERE closed_at IS NULL AND expires_at <= CURRENT_TIMESTAMP
                    ORDER BY expires_at, id LIMIT 20 FOR UPDATE SKIP LOCKED
                LOOP
                    FOR allocation IN
                        SELECT id, hold_connection, hold_account, hold_units, hold_credits
                        FROM public.ai_execution_allocations
                        WHERE envelope_id = envelope.id AND tenant_id = envelope.tenant_id
                            AND workspace_id = envelope.workspace_id AND project_id = envelope.project_id
                            AND principal_id = envelope.principal_id AND run_id IS NULL AND closed_at IS NULL
                        ORDER BY hold_connection, id FOR UPDATE
                    LOOP
                        IF allocation.hold_units IS NULL OR allocation.hold_units <= 0 OR allocation.hold_credits IS NULL
                            OR allocation.hold_credits < 0 THEN
                            RAISE EXCEPTION 'Untracked scoped execution hold';
                        END IF;
                        UPDATE public.ai_projects SET budget_reserved = budget_reserved - allocation.hold_units
                            WHERE id = envelope.project_id AND tenant_id = envelope.tenant_id
                                AND workspace_id = envelope.workspace_id AND budget_reserved >= allocation.hold_units;
                        IF NOT FOUND THEN RAISE EXCEPTION 'Scoped project reservation mismatch'; END IF;
                        UPDATE public.ai_credentials SET budget_reserved = budget_reserved - allocation.hold_units
                            WHERE id = allocation.hold_connection AND tenant_id = envelope.tenant_id
                                AND workspace_id = envelope.workspace_id AND budget_reserved >= allocation.hold_units;
                        IF NOT FOUND THEN RAISE EXCEPTION 'Scoped provider reservation mismatch'; END IF;
                        IF allocation.hold_credits > 0 THEN
                            UPDATE public.plan_accounts SET credit_reserved = credit_reserved - allocation.hold_credits
                                WHERE id = allocation.hold_account AND user_id = envelope.principal_id
                                    AND (tenant_id IS NULL OR tenant_id = envelope.tenant_id)
                                    AND (workspace_id IS NULL OR workspace_id = envelope.workspace_id)
                                    AND credit_reserved >= allocation.hold_credits;
                            IF NOT FOUND THEN RAISE EXCEPTION 'Scoped credit reservation mismatch'; END IF;
                        END IF;
                        UPDATE public.ai_execution_allocations SET closed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                            WHERE id = allocation.id;
                    END LOOP;
                    UPDATE public.ai_execution_envelopes SET closed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                        WHERE id = envelope.id;
                    expired := expired + 1;
                END LOOP;
                RETURN expired;
            END
            $$;
            REVOKE ALL ON FUNCTION public.expire_scoped_execution_holds() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.expire_scoped_execution_holds() TO platform_runtime;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION public.expire_scoped_execution_holds()');
        DB::statement('DROP TRIGGER scoped_hold_lineage ON public.ai_execution_allocations');
        DB::statement('DROP FUNCTION public.guard_scoped_hold_lineage()');
        DB::statement('ALTER TABLE public.ai_execution_allocations DROP CONSTRAINT scoped_tracked_hold');
        Schema::table('ai_execution_allocations', fn (Blueprint $t) => $t->dropColumn(['hold_connection', 'hold_account', 'hold_units', 'hold_credits']));
        Schema::table('ai_execution_envelopes', function (Blueprint $t) {
            $t->dropIndex(['closed_at', 'expires_at']);
            $t->dropColumn('expires_at');
        });
    }
};
