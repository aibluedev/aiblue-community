<?php

namespace Tests\Feature\Connectors;

use App\Contracts\ConnectorPlanAccess;
use App\Infrastructure\AI\GuardedRequest;
use App\Jobs\ParseAISource;
use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Profiles;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Connectors\ConnectorFailure;
use App\Platform\Connectors\Connectors;
use App\Platform\Connectors\ContentPolicy;
use App\Platform\Connectors\Providers;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Synthetic provider transport; real scoped PostgreSQL, encryption, storage and ingestion. */
final class ConnectorsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $member;

    private string $tenant;

    private string $w;

    private string $p;

    private string $other;

    private string $conversation;

    private string $body = 'SIMULATED connector evidence about amber documentation.';

    private string $revision = '1';

    private bool $revoked = false;

    private bool $modelGuardFixture = false;

    private bool $writePermission = false;

    private string $driveMime = 'text/markdown';

    private string $driveName = 'SIMULATED.md';

    private ?int $advertisedBytes = null;

    private ?string $responseMime = null;

    private bool $canDownload = true;

    private bool $revokeAtParserCompletion = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['app.url' => 'https://fixture.example', 'connectors.google_drive.client_id' => 'synthetic-google-client', 'connectors.google_drive.client_secret' => 'SIMULATED-server-secret', 'connectors.github.client_id' => 'synthetic-github-app', 'connectors.github.client_secret' => 'SIMULATED-server-secret', 'connectors.github.app_slug' => 'synthetic-aiblue']);
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->w = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED connector tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED connector workspace']);
        foreach ([$this->owner, $this->member] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $u->id]);
        }
        $this->actingAs($this->owner);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->p = app(Profiles::class)->create($this->w, 'SIMULATED connector project', 'writing');
            $this->other = app(Profiles::class)->create($this->w, 'SIMULATED unrelated project', 'writing');
            app(Participation::class)->grant($this->w, $this->p, $this->member->id, 'member');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->p, 'created_by' => $this->owner->id, 'title' => 'SIMULATED']);
        });
        $this->fakeProvider();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $f): mixed
    {
        // A test process spans requests; reset only the request-scoped transport budget.
        app()->forgetScopedInstances();

        return app(TenantContext::class)->run((int) auth()->id(), $this->tenant, $f);
    }

    private function fakeProvider(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if ($this->modelGuardFixture && $url === 'https://api.openai.com/v1/responses') {
                // The synthetic terminal exercises the real guard. An HTTP fake
                // response here would short-circuit it before it can claim.
                return null;
            }
            if (str_starts_with($url, 'https://oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'SIMULATED-drive-token', 'scope' => Providers::DRIVE_SCOPE, 'expires_in' => 3600]);
            }
            if (str_starts_with($url, 'https://github.com/login/oauth/access_token')) {
                return Http::response(['access_token' => 'ghu_SIMULATED_token_only', 'expires_in' => 28800]);
            }
            if ($this->revoked || ($this->revokeAtParserCompletion && glob(storage_path('app/parser/*.result')))) {
                return Http::response(['error' => 'SIMULATED-do-not-expose'], 401);
            }
            if (str_contains($url, '/drive/v3/files/file_123')) {
                if (str_contains($url, 'alt=media') || str_contains($url, '/export')) {
                    return Http::response($this->body, 200, ['Content-Type' => $this->responseMime ?? $this->driveMime]);
                }

                return Http::response([
                    'id' => 'file_123', 'name' => $this->driveName, 'mimeType' => $this->driveMime,
                    'version' => $this->revision, 'trashed' => false, 'capabilities' => ['canDownload' => $this->canDownload],
                    'size' => (string) ($this->advertisedBytes ?? strlen($this->body)), 'sha256Checksum' => hash('sha256', $this->body),
                ]);
            }
            if (str_contains($url, '/user/installations/7/repositories')) {
                $page = (int) ($request['page'] ?? 1);

                return Http::response(['total_count' => 21, 'repositories' => $page === 2 ? [['id' => 42, 'full_name' => 'fixture/docs']] : []]);
            }
            if (str_contains($url, '/user/installations')) {
                return Http::response(['total_count' => 1, 'installations' => [['id' => 7, 'app_slug' => 'synthetic-aiblue', 'repository_selection' => 'selected', 'suspended_at' => null, 'permissions' => ['contents' => $this->writePermission ? 'write' : 'read', 'metadata' => 'read'], 'account' => ['login' => 'fixture']]]]);
            }
            $sha = hash('sha1', 'blob '.strlen($this->body)."\0".$this->body);
            if (str_contains($url, '/repos/fixture/docs/commits/main')) {
                return Http::response(['sha' => str_repeat('c', 40)]);
            }
            if (str_contains($url, '/repos/fixture/docs/git/trees/')) {
                return Http::response(['truncated' => false, 'tree' => [['path' => 'README.md', 'type' => 'blob', 'mode' => '100644', 'size' => strlen($this->body), 'sha' => $sha], ['path' => 'linked.md', 'type' => 'blob', 'mode' => '120000', 'size' => 5, 'sha' => str_repeat('b', 40)], ['path' => '.env', 'type' => 'blob', 'mode' => '100644', 'size' => 5, 'sha' => str_repeat('b', 40)]]]);
            }
            if (str_contains($url, '/repos/fixture/docs/git/blobs/'.$sha)) {
                return Http::response(['encoding' => 'base64', 'content' => base64_encode($this->body)]);
            }
            if (str_ends_with($url, '/repos/fixture/docs')) {
                return Http::response(['default_branch' => 'main']);
            }
            throw new \RuntimeException('Unexpected synthetic provider path');
        });
    }

    private function account(string $provider = 'google_drive'): string
    {
        return $this->within(function () use ($provider) {
            $url = app(Connectors::class)->begin($this->w, $this->p, $provider, 'SIMULATED-session');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->assertSame('S256', $query['code_challenge_method']);
            $r = app(Connectors::class)->complete($this->w, $this->p, $provider, 'SIMULATED-session', ['state' => $query['state'], 'code' => 'SIMULATED-code', 'picked_file_ids' => 'file_123']);
            $this->assertArrayNotHasKey('error', $r);

            return $r['account_id'];
        });
    }

    private function import(string $account, array $selection = ['id' => 'file_123']): array
    {
        return $this->within(fn () => app(Connectors::class)->import($this->w, $this->p, $account, $selection, true));
    }

    private function ready(string $source): void
    {
        $this->within(function () use ($source) {
            app(Scope::class)->table('ai_sources', $this->w)->where('id', $source)->update(['status' => 'ready']);
            app(Scope::class)->insert('ai_chunks', $this->w, ['project_id' => $this->p, 'source_id' => $source, 'page' => 1, 'position' => 0, 'content' => $this->body, 'checksum' => hash('sha256', $this->body)]);
        });
    }

    public function test_drive_selected_import_is_community_encrypted_idempotent_and_attributed(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        $this->assertSame(['source_id' => $source, 'duplicate' => true], $this->import($a));
        $this->within(function () use ($a, $source) {
            $row = app(Scope::class)->get('connector_accounts', $this->w, $a);
            $this->assertStringNotContainsString('SIMULATED-drive-token', $row->credentials);
            $this->assertSame('SIMULATED-drive-token', Scope::decode(Crypt::decryptString($row->credentials))['access_token']);
            $listing = Scope::json(app(Connectors::class)->listing($this->w, $this->p));
            $this->assertStringNotContainsString('access_token', $listing);
            $this->assertStringNotContainsString('SIMULATED-drive-token', $listing);
            $this->assertSame('knowledge', app(Scope::class)->get('ai_sources', $this->w, $source)->kind);
        });
        $this->ready($source);
        $this->within(function () {
            $hits = app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber');
            $this->assertCount(1, $hits);
            $this->assertSame('google_drive', $hits[0]['coverage']['connector']['provider']);
            $this->assertTrue($hits[0]['coverage']['connector']['untrusted_evidence']);
            $this->assertStringContainsString('https://drive.google.com/file/d/file_123/view', app(Knowledge::class)->providerContext($hits));
        });
        Queue::assertPushed(ParseAISource::class, 1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/files?'));
    }

    public function test_operator_can_delegate_connected_drive_to_premium_and_live_revocation_blocks_known_sources(): void
    {
        $source = $this->import($this->account())['source_id'];
        $this->ready($source);
        $premium = (string) Str::uuid();
        $active = null;
        $plans = \Mockery::mock(ConnectorPlanAccess::class);
        $plans->shouldReceive('plans')->with($this->w)->andReturn([$premium => 'Premium']);
        $plans->shouldReceive('activePlan')->with($this->owner->id, $this->w)->andReturn($premium);
        $plans->shouldReceive('activePlan')->with($this->member->id, $this->w)->andReturnUsing(function () use (&$active) {
            return $active;
        });
        $this->app->instance(ConnectorPlanAccess::class, $plans);
        $this->owner->forceFill(['is_operator' => true, 'two_factor_confirmed_at' => now()])->save();
        $connectors = "/tenants/{$this->tenant}/workspaces/{$this->w}/projects/{$this->p}/connectors";
        $policy = ['scope' => 'project', 'tool' => 'google_drive', 'plans' => [$premium]];

        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->postJson($connectors.'/customer-tool-plans', $policy)->assertOk();
        $this->postJson($connectors.'/customer-tool-plans', [...$policy, 'tool' => 'official.billing', 'scope' => 'workspace'])->assertNotFound();
        $this->get($connectors)->assertOk()->assertInertia(fn ($page) => $page
            ->component('connectors/index')
            ->where('customerToolPlans.project.tools.0.selected', [$premium]));

        $this->actingAs($this->member);
        $conversation = $this->within(fn () => app(Scope::class)->insert('ai_conversations', $this->w, [
            'project_id' => $this->p, 'created_by' => $this->member->id, 'title' => 'SIMULATED viewer conversation',
        ]));
        $this->postJson($connectors.'/customer-tool-plans', $policy)->assertForbidden();
        $this->get($connectors)->assertOk()->assertInertia(fn ($page) => $page
            ->where('catalog.0.plan_allowed', false)->where('accounts', [])->where('customerToolPlans', null));
        $this->within(fn () => $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->p, $conversation, 'amber')));

        $active = $premium;
        $this->get($connectors)->assertOk()->assertInertia(fn ($page) => $page
            ->where('catalog.0.plan_allowed', true)->has('accounts', 1));
        $this->within(fn () => $this->assertSame([$source], array_column(app(Knowledge::class)->retrieve($this->w, $this->p, $conversation, 'amber'), 'source_version')));

        $active = null;
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('customer_tool_plan_required');
        $this->within(fn () => app(Knowledge::class)->source($this->w, $this->p, $source, null));
    }

    public function test_explicit_knowledge_selection_limits_retrieval_and_refuses_unavailable_versions(): void
    {
        $account = $this->account();
        $drive = $this->import($account)['source_id'];
        [$projectFile, $neighborFile] = $this->within(fn () => [
            app(Knowledge::class)->store($this->w, $this->p, 'project-file.txt', 'txt', $this->body, 'knowledge', null),
            app(Knowledge::class)->store($this->w, $this->other, 'neighbor-file.txt', 'txt', $this->body, 'knowledge', null),
        ]);
        $this->ready($drive);
        $this->ready($projectFile);

        $this->getJson('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/composer-sources')
            ->assertOk()->assertJsonCount(2)
            ->assertJsonFragment(['id' => $drive, 'origin' => 'google_drive'])
            ->assertJsonFragment(['id' => $projectFile, 'origin' => 'project'])
            ->assertJsonMissing(['id' => $neighborFile]);

        $this->within(function () use ($drive, $projectFile) {
            $knowledge = app(Knowledge::class);
            $this->assertEqualsCanonicalizing([$drive, $projectFile], array_column($knowledge->retrieve($this->w, $this->p, $this->conversation, 'amber'), 'source_version'));
            $this->assertSame([$projectFile], array_column($knowledge->retrieve($this->w, $this->p, $this->conversation, 'amber', sourceVersions: [$projectFile]), 'source_version'));
            $this->assertSame([$drive], array_column($knowledge->retrieve($this->w, $this->p, $this->conversation, 'amber', sourceVersions: [$drive]), 'source_version'));
            $this->assertSame([], $knowledge->retrieve($this->w, $this->p, $this->conversation, 'amber', sourceVersions: []));
        });

        $this->assertHttpStatus(404, fn () => $this->within(fn () => app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber', sourceVersions: [$drive, $neighborFile])));
        $this->revoked = true;
        $this->assertHttpStatus(403, fn () => $this->within(fn () => app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber', sourceVersions: [$drive])));
    }

    public function test_selected_drive_revocation_before_worker_or_terminal_transport_emits_no_citation(): void
    {
        $source = $this->import($this->account())['source_id'];
        $this->ready($source);
        Http::swap(new class extends Factory
        {
            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->setHandler(static fn () => throw new \LogicException('No network transport in the Sources fixture'));
            }
        });
        Http::preventStrayRequests();
        Http::allowStrayRequests(['https://api.openai.com/v1/responses']);
        $this->fakeProvider();

        $this->owner->forceFill(['is_operator' => true, 'two_factor_confirmed_at' => now()])->save();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->within(function () {
            app(Credentials::class)->write($this->w, 'synthetic-sources-credential', [['id' => 'synthetic-sources-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 100]], true);
            app(Scope::class)->table('ai_credentials', $this->w)->update(['verified_at' => now()]);
        });
        $path = "/tenants/{$this->tenant}/workspaces/{$this->w}/projects/{$this->p}/runs";
        $payload = ['conversation_id' => $this->conversation, 'input' => 'What is amber?', 'model' => 'synthetic-sources-model', 'web_search' => false, 'knowledge_source_versions' => [$source]];

        foreach ([false, true] as $revokeAtTerminal) {
            config(['ai.serialized_request_guard' => $revokeAtTerminal]);
            $this->revoked = false;
            $response = $this->postJson($path, $payload, ['Idempotency-Key' => (string) Str::uuid()]);
            $this->assertSame(202, $response->status(), (string) $response->json('message'));
            $id = $response->json('id');
            $this->within(function () use ($id, $source) {
                $run = app(Scope::class)->get('ai_runs', $this->w, $id);
                $snapshot = Scope::decode(Crypt::decryptString($run->snapshot));
                $this->assertSame([$source], array_column($snapshot['evidence'], 'source_version'));
            });

            $transportCalls = 0;
            if ($revokeAtTerminal) {
                $revoke = function () {
                    $this->revoked = true;
                    $this->modelGuardFixture = true;
                };
                $transport = function () use (&$transportCalls) {
                    $transportCalls++;
                    throw new \LogicException('Synthetic model transport must not be reached');
                };
                app()->instance(GuardedRequest::class, new class($revoke, $transport) extends GuardedRequest
                {
                    public function __construct(private Closure $revoke, private Closure $transport) {}

                    public function terminal(): callable
                    {
                        ($this->revoke)();

                        return $this->transport;
                    }
                });
            } else {
                $this->revoked = true;
            }

            app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
            $this->assertSame(0, $transportCalls);
            $this->within(function () use ($id, $revokeAtTerminal) {
                $scope = app(Scope::class);
                $run = $scope->get('ai_runs', $this->w, $id);
                $this->assertSame('failed', $run->state);
                $this->assertFalse($scope->table('ai_events', $this->w)->where('run_id', $id)->whereIn('type', ['citation.added', 'context.supplied', 'runtime.http.attested'])->exists());
                $this->assertSame([], $scope->table('ai_usage', $this->w)->where('run_id', $id)->pluck('basis')->all());
                $this->assertFalse($scope->table('ai_holds', $this->w)->where('run_id', $id)->where('state', 'held')->where('units', '>', 0)->exists());
                if ($revokeAtTerminal) {
                    $this->assertSame('not_dispatched', $scope->table('ai_attempts', $this->w)->where('run_id', $id)->value('state'));
                }
            });
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/responses'));
        // Explicitly selecting a revoked revision fails even with no lexical hits.
        $this->postJson($path, [...$payload, 'input' => 'Unmatched'], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_drive_documents_use_real_workers_and_remain_attributed_to_the_captured_revision(): void
    {
        $fixtures = $this->driveFixtureDirectory();
        $account = $this->account();
        foreach ([
            ['native.pdf', 'application/pdf', 'zirconium', 'ready', false, 0],
            ['scanned.pdf', 'application/pdf', 'sapphire', 'partial', true, 1],
            ['example.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'emerald', 'ready', false, 0],
            ['legacy.doc', 'application/msword', 'garnet', 'ready', false, 0],
            ['native.txt', 'application/vnd.google-apps.document', 'citrine', 'ready', false, 0],
            ['native.md', 'text/markdown', 'topaz', 'ready', false, 0],
        ] as $index => [$file, $mime, $query, $status, $ocr, $unread]) {
            $this->driveName = 'SIMULATED-'.$file;
            $this->driveMime = $mime;
            $this->revision = (string) ($index + 2);
            $this->body = file_get_contents($fixtures.'/'.$file);

            $this->assertHttpStatus(422, fn () => $this->within(fn () => app(Connectors::class)->import($this->w, $this->p, $account, ['id' => 'file_123'], false)));
            app()->forgetScopedInstances();
            $endpoint = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/connectors/accounts/'.$account;
            $source = $this->withSession(['auth.password_confirmed_at' => time()])
                ->postJson($endpoint, ['action' => 'import', 'id' => 'file_123', 'publish' => true])->assertOk()->json('source_id');
            $this->assertSame(['source_id' => $source, 'duplicate' => true], $this->import($account));
            if (isset(ContentPolicy::DRIVE_DOCUMENTS[$mime])) {
                $this->assertHttpStatus(422, fn () => $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $source, null)));
            }
            $this->parseSource($source);

            $this->within(function () use ($source, $query, $status, $ocr, $unread, $mime) {
                $row = app(Scope::class)->get('ai_sources', $this->w, $source);
                $coverage = Scope::decode($row->coverage);
                $this->assertSame($status, $row->status, Scope::json($coverage));
                $this->assertSame($ocr, $coverage['ocr']);
                $this->assertCount($unread, $coverage['missing_text_pages']);
                $hits = app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, $query);
                $this->assertSame([$source], array_values(array_unique(array_column($hits, 'source_version'))));
                $this->assertStringContainsStringIgnoringCase($query, $hits[0]['text']);
                $this->assertSame($this->revision, $hits[0]['coverage']['connector']['revision']);
                if (isset(ContentPolicy::DRIVE_DOCUMENTS[$mime])) {
                    $this->assertSame('file_123', $hits[0]['coverage']['connector']['file_id']);
                }
                $this->assertStringContainsString('https://drive.google.com/file/d/file_123/view', app(Knowledge::class)->providerContext($hits));
                $this->assertSame($this->body, app(Knowledge::class)->download($this->w, $this->p, $source, null)['bytes']);
            });
            if (isset(ContentPolicy::DRIVE_DOCUMENTS[$mime])) {
                $this->revoked = true;
                $this->assertHttpStatus(403, fn () => $this->within(fn () => app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, $query)));
                $this->assertHttpStatus(403, fn () => $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $source, null)));
                $this->revoked = false;
            }
            if ($index === 0) {
                $this->revision = '100';
                $this->assertHttpStatus(403, fn () => $this->within(fn () => app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, $query)));
                $this->assertNotSame($source, $this->import($account)['source_id']);
            }
        }
        Http::assertSent(fn ($r) => str_contains($r->url(), '/files/file_123/export?mimeType=text%2Fplain'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/files?'));
    }

    public function test_drive_document_rejects_permission_size_mime_and_signature_before_queuing(): void
    {
        $account = $this->account();
        $this->driveMime = 'application/pdf';
        $this->body = '%PDF-1.4';
        $this->advertisedBytes = 50 * 1024 * 1024 + 1;
        $this->assertDriveImportFailure($account, 'connector_content_limit');
        $this->advertisedBytes = null;
        $this->canDownload = false;
        $this->assertDriveImportFailure($account, 'connector_authorization_required');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'alt=media'));

        $this->canDownload = true;
        $this->responseMime = 'text/html';
        $this->assertDriveImportFailure($account, 'connector_content_unsupported');
        $this->responseMime = null;
        $this->advertisedBytes = 4;
        $this->assertDriveImportFailure($account, 'connector_content_limit');
        $this->advertisedBytes = null;
        $this->body = 'incorrect signature';
        $this->assertDriveImportFailure($account, 'connector_content_unsupported');
        Queue::assertNothingPushed();
    }

    public function test_drive_parser_refuses_to_index_revoked_empty_or_unsafe_documents(): void
    {
        $fixtures = $this->driveFixtureDirectory();
        $account = $this->account();
        foreach ([
            ['application/pdf', 'pdf', file_get_contents($fixtures.'/native.pdf'), 'failed', true],
            ['application/pdf', 'pdf', file_get_contents($fixtures.'/blank.pdf'), 'failed', false],
            ['application/pdf', 'pdf', "%PDF-1.4\ninvalid PDF structure", 'unsupported', false],
            ['application/msword', 'doc', file_get_contents($fixtures.'/encrypted.doc'), 'unsupported', false],
        ] as $index => [$mime, $extension, $body, $visibleStatus, $revoke]) {
            $this->driveMime = $mime;
            $this->driveName = 'SIMULATED.'.$extension;
            $this->revision = (string) ($index + 2);
            $this->body = $body;
            $source = $this->import($account)['source_id'];
            $this->revokeAtParserCompletion = $revoke;
            $this->parseSource($source);
            $this->revokeAtParserCompletion = false;
            $this->within(function () use ($source, $visibleStatus, $revoke) {
                $scope = app(Scope::class);
                $row = $scope->get('ai_sources', $this->w, $source);
                $this->assertSame('failed', $row->status);
                if ($revoke) {
                    $this->assertSame('connector_authorization_required', Scope::decode($row->coverage)['reason']);
                }
                $this->assertFalse($scope->table('ai_chunks', $this->w)->where('source_id', $source)->exists());
                $listing = app(Connectors::class)->listing($this->w, $this->p);
                $this->assertSame($visibleStatus, $listing['accounts'][0]['items'][0]['status']);
            });
            $this->assertHttpStatus(422, fn () => $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $source, null)));
        }
    }

    private function driveFixtureDirectory(): string
    {
        $root = getenv('CONNECTORS_BINARY_FIXTURES');
        if ($root === false) {
            $this->markTestSkipped('Requires the isolated PDF and Word workers and original Drive document fixtures.');
        }
        $this->assertFileExists(storage_path('app/parser/document-heartbeat'));
        $this->assertFileExists(storage_path('app/parser-word/word-heartbeat'));

        return $root;
    }

    private function parseSource(string $source): void
    {
        app()->forgetScopedInstances();
        (new ParseAISource($this->owner->id, $this->tenant, $this->w, $source))->handle(app(TenantContext::class), app(Scope::class));
    }

    private function assertHttpStatus(int $status, Closure $action): void
    {
        try {
            $action();
            $this->fail('An HTTP rejection was expected.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    private function assertDriveImportFailure(string $account, string $reason): void
    {
        try {
            $this->import($account);
            $this->fail('The provider response should have been rejected.');
        } catch (ConnectorFailure $e) {
            $this->assertSame($reason, $e->getMessage());
        }
    }

    public function test_explicit_refresh_creates_new_version_and_disconnect_blocks_indexed_copies(): void
    {
        $a = $this->account();
        $old = $this->import($a)['source_id'];
        $this->ready($old);
        $this->body .= ' Refreshed amber.';
        $this->revision = '2';
        $new = $this->import($a)['source_id'];
        $this->assertNotSame($old, $new);
        $this->ready($new);
        $this->within(function () use ($a, $new) {
            $hits = app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber');
            $this->assertSame([$new], array_column($hits, 'source_version'));
            app(Connectors::class)->disconnect($this->w, $this->p, $a);
            $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber'));
        });
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $new, null));
    }

    public function test_provider_revocation_blocks_retrieval_and_queued_parser_before_byte_read(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        $this->ready($source);
        $this->revoked = true;
        try {
            $this->within(fn () => app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber'));
            $this->fail('Revoked provider copy was retrieved');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Knowledge::class)->preparationBytes($this->w, $source));
    }

    public function test_github_app_pagination_selected_repository_and_read_only_blob_import(): void
    {
        $a = $this->account('github');
        $this->within(function () use ($a) {
            $page = app(Connectors::class)->browse($this->w, $this->p, $a, ['kind' => 'repositories', 'installation' => '7', 'page' => 1]);
            $this->assertSame(2, $page['next_page']);
            app(Connectors::class)->selectRepository($this->w, $this->p, $a, '7', '42');
            $files = app(Connectors::class)->browse($this->w, $this->p, $a, ['kind' => 'files', 'repository' => '42']);
            $this->assertSame(['README.md'], array_column($files['items'], 'path'));
        });
        $endpoint = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/connectors/accounts/'.$a;
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson($endpoint, ['action' => 'import', 'repository' => '43', 'path' => 'README.md', 'publish' => true])
            ->assertStatus(422)->assertJsonPath('message', 'connector_selection_invalid');
        $source = $this->postJson($endpoint, ['action' => 'import', 'repository' => '42', 'path' => 'README.md', 'publish' => true])
            ->assertOk()->json('source_id');
        if (getenv('CONNECTORS_BINARY_FIXTURES') !== false) {
            $this->parseSource($source);
        } else {
            $this->ready($source);
        }
        $this->within(function () use ($source) {
            $s = app(Knowledge::class)->source($this->w, $this->p, $source, null);
            $this->assertContains(['id' => $source, 'name' => $s->name, 'origin' => 'github'], app(Knowledge::class)->composerSources($this->w, $this->p));
            $this->assertStringContainsString('/blob/'.str_repeat('c', 40).'/README.md', $s->coverage);
            $hits = app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber', sourceVersions: [$source]);
            $this->assertSame([$source], array_column($hits, 'source_version'));
        });
        $this->revoked = true;
        $this->assertHttpStatus(403, fn () => $this->within(fn () => app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber')));
        $this->revoked = false;
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && ! str_contains($r->url(), '/login/oauth/access_token'));
        $this->writePermission = true;
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $source, null));
    }

    public function test_member_and_wrong_project_cannot_connect_or_import(): void
    {
        $a = $this->account();
        $this->actingAs($this->member);
        try {
            $this->import($a);
            $this->fail('Member imported');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->actingAs($this->owner);
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Connectors::class)->import($this->w, $this->other, $a, ['id' => 'file_123'], true));
    }

    public function test_callback_is_session_bound_single_use_and_failed_exchange_consumes_state(): void
    {
        $url = $this->within(fn () => app(Connectors::class)->begin($this->w, $this->p, 'google_drive', 'session-one'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        try {
            $this->within(fn () => app(Connectors::class)->complete($this->w, $this->p, 'google_drive', 'wrong-session', ['state' => $q['state'], 'code' => 'x']));
            $this->fail('Wrong session accepted');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $r = $this->within(fn () => app(Connectors::class)->complete($this->w, $this->p, 'google_drive', 'session-one', ['state' => $q['state'], 'error' => 'access_denied']));
        $this->assertSame('connector_authorization_required', $r['error']);
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Connectors::class)->complete($this->w, $this->p, 'google_drive', 'session-one', ['state' => $q['state'], 'code' => 'x']));
    }

    public function test_drive_callback_keeps_the_ten_minute_window_with_a_non_utc_application_timezone(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('America/Sao_Paulo');

        try {
            $this->within(function () {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                $connectors = app(Connectors::class);
                $startedAt = time();
                $url = $connectors->begin($this->w, $this->p, 'google_drive', 'session-one');
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $expiry = app(Scope::class)->table('connector_oauth_states', $this->w)
                    ->where('state_hash', hash('sha256', $query['state']))->value('expires_at');
                $this->assertGreaterThanOrEqual($startedAt + 600, strtotime($expiry));
                $this->assertLessThanOrEqual(time() + 600, strtotime($expiry));

                $result = $connectors->complete($this->w, $this->p, 'google_drive', 'session-one', [
                    'state' => $query['state'],
                    'code' => 'SIMULATED-code',
                    'picked_file_ids' => 'file_123',
                ]);

                $this->assertArrayHasKey('account_id', $result);
            });
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function test_expiry_and_lost_publishing_delegate_block_existing_sources_and_restore_reader_identity(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        DB::connection('migrator')->table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->owner->id)->update(['role' => 'member']);
        DB::connection('migrator')->table('project_participants')->where('project_id', $this->p)->where('user_id', $this->owner->id)->update(['role' => 'member']);
        $this->actingAs($this->member);
        $this->within(function () {
            $before = DB::selectOne("SELECT current_setting('platform.user_id') AS id")->id;
            $this->assertFalse((bool) DB::selectOne('SELECT public.platform_connector_delegate(?::uuid,?::uuid,?::uuid,?::bigint) AS allowed', [$this->tenant, $this->w, $this->p, $this->owner->id])->allowed);
            $this->assertSame($before, DB::selectOne("SELECT current_setting('platform.user_id') AS id")->id);
        });
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $source, null));
    }

    public function test_cross_tenant_rls_and_missing_context_fail_closed(): void
    {
        $a = $this->account();
        $tenant = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $tenant, 'name' => 'SIMULATED isolation']);
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        app(TenantContext::class)->run($this->owner->id, $tenant, function () use ($a) {
            $this->assertFalse(DB::table('connector_accounts')->where('id', $a)->exists());
            $this->assertFalse(DB::table('connector_items')->exists());
        });
        $this->expectException(HttpException::class);
        app(Scope::class)->get('connector_accounts', $this->w, $a);
    }

    public function test_expired_token_blocks_existing_copy_without_refresh_or_provider_retry(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        $this->within(fn () => app(Scope::class)->table('connector_accounts', $this->w)->where('id', $a)->update(['credentials' => Crypt::encryptString(Scope::json(['access_token' => 'SIMULATED-expired', 'expires_at' => time() - 1]))]));
        $before = count(Http::recorded());
        try {
            $this->within(fn () => app(Knowledge::class)->download($this->w, $this->p, $source, null));
            $this->fail('Expired token read');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($before, count(Http::recorded()));
    }

    public function test_parallel_duplicate_imports_share_one_durable_source(): void
    {
        $a = $this->account();
        $command = [PHP_BINARY, base_path('scripts/fixtures/connector-concurrent-import.php'), (string) $this->owner->id, $this->tenant, $this->w, $this->p, $a];
        $env = ['APP_ENV' => 'testing', 'DB_DATABASE' => 'aiblue_platform_test', 'DB_CONNECTION' => 'pgsql'];
        $one = new Process($command, base_path(), $env, timeout: 30);
        $two = new Process($command, base_path(), $env, timeout: 30);
        $one->start();
        $two->start();
        $one->wait();
        $two->wait();
        $this->assertSame(0, $one->getExitCode(), $one->getErrorOutput().$one->getOutput());
        $this->assertSame(0, $two->getExitCode(), $two->getErrorOutput().$two->getOutput());
        $this->assertSame($one->getOutput(), $two->getOutput());
        $this->within(function () {
            $this->assertSame(1, app(Scope::class)->table('connector_items', $this->w)->count());
            $this->assertSame(1, app(Scope::class)->table('ai_sources', $this->w)->whereNotNull('connector_item_id')->count());
        });
    }

    public function test_failed_refresh_preserves_current_source_and_reauthorization_never_republishes_it(): void
    {
        $a = $this->account();
        $old = $this->import($a)['source_id'];
        $this->ready($old);
        $this->body = 'api_key=SIMULATED123456789';
        try {
            $this->import($a);
            $this->fail('Secret imported');
        } catch (ConnectorFailure $e) {
            $this->assertSame('connector_content_excluded', $e->getMessage());
        }
        $this->body = 'SIMULATED connector evidence about amber documentation.';
        $this->within(fn () => $this->assertSame($old, app(Knowledge::class)->source($this->w, $this->p, $old, null)->id));
        $this->assertSame($a, $this->account());
        $this->within(fn () => $this->assertSame([], app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber')));
        $new = $this->import($a)['source_id'];
        $this->assertNotSame($old, $new);
    }

    public function test_expired_callback_state_and_cross_provider_state_are_rejected_without_transport(): void
    {
        $url = $this->within(fn () => app(Connectors::class)->begin($this->w, $this->p, 'google_drive', 'session-one'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->within(fn () => app(Scope::class)->table('connector_oauth_states', $this->w)->where('state_hash', hash('sha256', $query['state']))->update(['expires_at' => now()->subMinute()]));
        $before = count(Http::recorded());
        foreach (['google_drive', 'github'] as $provider) {
            try {
                $this->within(fn () => app(Connectors::class)->complete($this->w, $this->p, $provider, 'session-one', ['state' => $query['state'], 'code' => 'SIMULATED']));
                $this->fail('Expired/wrong-provider state accepted');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertSame($before, count(Http::recorded()));
    }

    public function test_catalog_http_response_excludes_credentials_and_mutation_requires_live_management(): void
    {
        $a = $this->account();
        $base = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/connectors';
        $this->get($base)->assertOk()->assertDontSee('SIMULATED-drive-token')->assertDontSee('SIMULATED-server-secret');
        $this->actingAs($this->member);
        $this->withSession(['auth.password_confirmed_at' => time()])->postJson($base.'/accounts/'.$a, ['action' => 'disconnect'])->assertForbidden();
        $this->actingAs($this->owner);
        $this->withSession(['auth.password_confirmed_at' => time()])->postJson($base.'/oauth/notion')->assertNotFound();
    }

    public function test_chunk_deduplication_still_rechecks_live_provider_grants_at_every_boundary(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        $evidence = array_fill(0, 64, ['source_version' => $source]);
        $before = count(Http::recorded());
        $this->within(fn () => app(Knowledge::class)->authorizeEvidence($this->w, $this->p, $this->conversation, $evidence));
        $this->assertSame(1, count(Http::recorded()) - $before);
        $this->revoked = true;
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Knowledge::class)->authorizeEvidence($this->w, $this->p, $this->conversation, $evidence));
    }

    public function test_queued_parser_stops_after_provider_revocation_before_extracting_bytes(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        $this->revoked = true;
        $job = new ParseAISource($this->owner->id, $this->tenant, $this->w, $source);
        $job->handle(app(TenantContext::class), app(Scope::class));
        $this->within(fn () => $this->assertSame('failed', app(Scope::class)->get('ai_sources', $this->w, $source)->status));
        $this->assertSame([], glob(storage_path('app/parser/*.bin')) ?: []);
    }

    public function test_mixed_sources_and_conflicting_duplicate_integrity_are_never_hidden_by_deduplication(): void
    {
        $a = $this->account();
        $source = $this->import($a)['source_id'];
        $this->ready($source);
        $local = $this->within(fn () => app(Knowledge::class)->store($this->w, $this->p, 'SIMULATED-local.md', 'md', $this->body, 'knowledge', null));
        $this->ready($local);
        $this->within(function () {
            $hits = app(Knowledge::class)->retrieve($this->w, $this->p, $this->conversation, 'amber');
            $this->assertCount(2, $hits);
            app(Knowledge::class)->authorizeEvidence($this->w, $this->p, $this->conversation, $hits);
            $bad = [...$hits, $hits[0]];
            $bad[2]['chunk_sha256'] = str_repeat('0', 64);
            try {
                app(Knowledge::class)->authorizeEvidence($this->w, $this->p, $this->conversation, $bad);
                $this->fail('Conflicting duplicate passed');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $bad[2] = ['source_version' => null];
            try {
                app(Knowledge::class)->authorizeEvidence($this->w, $this->p, $this->conversation, $bad);
                $this->fail('Malformed duplicate passed');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        });
    }

    public function test_delegate_sql_exception_restores_same_connection_identity_and_keeps_project_denial(): void
    {
        // Only a disposable test database may receive this injected resolver.
        $this->assertSame('aiblue_platform_test', config('database.connections.migrator.database'));
        $this->actingAs($this->member);
        $migrator = DB::connection('migrator');
        $original = $migrator->selectOne("SELECT pg_get_functiondef(oid) AS definition,prosrc AS body FROM pg_proc WHERE oid='public.platform_project_role(uuid,uuid,uuid)'::regprocedure");
        $body = rtrim(trim($original->body), ';');
        $owner = $this->owner->id;
        $injected = "CREATE OR REPLACE FUNCTION public.platform_project_role(t uuid,w uuid,p uuid) RETURNS text LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog AS \$fixture\$ BEGIN IF current_setting('platform.user_id',true)='{$owner}' THEN RAISE EXCEPTION 'SIMULATED delegate resolver failure'; END IF; RETURN ({$body}); END; \$fixture\$;";
        $migrator->unprepared($injected);
        try {
            $this->within(function () {
                $pdo = DB::connection()->getPdo();
                $before = DB::selectOne("SELECT current_setting('platform.user_id') AS actor,current_setting('platform.tenant_id') AS tenant");
                $this->assertFalse(DB::table('ai_projects')->where('id', $this->other)->exists());
                try {
                    DB::transaction(fn () => DB::selectOne('SELECT public.platform_connector_delegate(?::uuid,?::uuid,?::uuid,?::bigint) AS allowed', [$this->tenant, $this->w, $this->p, $this->owner->id]));
                    $this->fail('Injected exception did not occur after identity switch');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('SIMULATED delegate resolver failure', $e->getMessage());
                }
                $after = DB::selectOne("SELECT current_setting('platform.user_id') AS actor,current_setting('platform.tenant_id') AS tenant");
                $this->assertSame($pdo, DB::connection()->getPdo());
                $this->assertSame((string) $this->member->id, $after->actor);
                $this->assertSame($before->actor, $after->actor);
                $this->assertSame($before->tenant, $after->tenant);
                $this->assertSame($this->tenant, $after->tenant);
                $this->assertFalse(DB::table('ai_projects')->where('id', $this->other)->exists());
                $this->assertSame($this->member->id, app(TenantContext::class)->userId());
            });
        } finally {
            $migrator->unprepared($original->definition);
        }
    }

    public function test_operator_setup_exposes_exact_callbacks_without_client_secrets_and_denies_members(): void
    {
        $this->within(function () {
            $setup = app(Connectors::class)->setup($this->w, $this->p);
            $this->assertCount(2, $setup);
            foreach ($setup as $entry) {
                $this->assertSame('https://fixture.example/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/connectors/oauth/'.$entry['provider'].'/callback', $entry['callback']);
                $this->assertTrue($entry['configured']);
                $this->assertSame(['provider', 'configured', 'callback'], array_keys($entry));
            }
            $this->assertStringNotContainsString('SIMULATED-server-secret', Scope::json($setup));
            $this->assertStringNotContainsString('client_secret', Scope::json($setup));
        });
        $this->actingAs($this->member);
        $this->expectException(HttpException::class);
        $this->within(fn () => app(Connectors::class)->setup($this->w, $this->p));
    }

    public function test_expiration_policy_reports_the_real_current_caps_and_never_keeps_refresh_tokens(): void
    {
        $this->within(function () {
            $google = app(Providers::class)->exchange('google_drive', 'https://fixture.example/callback', 'SIMULATED', 'SIMULATED');
            $github = app(Providers::class)->exchange('github', 'https://fixture.example/callback', 'SIMULATED', 'SIMULATED');
            $this->assertEqualsWithDelta(time() + 3600, $google['expires_at'], 2);
            $this->assertEqualsWithDelta(time() + 28800, $github['expires_at'], 2);
            $this->assertSame(['access_token', 'expires_at'], array_keys($google));
            $this->assertSame(['access_token', 'expires_at'], array_keys($github));
        });
    }

    public function test_unsupported_callback_origin_keeps_setup_readable_but_disables_connect_actions(): void
    {
        config(['app.url' => 'http://127.0.0.1:8097']);
        $this->within(function () {
            $setup = app(Connectors::class)->setup($this->w, $this->p);
            $this->assertNull($setup[0]['callback']);
            $this->assertNull($setup[1]['callback']);
            $catalog = app(Connectors::class)->listing($this->w, $this->p)['catalog'];
            $this->assertFalse($catalog[0]['configured']);
            $this->assertFalse($catalog[1]['configured']);
        });
    }

    public function test_rate_buckets_keep_normal_read_actions_separate_from_oauth_callbacks(): void
    {
        $base = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/connectors';
        for ($i = 0; $i < 12; $i++) {
            $this->get($base)->assertOk();
        }
        $this->withSession(['auth.password_confirmed_at' => time()])->postJson($base.'/oauth/google_drive')->assertOk();
        $this->get($base.'/oauth/google_drive/callback?'.http_build_query(['state' => Str::random(64), 'code' => 'SIMULATED']))->assertForbidden();
    }

    public function test_root_directory_browse_accepts_empty_form_path_but_rejects_traversal(): void
    {
        $a = $this->account('github');
        $this->within(fn () => app(Connectors::class)->selectRepository($this->w, $this->p, $a, '7', '42'));
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->p.'/connectors/accounts/'.$a;
        $this->withSession(['auth.password_confirmed_at' => time()])->postJson($path, ['action' => 'browse', 'kind' => 'installations', 'path' => ''])->assertOk();
        $this->postJson($path, ['action' => 'browse', 'kind' => 'files', 'repository' => '42', 'path' => ''])->assertOk()->assertJsonPath('items.0.path', 'README.md');
        $this->postJson($path, ['action' => 'browse', 'kind' => 'files', 'repository' => '42', 'path' => '../README.md'])->assertUnprocessable();
    }

    public function test_content_policy_excludes_secrets_binaries_traversal_and_oversized_content(): void
    {
        foreach ([['name', '.env'], ['path', '../README.md'], ['path', 'id_rsa.txt'], ['path', 'archive.zip'], ['bytes', "binary\0data"], ['bytes', 'api_key=SIMULATED123456789'], ['bytes', str_repeat('x', 1048577)]] as [$method, $value]) {
            try {
                ContentPolicy::$method($value);
                $this->fail('Excluded content admitted');
            } catch (ConnectorFailure $e) {
                $this->assertStringStartsWith('connector_', $e->getMessage());
            }
        }
    }
}
