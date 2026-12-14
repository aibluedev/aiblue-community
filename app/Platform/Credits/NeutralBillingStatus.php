<?php

namespace App\Platform\Credits;

use App\Contracts\CustomerBillingStatus;
use App\Platform\Tenancy\TenantContext;

final class NeutralBillingStatus implements CustomerBillingStatus
{
    /**
     * @return array<string, mixed>|null
     */
    public function read(string $workspace, int $user): ?array
    {
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);
        abort_unless($user === $context->userId(), 403);

        return null;
    }
}
