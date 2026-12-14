<?php

namespace App\Platform\Processing;

use App\Jobs\TranscribeVoice;
use App\Platform\AI\Scope;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DrainVoice
{
    public function __invoke(): void
    {
        if (! Schema::hasColumn('ai_processing_operations', 'cancel_requested')) {
            return;
        }
        foreach (DB::table('tenant_memberships')->orderBy('tenant_id')->orderBy('user_id')->cursor() as $member) {
            try {
                app(TenantContext::class)->run($member->user_id, $member->tenant_id, function () use ($member) {
                    $rows = DB::table('ai_processing_operations')->where('feature', 'voice')->when($member->role !== 'admin', fn ($q) => $q->where('principal_id', $member->user_id))->where(fn ($q) => $q->whereIn('state', ['queued', 'preparing', 'sending'])->orWhere(fn ($q) => $q->whereNotNull('result')->where('expires_at', '<', now())))->limit(100)->get();
                    foreach ($rows as $op) {
                        app(TenantContext::class)->authorizeWorkspace($op->workspace_id);
                        app(Voice::class)->maintain($op->workspace_id, $op);
                        $fresh = app(Scope::class)->get('ai_processing_operations', $op->workspace_id, $op->id);
                        if ($fresh->state === 'queued') {
                            TranscribeVoice::dispatch($fresh->principal_id, $fresh->tenant_id, $fresh->workspace_id, $fresh->id)->afterCommit();
                        }
                    }
                });
            } catch (\Throwable) { /* No privileged fallback for revoked contexts. */
            }
        }
    }
}
