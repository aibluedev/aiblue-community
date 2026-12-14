<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerExecutionPolicy;
use App\Models\User;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Receipt/release lineage is the durable obligation; outbox delivery is secondary. */
final class ExecutionPolicyAccounting
{
    /**
     * @param  array<array-key, mixed>  $value
     */
    public static function digest(array $value): string
    {
        $sort = function (mixed $item) use (&$sort): mixed {
            if (! is_array($item)) {
                return $item;
            }
            if (! array_is_list($item)) {
                ksort($item, SORT_STRING);
            }

            return array_map($sort, $item);
        };

        return hash('sha256', json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>
     */
    public function knownReceipt(string $workspace, string $receipt): array
    {
        return $this->apply($workspace, 'receipt', $receipt);
    }

    /**
     * @return array<string, mixed>
     */
    public function releasedReservation(string $workspace, string $reservation): array
    {
        return $this->apply($workspace, 'release', $reservation);
    }

    /**
     * Execution → credit hold → funding account, before ANY optional callback lock.
     *
     * @return array<string, mixed>
     */
    private function source(string $workspace, string $kind, string $id): array
    {
        $scope = app(CreditAccountingScope::class);
        $origin = $scope->get($kind === 'receipt' ? 'credit_usage_receipts' : 'credit_reservations', $workspace, $id);
        $e = $scope->table('credit_executions', $workspace)->where('id', $origin->execution_id)->lockForUpdate()->firstOrFail();
        if ($e->principal_id !== app(TenantContext::class)->userId()) {
            $this->authorizeOperator($workspace);
            $scope->assertOperatorOrigin($workspace, $e, $kind, $id);
        }
        $f = json_decode($e->snapshot, true, 64, JSON_THROW_ON_ERROR);
        abort_unless(hash_equals($e->digest, self::digest($f)), 409, 'credit_snapshot_integrity_failed');
        $hold = $scope->table('credit_reservations', $workspace)->where('execution_id', $e->id)->where('attempt_key', $origin->attempt_key)->lockForUpdate()->firstOrFail();
        abort_unless($hold->account_id === ($f['account_id'] ?? null), 409, 'credit_funding_identity_conflict');
        if ($hold->account_id !== null) {
            DB::table('plan_accounts')->where('id', $hold->account_id)->where('user_id', $e->principal_id)->lockForUpdate()->firstOrFail();
        }
        if ($kind === 'receipt') {
            $evidence = ['kind' => 'known_usage', 'receipt_id' => $origin->id, 'receipt_hash' => $origin->receipt_hash, 'basis' => $origin->basis];
        } else {
            abort_unless($hold->state === 'released' && $hold->policy_release_evidence !== null, 409, 'credit_release_lineage_required');
            $evidence = json_decode($hold->policy_release_evidence, true, 32, JSON_THROW_ON_ERROR);
            if ($evidence['kind'] === 'admission_unsent') {
                abort_unless($hold->attempt_id === null && $evidence['reservation_id'] === $hold->id && $evidence['execution_id'] === $e->id, 409);
            } else {
                abort_unless($evidence['kind'] === 'attempt_unsent' && $evidence['attempt_id'] === $hold->attempt_id && in_array($evidence['state'], ['cancelled_before_dispatch', 'not_dispatched'], true), 409);
            }
        }

        return ['tenant' => $e->tenant_id, 'workspace' => $workspace, 'user' => $e->principal_id, 'execution' => $e->id, 'attempt_key' => $hold->attempt_key, 'policy' => $f['customer_execution_policy'] ?? null, 'evidence' => $evidence, 'kind' => $kind, 'id' => $origin->id];
    }

    /**
     * @return array<string, mixed>
     */
    private function apply(string $workspace, string $kind, string $id): array
    {
        $source = null;
        try {
            return DB::transaction(function () use ($workspace, $kind, $id, &$source) {
                $source = $this->source($workspace, $kind, $id);
                if ($source['policy'] === null) {
                    return ['state' => 'not_applicable', 'origin_id' => $id];
                }
                $column = $kind === 'receipt' ? 'receipt_id' : 'reservation_id';
                $ack = app(CreditAccountingScope::class)->table('credit_policy_outcome_acks', $workspace)->where($column, $id)->first();
                $policyHash = self::digest($source['policy']);
                $evidenceHash = self::digest($source['evidence']);
                if ($ack) {
                    abort_unless($ack->policy_sha256 === $policyHash && $ack->evidence_sha256 === $evidenceHash, 409, 'credit_policy_ack_conflict');

                    return ['state' => 'applied', 'origin_id' => $id];
                }
                app(CustomerExecutionPolicy::class)->outcome($workspace, $source['user'], $source['attempt_key'], $source['policy'], $source['evidence']);
                // Ack failure rolls back the local callback, never the captured receipt.
                DB::table('credit_policy_outcome_acks')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $source['tenant'], 'workspace_id' => $workspace, 'execution_id' => $source['execution'], $column => $id, 'policy_sha256' => $policyHash, 'evidence_sha256' => $evidenceHash, 'created_at' => now()]);

                return ['state' => 'applied', 'origin_id' => $id];
            });
        } catch (\Throwable) {
            // If callback AND notification fail, the immutable origin and frozen
            // execution still have no ack: pending() discovers the obligation.
            if ($source !== null && $source['policy'] !== null) {
                $data = ['schema' => 'customer-execution-outcome.v1', 'attempt_key' => $source['attempt_key'], 'policy' => $source['policy'], 'evidence' => $source['evidence'], 'origin_kind' => $kind, 'origin_id' => $id];
                $this->notify('execution_policy.outcome_deferred', $source, $data, 'policy-outcome:'.self::digest($data));
            }

            return ['state' => 'pending', 'origin_id' => $id];
        }
    }

