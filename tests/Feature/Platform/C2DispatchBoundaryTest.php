<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\AI\AnthropicMessages;
use App\Infrastructure\AI\GeminiContent;
use App\Infrastructure\AI\OpenAIResponses;
use App\Infrastructure\AI\XAIResponses;
use App\Platform\AI\DispatchCancelled;
use App\Platform\AI\Provider;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** No network: reproduce the Stop boundary separately from post-dispatch uncertainty. */
class C2DispatchBoundaryTest extends TestCase
{
    public static function adapters(): array
    {
        return ['OpenAI Responses' => [OpenAIResponses::class], 'Claude Messages' => [AnthropicMessages::class], 'Gemini GenerateContent' => [GeminiContent::class], 'xAI Responses' => [XAIResponses::class]];
    }

    #[DataProvider('adapters')]
    public function test_stop_before_adapter_entry_sends_no_http_request(string $adapter): void
    {
        $this->verifyBoundary($adapter, true);
    }

    #[DataProvider('adapters')]
    public function test_stop_after_configuration_but_before_dispatch_sends_no_http_request(string $adapter): void
    {
        $this->verifyBoundary($adapter, false);
    }

    private function verifyBoundary(string $adapter, bool $stopped): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 200, ['Content-Type' => 'text/event-stream'])]);
        /** @var Provider $provider */
        $provider = new $adapter;
        $request = ['model' => 'synthetic-c2-boundary', 'instructions' => 'Original synthetic Community fixture.', 'messages' => [['role' => 'user', 'content' => 'Synthetic no-cost cancellation.']], 'turns' => [], 'allowed_tools' => [], 'web_search' => false, 'output_limit' => 32];
        $failure = null;
        try {
            $provider->execute('synthetic-c2-not-a-key', $request, function ($type) use (&$stopped) {
                if ($type === 'provider.request.configured') {
                    $stopped = true;
                }
            }, function () use (&$stopped) {
                return $stopped;
            });
        } catch (\Throwable $error) {
            $failure = $error;
        }
        Http::assertNothingSent();
        $this->assertInstanceOf(DispatchCancelled::class, $failure);
    }
}
