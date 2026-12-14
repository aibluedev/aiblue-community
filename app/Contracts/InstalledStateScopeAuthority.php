<?php

namespace App\Contracts;

use App\Platform\Modules\InstalledState\InstalledStateSnapshot;
use Closure;

/** The implementation is a security boundary, not a caller-supplied scope-list adapter. */
interface InstalledStateScopeAuthority
{
    /**
     * Authenticate the fixed local host observation purpose against the real installation.
     * Enumerate the COMPLETE installation/tenant/workspace/project scope inventory and the
     * installed extension set from authoritative storage. Invoke $read once while the same
     * read-only consistent snapshot and authority remain active for every module reader.
     *
     * Never fabricate an app user/session, use BYPASSRLS, widen ordinary TenantContext,
     * silently exclude invisible tenants, or accept a caller's "complete" assertion.
     * Unavailable authority, revoked authorization or enumeration failure must throw.
     *
     * @param  Closure(InstalledStateSnapshot):mixed  $read
     */
    public function readSnapshot(Closure $read): mixed;
}
