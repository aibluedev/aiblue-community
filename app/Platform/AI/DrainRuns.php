<?php

namespace App\Platform\AI;

use App\Jobs\ExecuteAIRun;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class DrainRuns
{
    public function __invoke(): void
    {
        // Membership metadata is the existing explicit control plane. All AI data uses RLS.
        foreach (DB::table('tenant_memberships')->orderBy('tenant_id')->orderBy('user_id')->cursor() as $member) {
            try {
                app(TenantContext::class)->run($member->user_id, $member->tenant_id, function () use ($member) {
                    foreach (DB::table('ai_runs')->where('principal_id', $member->user_id)->where(fn ($q) => $q->where('state', 'queued')->orWhere(fn ($q) => $q->whereIn('state', ['running', 'cancelling'])->where('lease_until', '<', now())))->limit(50)->get() as $r) {
                        if ($r->state === 'queued') {
                            ExecuteAIRun::dispatch($r->principal_id, $r->tenant_id, $r->workspace_id, $r->id, str_starts_with($r->idempotency_key, ScopedExecutions::KEY_PREFIX))->afterCommit();
                        } else {
                            // Re-read under the run lock as the original principal. A stale
                            // scan cannot overwrite a receipt or a terminal state.
                            app(TenantContext::class)->accountingRun($r->id, fn () => app(Runtime::class)->recoverWorkerLease($r->workspace_id, $r->id));
                        }
                    }
                });
            } catch (\Throwable) { /* A revoked context is never replaced with a privileged connection. */
            }
        }
    }
}
