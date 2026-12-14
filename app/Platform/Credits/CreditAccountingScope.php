<?php

namespace App\Platform\Credits;

use App\Models\User;
use App\Platform\Participation\ProjectQueries;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Closed incurred-usage scope. Does not change general Scope or live admission. */
final class CreditAccountingScope
{
    public const TABLES = ['credit_executions', 'credit_reservations', 'credit_usage_receipts', 'credit_settlements', 'credit_policy_outcome_acks'];

    public function table(string $table, string $workspace): Builder
    {
        abort_unless(in_array($table, self::TABLES, true), 403);
        $context = app(TenantContext::class);
        $tenant = $context->tenantId();
        $user = $context->userId();
        $live = app(WorkspacePolicy::class)->view($user, $tenant, $workspace);
        if (! $live) {
            $allowed = DB::selectOne('SELECT EXISTS(SELECT 1 FROM credit_executions e WHERE e.tenant_id=? AND e.workspace_id=? AND public.platform_credit_accounting_access(e.tenant_id,e.workspace_id,e.id)) AS allowed', [$tenant, $workspace])->allowed;
            abort_unless($allowed, 403, 'credit_accounting_lineage_required');
        }
        $query = DB::table($table)->where($table.'.tenant_id', $tenant)->where($table.'.workspace_id', $workspace);
        if ($table === 'credit_policy_outcome_acks') {
            return $query->whereExists(function ($q) use ($table) {
                $predicate = ProjectQueries::predicate('credit_executions', 'e');
                $q->selectRaw('1')->from('credit_executions as e')->whereColumn('e.id', $table.'.execution_id')->whereColumn('e.tenant_id', $table.'.tenant_id')->whereColumn('e.workspace_id', $table.'.workspace_id')->whereRaw($predicate);
            });
        }

        return ProjectQueries::filter($query, $table);
    }

    public function get(string $table, string $workspace, string $id): \stdClass
    {
        return $this->table($table, $workspace)->where($table.'.id', $id)->firstOrFail();
    }

    /** Explicit signed-in operator recovery, scoped to one already captured origin.
     * Actor remains the operator; platform.user_id is never changed to the beneficiary. */
    public function withOrigin(string $workspace, string $kind, string $id, Closure $callback): mixed
    {
        abort_unless(in_array($kind, ['receipt', 'release'], true), 422);
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        $context->authorizeWorkspace($workspace);
        $actor = User::findOrFail($context->userId());
        abort_unless($actor->isActive() && $actor->is_operator && $actor->two_factor_confirmed_at, 403);

        return DB::transaction(function () use ($workspace, $kind, $id, $callback, $context) {
            $origin = $this->get($kind === 'receipt' ? 'credit_usage_receipts' : 'credit_reservations', $workspace, $id);
            $execution = $this->get('credit_executions', $workspace, $origin->execution_id);
            $snapshot = json_decode($execution->snapshot, true, 64, JSON_THROW_ON_ERROR);
            abort_unless(hash_equals($execution->digest, ExecutionPolicyAccounting::digest($snapshot)), 409, 'credit_snapshot_integrity_failed');
            if ($kind === 'release') {
                abort_unless($origin->state === 'released' && $origin->policy_release_evidence !== null, 409, 'credit_release_lineage_required');
            }
            $authorization = (string) Str::uuid();
            DB::table('credit_accounting_authorizations')->insert(['id' => $authorization, 'tenant_id' => $context->tenantId(), 'workspace_id' => $workspace, 'execution_id' => $execution->id, $kind === 'receipt' ? 'receipt_id' : 'reservation_id' => $origin->id, 'actor_id' => $context->userId(), 'principal_id' => $execution->principal_id, 'account_id' => $snapshot['account_id'], 'snapshot_sha256' => $execution->digest, 'request_transaction' => DB::selectOne('SELECT pg_current_xact_id()::text AS id')->id, 'created_at' => now()]);
            $previous = DB::selectOne("SELECT current_setting('platform.credit_receipt_authorization',true) AS id")->id;
            $succeeded = false;
            try {
                DB::select("SELECT set_config('platform.credit_receipt_authorization',?,true)", [$authorization]);
                $result = $callback();
                $succeeded = true;

                return $result;
            } finally {
                try {
                    DB::select("SELECT set_config('platform.credit_receipt_authorization',?,true)", [$previous ?? '']);
                } catch (\Throwable $cleanup) {
                    if ($succeeded) {
                        throw $cleanup;
                    }
                }
            }
        });
    }

    public function assertOperatorOrigin(string $workspace, \stdClass $execution, string $kind, string $origin): void
    {
        $snapshot = json_decode($execution->snapshot, true, 64, JSON_THROW_ON_ERROR);
        $authorized = DB::selectOne('SELECT public.platform_credit_operator_authorized(?,?,?,?,?,?,?,?) AS allowed', [app(TenantContext::class)->tenantId(), $workspace, $execution->id, $origin, $kind, $execution->principal_id, $snapshot['account_id'], $execution->digest])->allowed;
        abort_unless($authorized, 403, 'explicit_credit_accounting_authorization_required');
    }
}
