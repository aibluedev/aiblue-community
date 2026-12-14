<?php

namespace Tests\Unit;

use App\Infrastructure\AI\ResponsesProtocol;
use App\Platform\AI\NativeSearchLimit;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class NativeSearchLimitTest extends TestCase
{
    public function test_new_web_requests_have_room_to_search_and_open_sources_while_legacy_requests_keep_their_ceiling(): void
    {
        $protocol = new ResponsesProtocol;
        $request = ['model' => 'synthetic-model', 'web_search' => true];
        $legacy = $protocol->payload('openai', $request);
        $this->assertSame(2, $legacy['max_tool_calls']);
        $this->assertSame(['reasoning.encrypted_content'], $legacy['include']);
        // Independently generated from the released 22dafb8 adapter, not this implementation.
        $this->assertSame('011cacac8aa8d72c7ef53211b8bb07395342a1dcace0988e13845da510d34444',
            hash('sha256', json_encode($legacy, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
        $frozen = NativeSearchLimit::freeze('openai', true);
        $body = $protocol->payload('openai', [...$request, 'native_search_max_calls' => $frozen]);
        $this->assertSame(6, $body['max_tool_calls']);
        $this->assertContains('web_search_call.action.sources', $body['include']);
        $this->assertFalse($body['store']);
        $this->assertSame(2, NativeSearchLimit::freeze('openai', false));
        $this->assertSame(2, NativeSearchLimit::freeze('anthropic', true));
    }

    public function test_unbounded_or_untyped_limits_fail_before_dispatch(): void
    {
        foreach ([0, 7, '6', true, -1] as $limit) {
            try {
                (new ResponsesProtocol)->payload('openai', ['model' => 'synthetic-model', 'native_search_max_calls' => $limit]);
                $this->fail('Invalid native tool ceiling accepted');
            } catch (HttpException $e) {
                $this->assertSame('native_search_limit_invalid', $e->getMessage());
            }
        }
    }
}
