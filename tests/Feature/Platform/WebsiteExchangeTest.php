<?php

namespace Tests\Feature\Platform;

use App\Platform\AI\Scope;
use App\Platform\AI\WebsiteExchange;
use Tests\TestCase;

/** Real file broker/worker, but network disabled and no public page or provider request. */
final class WebsiteExchangeTest extends TestCase
{
    public function test_isolated_worker_refuses_private_target_and_returns_hash_bound_receipt(): void
    {
        $configuration = ['url' => 'http://127.0.0.1/', 'mode' => 'single', 'pages' => 1, 'depth' => 0, 'path_prefix' => '/'];
        $result = app(WebsiteExchange::class)->crawl($configuration);
        $this->assertSame('failed', $result['status']);
        $this->assertSame([], $result['pages']);
        $this->assertSame('private_or_reserved_destination', $result['failures'][0]['reason']);
        $this->assertSame(hash('sha256', Scope::json($configuration)), $result['request_sha256']);
    }
}
