<?php

namespace App\Jobs;

use App\Platform\AI\Credentials;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Only identity/revision coordinates enter the queue. Never credentials or an operator session. */
final class SyncModelCatalog implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $provider, public string $revision) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [300, 1800, 21600];
    }

    public function handle(TenantContext $context, Credentials $credentials): void
    {
        try {
            $context->run($this->principal, $this->tenant, fn () => $credentials->syncDiscovery($this->workspace, $this->provider, $this->revision));
        } catch (HttpExceptionInterface|RecordNotFoundException) {
            // Revoked membership/delegation/configuration or removed credential: stop this chain.
            // No privileged retry, user impersonation or fallback tenant connection.
        } catch (\Throwable) {
            // Queue retries are bounded. Never persist a provider body, key or raw SQL diagnostic.
            throw new \RuntimeException('catalog_metadata_sync_execution_failed');
        }
    }
}
