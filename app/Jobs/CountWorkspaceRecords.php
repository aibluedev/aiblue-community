<?php

namespace App\Jobs;

use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\WorkspaceAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class CountWorkspaceRecords implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $principalId, public string $tenantId, public string $workspaceId) {}

    public function handle(TenantContext $context, WorkspaceAccess $access): void
    {
        $context->run($this->principalId, $this->tenantId, function () use ($access) {
            $count = $access->records($this->workspaceId)->count();
            Cache::put($access->cacheKey($this->workspaceId, 'job-result'), $count, 60);
        });
    }
}
