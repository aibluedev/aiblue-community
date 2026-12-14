<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_readiness_accepts_redis_numeric_string_and_rejects_stale_worker(): void
    {
        Redis::shouldReceive('ping')->twice()->andReturn('PONG');
        Storage::fake('local');
        Storage::disk('local')->put('.readiness', 'initialized');
        Cache::put('operations:worker-heartbeat', (string) time(), 180);
        $this->getJson('/ready')->assertOk()->assertExactJson(['status' => 'ready']);
        Cache::put('operations:worker-heartbeat', (string) (time() - 121), 180);
        $this->getJson('/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    }

    public function test_locale_preserves_project_search_and_draft_without_accepting_external_destinations(): void
    {
        $project = '34c92b83-2ba8-4e76-8420-b80afad00c0d';
        $this->post('/locale', ['locale' => 'en', 'return_to' => '/tenants/example/chats', 'project_id' => $project, 'q' => 'relatório & revisão'])
            ->assertRedirect('/tenants/example/chats?'.http_build_query(['project_id' => $project, 'q' => 'relatório & revisão']));
        $this->post('/locale', ['locale' => 'pt_BR', 'return_to' => '/chat', 'draft' => $project])->assertRedirect('/chat?draft='.$project);
        $this->post('/locale', ['locale' => 'en', 'return_to' => '/chat?next=https://evil.test'])->assertSessionHasErrors('return_to');
        $this->post('/locale', ['locale' => 'en', 'return_to' => '/chat', 'project_id' => 'invalid'])->assertSessionHasErrors('project_id');
    }

    public function test_locale_redirect_is_local_and_preserves_destination(): void
    {
        $this->from('/login')->post('/locale', ['locale' => 'en', 'return_to' => '/login'])->assertRedirect('/login')->assertSessionHas('locale', 'en');
        $this->post('/locale', ['locale' => 'en', 'return_to' => '//evil.test'])->assertSessionHasErrors('return_to');
        $this->assertSame('en', session('locale'));
    }
}
