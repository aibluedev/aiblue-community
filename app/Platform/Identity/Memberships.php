<?php

namespace App\Platform\Identity;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class Memberships
{
    public function revoke(int $userId): void
    {
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        abort_if($userId === $context->userId(), 422, 'Cannot revoke your own membership.');
        $member = DB::table('tenant_memberships')->where('tenant_id', $context->tenantId())->where('user_id', $userId)->lockForUpdate()->first();
        abort_unless($member !== null, 404);
        // Administrators cannot remove peer administrators through the member UI.
        abort_unless($member->role === 'member', 403);
        DB::table('tenant_memberships')->where('tenant_id', $context->tenantId())->where('user_id', $userId)->delete();
        DB::table('invitations')->where('tenant_id', $context->tenantId())->where('invited_by', $userId)->whereNull('accepted_at')->update(['expires_at' => now()]);
    }
}