    /**
     * Each notification owns a savepoint; SQL/auth failure cannot poison receipt TX.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $source
     */
    private function notify(string $type, array $source, array $data, string $key): void
    {
        try {
            DB::transaction(fn () => ManagementEvents::record($type, $source['user'], $data, $source['tenant'], $source['workspace'], $key));
        } catch (\Throwable) {
            // Captured obligation/ack is authoritative and independent of this outbox.
        }
    }

    private function authorizeOperator(string $workspace): void
    {
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        $context->authorizeWorkspace($workspace);
        $user = User::findOrFail($context->userId());
        abort_unless($user->isActive() && $user->is_operator && $user->two_factor_confirmed_at, 403);
        // No recent password or renewed dispatch permission for captured accounting.
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pending(string $workspace): array
    {
        $this->authorizeOperator($workspace);
        $scope = app(CreditAccountingScope::class);
        $out = [];
        foreach (['receipt' => 'credit_usage_receipts', 'release' => 'credit_reservations'] as $kind => $table) {
            $column = $kind === 'receipt' ? 'receipt_id' : 'reservation_id';
            $q = $scope->table($table, $workspace)->whereNotExists(fn ($a) => $a->selectRaw('1')->from('credit_policy_outcome_acks as ack')->whereColumn('ack.'.$column, $table.'.id')->whereColumn('ack.tenant_id', $table.'.tenant_id')->whereColumn('ack.workspace_id', $table.'.workspace_id'));
            $q->whereExists(fn ($e) => $e->selectRaw('1')->from('credit_executions as captured')->whereColumn('captured.id', $table.'.execution_id')->whereColumn('captured.tenant_id', $table.'.tenant_id')->whereColumn('captured.workspace_id', $table.'.workspace_id')->whereRaw("captured.snapshot->'customer_execution_policy' IS NOT NULL AND captured.snapshot->'customer_execution_policy' <> 'null'::jsonb"));
            if ($kind === 'release') {
                $q->where('state', 'released')->whereNotNull('policy_release_evidence');
            }
            foreach ($q->orderBy('id')->limit(50)->get() as $origin) {
                $e = $scope->get('credit_executions', $workspace, $origin->execution_id);
                $f = json_decode($e->snapshot, true, 64, JSON_THROW_ON_ERROR);
                if (($f['customer_execution_policy'] ?? null) !== null) {
                    $out[] = ['origin_kind' => $kind, 'origin_id' => $origin->id, 'execution_id' => $e->id, 'attempt_key' => $origin->attempt_key, 'user_id' => $e->principal_id, 'frozen_policy' => $f['customer_execution_policy']];
                }
                if (count($out) === 50) {
                    break 2;
                }
            }
        }

        return $out;
    }

    /**
     * Resolve stored evidence IDs, including legacy outbox IDs; never accept caller usage.
     *
     * @return array<string, mixed>
     */
    public function replay(string $workspace, string $id): array
    {
        $this->authorizeOperator($workspace);
        $scope = app(CreditAccountingScope::class);
        $kind = 'receipt';
        $origin = $scope->table('credit_usage_receipts', $workspace)->where('id', $id)->first();
        if (! $origin) {
            $kind = 'release';
            $origin = $scope->table('credit_reservations', $workspace)->where('id', $id)->where('state', 'released')->whereNotNull('policy_release_evidence')->first();
        }
        $legacy = null;
        if (! $origin) {
            $legacy = DB::table('management_events')->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $workspace)->where('id', $id)->where('type', 'execution_policy.outcome_deferred')->firstOrFail();
            $data = json_decode($legacy->data, true, 64, JSON_THROW_ON_ERROR);
            abort_unless($data['schema'] === 'customer-execution-outcome.v1', 422);
            $kind = ($data['evidence']['kind'] ?? '') === 'known_usage' ? 'receipt' : 'release';
            $id = $kind === 'receipt' ? $data['evidence']['receipt_id'] : ($data['evidence']['reservation_id'] ?? '');
            abort_unless(Str::isUuid($id), 409, 'credit_release_lineage_required');
        }
        $result = $scope->withOrigin($workspace, $kind, $id, fn () => $this->apply($workspace, $kind, $id));
        if ($legacy && $result['state'] === 'applied') {
            $this->notify('execution_policy.outcome_applied', ['user' => $legacy->subject_user_id, 'tenant' => $legacy->tenant_id, 'workspace' => $workspace], ['deferred_event' => $legacy->id], 'policy-applied:'.$legacy->id);
        }

        return $result;
    }
}
