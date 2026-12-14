<?php

namespace Tests\Feature\Platform;

use App\Jobs\CrawlWebsite;
use App\Jobs\ParseAISource;
use App\Models\User;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use App\Platform\AI\SourceCapacity;
use App\Platform\AI\WebsiteExchange;
use App\Platform\AI\Websites;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** SIMULATED public HTTP; actual scoped storage, parser queue, indexing and retrieval. No AI keys. */
final class WebsiteKnowledgeTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $member;

    private string $tenant;

    private string $w;

    private string $project;

    private string $otherProject;

    private string $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->w = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED website tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED website workspace']);
        foreach ([$this->owner, $this->member] as $user) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $user->id, 'role' => $user->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $user->id]);
        }
        $this->actingAs($this->owner);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->w, 'SIMULATED website project', 'writing');
            app(Participation::class)->grant($this->w, $this->project, $this->member->id, 'member');
            $this->otherProject = app(Profiles::class)->create($this->w, 'SIMULATED other project', 'writing');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'SIMULATED']);
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $f): mixed
    {
        return app(TenantContext::class)->run((int) auth()->id(), $this->tenant, $f);
    }

    /** @return array<string,mixed> */
    private function addData(): array
    {
        return ['action' => 'add', 'request_id' => (string) Str::uuid(), 'url' => 'https://fixture.example/docs/', 'mode' => 'single', 'pages' => 1, 'depth' => 0, 'path_prefix' => '/docs/', 'acknowledged' => true];
    }

    private function add(?array $data = null): string
    {
        return $this->within(fn () => app(Websites::class)->mutate($this->w, $this->project, $data ?? $this->addData()));
    }

    private function action(string $site, string $action): void
    {
        $this->within(function () use ($site, $action) {
            $row = app(Scope::class)->get('ai_websites', $this->w, $site);
            app(Websites::class)->mutate($this->w, $this->project, ['action' => $action, 'request_id' => (string) Str::uuid(), 'website_id' => $site, 'version' => $row->lock_version]);
        });
    }

    /** @return array<string,mixed> */
    private function receipt(bool $partial = false): array
    {
        $text = 'SIMULATED beginning fact. '.str_repeat('middle context ', 1000).' FINALWEBSITEFACT997';

        return ['parser' => 'bounded-public-web-v1', 'status' => $partial ? 'partial' : 'ready', 'rendered_javascript' => false, 'complete_website_claim' => false, 'pages' => [['url' => 'https://fixture.example/docs/', 'effective_url' => 'https://fixture.example/docs/', 'title' => 'SIMULATED reference', 'retrieved_at' => '2026-11-02T12:00:00+00:00', 'raw_sha256' => hash('sha256', 'SIMULATED HTML'), 'text_sha256' => hash('sha256', $text), 'text' => $text]], 'failures' => $partial ? [['url' => 'https://fixture.example/docs/unavailable', 'reason' => 'http_not_successful']] : []];
    }

    private function crawl(string $site, array $receipt): object
    {
        $exchange = new class($receipt) extends WebsiteExchange
        {
            public int $calls = 0;

            public function __construct(private array $receipt) {}

            public function crawl(array $configuration): array
            {
                $this->calls++;

                return $this->receipt;
            }
        };
        $operation = $this->within(fn () => app(Scope::class)->get('ai_websites', $this->w, $site)->operation);
        $job = new CrawlWebsite($this->owner->id, $this->tenant, $this->w, $site, $operation);
        $job->handle(app(TenantContext::class), app(Websites::class), $exchange);
        // Replaying the same queued job must not fetch again.
        $job->handle(app(TenantContext::class), app(Websites::class), $exchange);
        $this->assertSame(1, $exchange->calls);

        return $exchange;
    }

    private function parse(string $site): void
    {
        $ids = $this->within(fn () => app(Scope::class)->table('ai_sources', $this->w)->where('website_id', $site)->where('status', 'quarantined')->pluck('id')->all());
        foreach ($ids as $id) {
            (new ParseAISource($this->owner->id, $this->tenant, $this->w, $id))->handle(app(TenantContext::class), app(Scope::class));
        }
    }

    private function select(string $site, array $keys): void
    {
        $this->within(function () use ($site, $keys) {
            $r = app(Scope::class)->get('ai_websites', $this->w, $site);
            app(Websites::class)->mutate($this->w, $this->project, ['action' => 'select', 'website_id' => $site, 'version' => $r->lock_version, 'request_id' => (string) Str::uuid(), 'acknowledged' => true, 'selected_pages' => $keys]);
        });
        $exchange = $this->mock(WebsiteExchange::class);
        $exchange->shouldNotReceive('crawl');
        $op = $this->within(fn () => app(Scope::class)->get('ai_websites', $this->w, $site)->operation);
        $job = new CrawlWebsite($this->owner->id, $this->tenant, $this->w, $site, $op);
        $job->handle(app(TenantContext::class), app(Websites::class), $exchange);
        $job->handle(app(TenantContext::class), app(Websites::class), $exchange);
    }

    public function test_crawl_requires_explicit_page_selection_before_sources_or_indexing(): void
    {
        $site = $this->add([...$this->addData(), 'mode' => 'crawl', 'pages' => 2, 'depth' => 1]);
        $receipt = $this->receipt();
        $other = $receipt['pages'][0];
        $other['url'] = $other['effective_url'] = 'https://fixture.example/docs/other';
        $other['text'] = 'SIMULATED excluded UNSELECTEDFACT998';
        $other['text_sha256'] = hash('sha256', $other['text']);
        $receipt['pages'][] = $other;
        $this->crawl($site, $receipt);
        $this->within(function () use ($site) {
            $r = app(Scope::class)->get('ai_websites', $this->w, $site);
            $this->assertSame('preview', $r->status);
            $this->assertGreaterThan(0, $r->preview_bytes);
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->w)->count());
            $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997'));
            $this->assertStringNotContainsString('FINALWEBSITEFACT997', json_encode(app(Websites::class)->index($this->w, $this->project)));
        });
        Queue::assertNotPushed(ParseAISource::class);
        $this->select($site, [hash('sha256', $receipt['pages'][0]['url'])]);
        $this->parse($site);
        $this->within(function () use ($site) {
            $this->assertSame('ready', app(Scope::class)->get('ai_websites', $this->w, $site)->status);
            $this->assertSame(1, app(Scope::class)->table('ai_sources', $this->w)->count());
            $this->assertNotEmpty(app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997'));
            $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'UNSELECTEDFACT998'));
        });
        Http::assertNothingSent();
    }

    public function test_unchanged_refresh_preserves_content_versions_index_and_private_objects(): void
    {
        $site = $this->add();
        $this->crawl($site, $this->receipt());
        $this->parse($site);
        $before = $this->within(fn () => app(Scope::class)->get('ai_websites', $this->w, $site)->current_version_id);
        $files = Storage::disk('local')->allFiles();
        $this->action($site, 'refresh');
        $receipt = $this->receipt();
        $receipt['pages'][0]['retrieved_at'] = '2026-11-02T13:00:00+00:00';
        $this->crawl($site, $receipt);
        $this->within(function () use ($site, $before) {
            $this->assertSame($before, app(Scope::class)->get('ai_websites', $this->w, $site)->current_version_id);
            $this->assertSame(1, app(Scope::class)->table('ai_sources', $this->w)->count());
            $this->assertSame(2, app(Scope::class)->table('ai_website_versions', $this->w)->count());
            $this->assertSame(1, app(Scope::class)->table('ai_configuration_events', $this->w)->where('action', 'website.unchanged')->count());
        });
        $this->assertSame($files, Storage::disk('local')->allFiles());
        Queue::assertPushed(ParseAISource::class, 1);
    }

    public function test_preview_selection_rejects_unlisted_pages_and_foreign_tenant_workspace(): void
    {
        $site = $this->add([...$this->addData(), 'mode' => 'crawl', 'pages' => 2, 'depth' => 1]);
        $this->crawl($site, $this->receipt());
        $row = $this->within(fn () => app(Scope::class)->get('ai_websites', $this->w, $site));
        $body = ['action' => 'select', 'request_id' => (string) Str::uuid(), 'website_id' => $site, 'version' => $row->lock_version, 'acknowledged' => true, 'selected_pages' => [hash('sha256', 'https://foreign.example/')]];
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project.'/websites';
        $this->postJson($path, $body)->assertUnprocessable();
        $foreignTenant = (string) Str::uuid();
        $foreignWorkspace = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $foreignTenant, 'name' => 'SIMULATED foreign tenant']);
        DB::connection('migrator')->table('workspaces')->insert(['id' => $foreignWorkspace, 'tenant_id' => $foreignTenant, 'name' => 'SIMULATED foreign workspace']);
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $foreignTenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $foreignTenant, 'workspace_id' => $foreignWorkspace, 'user_id' => $this->owner->id]);
        $this->postJson('/tenants/'.$foreignTenant.'/workspaces/'.$foreignWorkspace.'/projects/'.$this->project.'/websites', $body)->assertNotFound();
        $this->within(function () use ($site) {
            $this->assertSame('preview', app(Scope::class)->get('ai_websites', $this->w, $site)->status);
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->w)->count());
        });
    }

    public function test_preview_storage_quota_and_tampered_bytes_fail_closed_without_publication(): void
    {
        $site = $this->add([...$this->addData(), 'mode' => 'crawl', 'pages' => 2, 'depth' => 1]);
        $this->crawl($site, $this->receipt());
        $this->within(function () use ($site) {
            $row = app(Scope::class)->get('ai_websites', $this->w, $site);
            $this->assertGreaterThan(10000, $row->preview_bytes);
            config(['source_capacity.project_bytes' => $row->preview_bytes]);
            try {
                app(SourceCapacity::class)->reserve($this->w, $this->project, 1);
                $this->fail('Preview must consume storage quota');
            } catch (HttpException $e) {
                $this->assertSame('source_storage_quota', $e->getMessage());
            }
        });
        foreach (Storage::disk('local')->allFiles('website-previews') as $key) {
            Storage::disk('local')->put($key, 'SIMULATED altered receipt');
        }
        $this->select($site, [hash('sha256', $this->receipt()['pages'][0]['url'])]);
        $this->within(function () use ($site) {
            $this->assertSame('failed', app(Scope::class)->get('ai_websites', $this->w, $site)->status);
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->w)->count());
        });
    }

    public function test_shared_website_text_is_privately_prepared_and_retrieves_a_fact_after_ten_thousand_characters(): void
    {
        $site = $this->add();
        $this->crawl($site, $this->receipt());
        $this->within(function () use ($site) {
            $source = app(Scope::class)->table('ai_sources', $this->w)->where('website_id', $site)->sole();
            $this->assertNotNull($source->detached_at);
            $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997'));
        });
        $this->parse($site);
        $this->within(function () use ($site) {
            $this->assertSame('ready', app(Scope::class)->get('ai_websites', $this->w, $site)->status);
            $hits = app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997');
            $this->assertNotEmpty($hits);
            $this->assertStringContainsString('FINALWEBSITEFACT997', $hits[0]['text']);
            $this->assertGreaterThan(10000, mb_strpos($this->receipt()['pages'][0]['text'], 'FINALWEBSITEFACT997'));
            $this->assertSame('logical_text_segment', $hits[0]['coverage']['page_unit']);
            $this->assertGreaterThan(1, $hits[0]['page']);
            $this->assertSame('https://fixture.example/docs/', $hits[0]['coverage']['website_url']);
            $this->assertFalse($hits[0]['coverage']['website_complete']);
            $this->assertStringContainsString('URL https://fixture.example/docs/', app(Knowledge::class)->providerContext($hits));
            $this->assertSame(0, app(Scope::class)->table('ai_runs', $this->w)->count());
            $this->assertSame(0, app(Scope::class)->table('ai_memories', $this->w)->count());
        });
        Http::assertNothingSent();
    }

    public function test_failed_refresh_preserves_the_last_good_index_and_immutable_fetch_manifest(): void
    {
        $site = $this->add();
        $this->crawl($site, $this->receipt());
        $this->parse($site);
        $before = $this->within(fn () => app(Websites::class)->index($this->w, $this->project)[0]);
        $this->action($site, 'refresh');
        $this->crawl($site, ['status' => 'failed', 'reason' => 'robots_disallowed', 'pages' => []]);
        $this->within(function () use ($before) {
            $after = app(Websites::class)->index($this->w, $this->project)[0];
            $this->assertSame('failed', $after['status']);
            $this->assertSame($before['current_version'], $after['current_version']);
            $this->assertSame($before['last_success'], $after['last_success']);
            $this->assertSame('robots_disallowed', $after['last_error']['reason']);
            $this->assertNotEmpty(app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997'));
        });
    }

    public function test_disable_remove_and_restore_control_live_and_legacy_query_access_without_deleting_evidence(): void
    {
        $site = $this->add();
        $this->crawl($site, $this->receipt());
        $this->parse($site);
        $source = $this->within(fn () => app(Scope::class)->table('ai_sources', $this->w)->where('website_id', $site)->sole());
        $this->action($site, 'disable');
        $this->within(function () use ($source) {
            $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997'));
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->w)->where('kind', 'knowledge')->whereNull('detached_at')->count());
            $this->assertNotNull(app(Scope::class)->get('ai_sources', $this->w, $source->id)->detached_at);
            Storage::disk('local')->assertExists($source->object_key);
        });
        $this->action($site, 'enable');
        $this->action($site, 'remove');
        $this->action($site, 'restore');
        $this->within(function () use ($source) {
            $this->assertNull(app(Scope::class)->get('ai_sources', $this->w, $source->id)->detached_at);
            $this->assertNotEmpty(app(Knowledge::class)->retrieve($this->w, $this->project, $this->conversation, 'FINALWEBSITEFACT997'));
            $this->assertSame(1, app(Scope::class)->table('ai_website_versions', $this->w)->count());
        });
    }

    public function test_duplicate_submission_has_one_durable_operation_and_no_duplicate_crawl(): void
    {
        $data = $this->addData();
        $one = $this->add($data);
        $two = $this->add($data);
        $this->assertSame($one, $two);
        Queue::assertPushed(CrawlWebsite::class, 1);
        $this->within(fn () => $this->assertSame(1, app(Scope::class)->table('ai_websites', $this->w)->count()));
    }

    public function test_normal_member_and_cross_project_actions_cannot_mutate_the_source(): void
    {
        $site = $this->add();
        $row = $this->within(fn () => app(Scope::class)->get('ai_websites', $this->w, $site));
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project.'/websites';
        $this->actingAs($this->member)->postJson($path, $this->addData())->assertForbidden();
        $this->actingAs($this->owner)->postJson(str_replace($this->project, $this->otherProject, $path), ['action' => 'disable', 'request_id' => (string) Str::uuid(), 'website_id' => $site, 'version' => $row->lock_version])->assertNotFound();
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->postJson($path, $this->addData())->assertForbidden();
        Queue::assertPushed(CrawlWebsite::class, 1);
    }

    public function test_disable_before_dispatch_refuses_stale_job_without_http(): void
    {
        $site = $this->add();
        $op = $this->within(fn () => app(Scope::class)->get('ai_websites', $this->w, $site)->operation);
        $this->action($site, 'disable');
        $exchange = $this->mock(WebsiteExchange::class);
        $exchange->shouldNotReceive('crawl');
        (new CrawlWebsite($this->owner->id, $this->tenant, $this->w, $site, $op))->handle(app(TenantContext::class), app(Websites::class), $exchange);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->w)->where('website_id', $site)->count()));
    }
}
