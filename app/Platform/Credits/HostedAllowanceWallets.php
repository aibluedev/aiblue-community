<?php

namespace App\Platform\Credits;

use App\Models\User;
use App\Platform\AI\Operator;
use App\Platform\AI\Scope;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Host-owned allowance grants use the existing wallet and immutable credit journal. */
final class HostedAllowanceWallets
{
    public static function scopeKey(string $period): string
    {
        return 'hosted-period:'.$period;
    }

    /** Caller holds the verified tenant lock and commits the paid period in this transaction. */
    public function grant(string $period, int $beneficiary, int $units, string $proof): void
    {
        Operator::authorize();
        $ctx = app(TenantContext::class);
        $tenant = $ctx->tenantId();
        abort_unless(DB::transactionLevel() > 0 && Str::isUuid($period) && $units > 0 && preg_match('/\A[a-f0-9]{64}\z/', $proof), 422);
        $user = User::whereKey($beneficiary)->lock('FOR NO KEY UPDATE')->firstOrFail();
        abort_unless($user->isActive() && DB::table('tenant_memberships')->where('tenant_id', $tenant)->where('user_id', $beneficiary)->exists(), 403);

        $key = self::scopeKey($period);
        $wallet = DB::table('plan_accounts')->where('id', $period)->lockForUpdate()->first();
        if (! $wallet) {
            $plan = app(PlanFoundation::class)->free();
            DB::table('plan_accounts')->insert([
                'id' => $period, 'user_id' => $beneficiary, 'tenant_id' => $tenant, 'workspace_id' => null,
                'scope_key' => $key, 'plan_id' => $plan['id'], 'plan_snapshot' => Scope::json(['source' => 'hosted_allowance']),
                'credit_balance' => $units,
            ]);
            DB::table('credit_entries')->insert([
                'id' => (string) Str::uuid(), 'account_id' => $period, 'tenant_id' => $tenant, 'workspace_id' => null,
                'kind' => 'hosted_allowance', 'delta' => $units, 'balance_after' => $units,
                'reason' => 'Included hosted paid-period allowance', 'idempotency_key' => $key,
                'request_hash' => $proof, 'actor_id' => $ctx->userId(), 'created_at' => now(),
            ]);

            return;
        }

        abort_unless($wallet->tenant_id === $tenant && $wallet->user_id === $beneficiary && $wallet->workspace_id === null && $wallet->scope_key === $key, 409);
        abort_unless(DB::table('credit_entries')->where('account_id', $period)->where('idempotency_key', $key)
            ->where('kind', 'hosted_allowance')->where('delta', $units)->where('request_hash', $proof)->exists(), 409);
    }
}
