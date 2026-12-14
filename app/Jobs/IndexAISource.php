<?php

namespace App\Jobs;

use App\Platform\AI\Scope;
use App\Platform\Processing\Indexing;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class IndexAISource implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $index)
    {
        $this->onQueue('documents');
    }

    public function handle(TenantContext $ctx): void
    {
        try {
            $ctx->run($this->principal, $this->tenant, fn () => app(Indexing::class)->next($this->workspace, $this->index));
        } catch (\Throwable) {
            try {
                $ctx->run($this->principal, $this->tenant, fn () => app(Scope::class)->table('ai_source_indexes', $this->workspace)->where('id', $this->index)->update(['status' => 'failed', 'error_code' => 'index_policy_or_quota_failed']));
            } catch (\Throwable) {
            }
        }
    }
}
