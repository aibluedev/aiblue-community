<?php

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Fixtures\PersonalOverviewFixture;
use Tests\TestCase;

final class PersonalOverviewTest extends TestCase
{
    use DatabaseMigrations;

    public function test_personal_analytics_reconciles_scoped_sources_and_keeps_existing_entries(): void
    {
        $this->travelTo(now()->utc()->setTime(15, 30));
        $fixture = PersonalOverviewFixture::create();
        Http::preventStrayRequests();
        DB::setDefaultConnection('pgsql');

        try {
            $this->actingAs($fixture['owner']);
            $response = $this->get('/dashboard?days=7&group=week');
            $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertInertia(fn (Page $page) => $page->component('platform/workspace')
                    ->where('overview.version', 1)
                    ->where('overview.filters.workspace', $fixture['work'])
                    ->where('overview.filters.group', 'week')
                    ->has('overview.scopes', 2)
                    ->where('overview.activity.requests', $fixture['requests'])
                    ->where('overview.activity.attempts', $fixture['attempts'])
                    ->where('overview.activity.credits', $fixture['credits'])
                    ->has('overview.activity.details.rows', 8)
                    ->where('overview.activity.details.more', true)
                    ->where('overview.wallets.0.available', 2720)
                    ->where('overview.resources.projectCount', 1)
                    ->has('overview.resources.connectors', 2));
            $payload = $response->inertiaProps('overview.activity');
            foreach (['requests', 'attempts', 'credits'] as $metric) {
                $this->assertSame($fixture[$metric], array_sum(array_column($payload['trend'], $metric)));
            }
            $this->assertSame($fixture['requests'], array_sum($payload['outcomes']));
            $response->assertDontSee('private_peer_provider')->assertDontSee('private_project_provider')
                ->assertDontSee('private-runtime-snapshot')->assertDontSee('fixture-private-credential')
                ->assertDontSee('private synthetic title')->assertDontSee('old_provider');

            $this->get('/dashboard?days=7&page=2')->assertOk()->assertInertia(fn (Page $page) => $page
                ->where('overview.activity.details.page', 2)->has('overview.activity.details.rows', 3)
                ->has('overview.activity.trend', 7));
            $this->get('/dashboard?workspace='.$fixture['empty'])->assertOk()
                ->assertInertia(fn (Page $page) => $page->where('overview.activity.requests', 0)->where('overview.wallets', []));
            $this->get('/dashboard?workspace='.$fixture['foreign'])->assertNotFound();
            $this->getJson('/dashboard?group=hour&days=10&page=1001')->assertUnprocessable();
            $this->get('/dashboard?entry=connectors')->assertOk()->assertInertia(fn (Page $page) => $page->missing('overview'));
            $this->get('/dashboard?entry=workspaces')->assertOk()->assertInertia(fn (Page $page) => $page->missing('overview')->has('workspaces', 2));
            $this->get('/settings/usage')->assertOk()->assertInertia(fn (Page $page) => $page->component('settings/usage')->has('usage.workspaces', 2));
            $this->get('/operator/overview')->assertForbidden();

            $this->actingAs($fixture['observer'])->get('/dashboard')->assertOk()
                ->assertInertia(fn (Page $page) => $page->where('overview.activity', null)->where('overview.wallets', []));
            $this->actingAs($fixture['peer'])->get('/dashboard?workspace='.$fixture['empty'])->assertNotFound();
            Http::assertNothingSent();
        } finally {
            DB::setDefaultConnection('migrator');
        }
    }
}
