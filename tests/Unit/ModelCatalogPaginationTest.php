<?php

namespace Tests\Unit;

use App\Platform\AI\ProviderCatalog;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Real parser + HTTP fake only. No Laravel kernel, database, queue or provider generation. */
class ModelCatalogPaginationTest extends TestCase
{
    private ?Container $previousFacade;

    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousContainer = Container::getInstance();
        $app = new Application;
        $app->instance('config', new Repository(['ai' => ['anthropic_version' => '2026-10-21']]));
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Http::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public static function malformedContinuations(): array
    {
        return [
            'anthropic missing cursor' => ['anthropic', ['data' => [['id' => 'fixture-first']], 'has_more' => true]],
            'anthropic empty cursor' => ['anthropic', ['data' => [['id' => 'fixture-first']], 'has_more' => true, 'last_id' => '']],
            'gemini non-string cursor' => ['gemini', ['models' => [], 'nextPageToken' => ['not-an-opaque-token']]],
        ];
    }

    #[DataProvider('malformedContinuations')]
    public function test_claimed_continuation_without_valid_cursor_is_not_a_successful_partial_catalog(string $provider, array $body): void
    {
        Http::fake(fn () => Http::response($body));
        try {
            ProviderCatalog::discover($provider, 'SYNTHETIC-NOT-A-PROVIDER-KEY');
            $this->fail('Malformed pagination cannot become a current catalog');
        } catch (HttpException $failure) {
            $this->assertSame(422, $failure->getStatusCode());
            $this->assertSame('provider_discovery_cursor_invalid', $failure->getMessage());
        }
        Http::assertSentCount(1);
    }

    public static function paginatedProviders(): array
    {
        return [
            ['anthropic', 'https://api.anthropic.com/v1/models'],
            ['gemini', 'https://generativelanguage.googleapis.com/v1beta/models'],
        ];
    }

    #[DataProvider('paginatedProviders')]
    public function test_repeated_cursor_does_not_publish_partial_success(string $provider, string $endpoint): void
    {
        Http::fake(function ($request) use ($provider, $endpoint) {
            $this->assertSame($endpoint, strtok($request->url(), '?'));

            return Http::response($provider === 'anthropic'
                ? ['data' => [['id' => 'fixture-first']], 'has_more' => true, 'last_id' => 'fixture-cursor']
                : ['models' => [['name' => 'models/fixture-first', 'supportedGenerationMethods' => ['generateContent']]], 'nextPageToken' => 'fixture-cursor']);
        });
        try {
            ProviderCatalog::discover($provider, 'SYNTHETIC-NOT-A-PROVIDER-KEY');
            $this->fail('A repeated cursor cannot become a current catalog');
        } catch (HttpException $failure) {
            $this->assertSame('provider_discovery_cursor_invalid', $failure->getMessage());
        }
        Http::assertSentCount(2);
    }

    #[DataProvider('paginatedProviders')]
    public function test_valid_two_page_catalog_remains_supported_without_following_a_cursor_as_a_url(string $provider, string $endpoint): void
    {
        $page = 0;
        Http::fake(function ($request) use ($provider, $endpoint, &$page) {
            $this->assertSame($endpoint, strtok($request->url(), '?'));
            $page++;

            return Http::response($provider === 'anthropic'
                ? ['data' => [['id' => 'fixture-page-'.$page]], 'has_more' => $page === 1, 'last_id' => $page === 1 ? 'https://not-a-provider.invalid/opaque' : null]
                : ['models' => [['name' => 'models/fixture-page-'.$page, 'supportedGenerationMethods' => ['generateContent']]], 'nextPageToken' => $page === 1 ? 'https://not-a-provider.invalid/opaque' : null]);
        });
        $catalog = ProviderCatalog::discover($provider, 'SYNTHETIC-NOT-A-PROVIDER-KEY');
        $this->assertSame(['fixture-page-1', 'fixture-page-2'], $catalog['ids']);
        Http::assertSentCount(2);
    }
}
