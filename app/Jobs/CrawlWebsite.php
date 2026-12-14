<?php

namespace App\Jobs;

use App\Platform\AI\WebsiteExchange;
use App\Platform\AI\Websites;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CrawlWebsite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $website, public string $operation)
    {
        $this->onQueue('websites');
    }

    public function handle(TenantContext $context, Websites $sites, WebsiteExchange $exchange): void
    {
        try {
            $config = $context->run($this->principal, $this->tenant, fn () => $sites->claim($this->workspace, $this->website, $this->operation));
            if ($config === null) {
                return;
            }
            $result = $config['publication'] ?? $exchange->crawl($config);
            if (! in_array($result['status'] ?? '', ['ready', 'partial'], true)) {
                $reason = $result['reason'] ?? ($result['failures'][0]['reason'] ?? 'website_fetch_failed');
                $this->failure(in_array($reason, Websites::FETCH_ERRORS, true) ? $reason : 'website_fetch_failed');

                return;
            }
            $revision = $context->run($this->principal, $this->tenant, fn () => $sites->accept($this->workspace, $this->website, $this->operation, $result));
            if ($revision === null) {
                return;
            }
            foreach ($result['pages'] as $page) {
                $source = $context->run($this->principal, $this->tenant, fn () => $sites->publishPage($this->workspace, $this->website, $this->operation, $revision, $page));
                if ($source === null) {
                    return;
                }
                $context->run($this->principal, $this->tenant, fn () => $sites->prepared($this->workspace, $source));
            }
        } catch (\Throwable $error) {
            $safe = ['source_document_quota', 'source_storage_quota', 'source_document_version_quota', 'source_version_retention_quota', 'source_index_quota', 'website_worker_receipt_invalid', 'website_worker_unavailable', 'website_job_size', 'website_preview_unavailable'];
            $this->failure(in_array($error->getMessage(), $safe, true) ? $error->getMessage() : 'website_ingestion_failed');
        }
    }

    private function failure(string $reason): void
    {
        try {
            app(TenantContext::class)->run($this->principal, $this->tenant, fn () => app(Websites::class)->fail($this->workspace, $this->website, $this->operation, $reason));
        } catch (\Throwable) {
            // Revocation/DB failure must not log URL bodies, query data, exception SQL or prompts.
        }
    }

    public function failed(?\Throwable $error): void
    {
        $this->failure('website_worker_unavailable');
    }
}
