<?php

namespace Tests\Feature\Platform;

use App\Contracts\NativeChatWorkspace;
use App\Jobs\ParseAISource;
use App\Models\User;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Scope;
use App\Platform\Documents\Library;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Real scoped database/storage and HTTP actions. Seeded assistant text is explicitly a fixture, not live AI. */
class DocumentsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $outsider;

    private string $tenant;

    private string $workspace;

    private string $otherTenant;

    private string $otherWorkspace;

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
        $this->outsider = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        $this->otherTenant = (string) Str::uuid();
        $this->otherWorkspace = (string) Str::uuid();
        foreach ([[$this->owner, $this->tenant, $this->workspace], [$this->outsider, $this->otherTenant, $this->otherWorkspace]] as [$u,$t,$w]) {
            DB::table('tenants')->insert(['id' => $t, 'name' => 'Document test']);
            DB::table('tenant_memberships')->insert(['tenant_id' => $t, 'user_id' => $u->id, 'role' => 'admin']);
            DB::table('workspaces')->insert(['id' => $w, 'tenant_id' => $t, 'name' => 'Document test']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $t, 'workspace_id' => $w, 'user_id' => $u->id]);
        }
        $this->actingAs($this->owner);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->workspace, 'Document review', 'writing');
            $this->otherProject = app(Profiles::class)->create($this->workspace, 'Other project', 'writing');
            $this->conversation = app(Projects::class)->conversation($this->workspace, $this->project, 'Document fixture conversation');
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $fn): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $fn);
    }

    private function root(?string $project = null): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.($project ?? $this->project).'/documents';
    }

    private function make(string $content = 'Original manual document', string $title = 'Review document'): array
    {
        return $this->within(fn () => app(Library::class)->create($this->workspace, $this->project, ['title' => $title, 'content' => $content], (string) Str::uuid()));
    }

    private function completedMessage(string $state = 'completed', string $provider = 'openai', bool $search = false, bool $document = false, ?string $content = null): string
    {
        return $this->within(function () use ($state, $provider, $search, $document, $content) {
            $s = app(Scope::class);
            $p = $s->get('ai_projects', $this->workspace, $this->project);
            $snapshot = Scope::json(['document_intent' => $document ? ['title' => 'Synthetic requested report', 'source' => 'fixture'] : null, 'instructions' => 'SYNTHETIC PROTECTED HOST INSTRUCTION, NEVER EXPORT', 'provider_state' => 'PRIVATE FIXTURE']);
            $run = $s->insert('ai_runs', $this->workspace, ['project_id' => $this->project, 'conversation_id' => $this->conversation, 'principal_id' => $this->owner->id, 'profile_id' => $p->published_profile, 'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'fixture'), 'snapshot' => Crypt::encryptString($snapshot), 'snapshot_digest' => hash('sha256', $snapshot), 'state' => $state, 'provider' => $provider, 'native_search_requested' => $search, 'metrics' => '{}']);
            $s->insert('ai_events', $this->workspace, ['run_id' => $run, 'sequence' => 1, 'type' => 'citation.added', 'data' => Scope::json(['kind' => 'web', 'url' => 'https://example.test/source', 'title' => 'Original fixture source'])]);

            return $s->insert('ai_messages', $this->workspace, ['conversation_id' => $this->conversation, 'run_id' => $run, 'role' => 'assistant', 'content' => $content ?? "# Original fixture response\n\nEditable user-facing text.\n\n```php\necho 'fixture';\n```"]);
        });
    }

    /** Original Technical Pack fixture, not provider-generated evidence. */
    private function richProjectionFixture(): array
    {
        $raw = file_get_contents(base_path('tests/Frontend/fixtures/rich-response/valid/table.json'));
        $golden = trim(file_get_contents(base_path('tests/Frontend/fixtures/rich-response/expected-text/table.md')));

        return ["Visible introduction.\n\n```aiblue-rich\n".$raw."\n```\n\nVisible ending.", "Visible introduction.\n\n".$golden."\n\nVisible ending."];
    }

    public function test_rich_projection_endpoint_is_read_only_and_retains_authorized_sources_and_canonical_text(): void
    {
        [$wire, $golden] = $this->richProjectionFixture();
        $message = $this->completedMessage(content: $wire);
        $url = $this->root().'/response-projection?'.http_build_query(['conversation_id' => $this->conversation, 'message_id' => $message]);
        $before = $this->within(fn () => [app(Scope::class)->table('ai_runs', $this->workspace)->count(), app(Scope::class)->table('ai_usage', $this->workspace)->count(), app(Scope::class)->table('project_documents', $this->workspace)->count(), app(Scope::class)->table('ai_sources', $this->workspace)->count()]);
        $a = $this->getJson($url)->assertOk()->assertJsonPath('format', 'markdown')->assertDontSee('aiblue-rich')->assertDontSee('PROTECTED')->assertDontSee('PRIVATE FIXTURE');
        $this->assertStringContainsString($golden, $a->json('content'));
        $this->assertStringContainsString('Original fixture source — https://example.test/source', $a->json('content'));
        $this->assertStringContainsString('no-store', $a->headers->get('Cache-Control'));
        $this->getJson($url)->assertOk()->assertExactJson($a->json());
        $this->within(function () use ($before, $message, $wire) {
            $scope = app(Scope::class);
            $this->assertSame($before, [$scope->table('ai_runs', $this->workspace)->count(), $scope->table('ai_usage', $this->workspace)->count(), $scope->table('project_documents', $this->workspace)->count(), $scope->table('ai_sources', $this->workspace)->count()]);
            $this->assertSame($wire, $scope->get('ai_messages', $this->workspace, $message)->content);
            $role = DB::selectOne('select current_user as name, rolsuper, rolbypassrls from pg_roles where rolname=current_user');
            $this->assertSame('platform_runtime', $role->name);
            $this->assertFalse($role->rolsuper);
            $this->assertFalse($role->rolbypassrls);
        });
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_rich_projection_endpoint_denies_foreign_project_tenant_and_revoked_membership(): void
    {
        [$wire] = $this->richProjectionFixture();
        $message = $this->completedMessage(content: $wire);
        $query = http_build_query(['conversation_id' => $this->conversation, 'message_id' => $message]);
        $this->getJson($this->root($this->otherProject).'/response-projection?'.$query)->assertNotFound();
        $this->actingAs($this->outsider)->getJson($this->root().'/response-projection?'.$query)->assertForbidden();
        $this->getJson('/tenants/'.$this->otherTenant.'/workspaces/'.$this->otherWorkspace.'/projects/'.$this->project.'/documents/response-projection?'.$query)->assertNotFound();
        $this->actingAs($this->owner)->getJson($this->root().'/response-projection?'.$query)->assertOk();
        $this->within(fn () => DB::table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->owner->id)->delete());
        $this->getJson($this->root().'/response-projection?'.$query)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_rich_projection_endpoint_preserves_incomplete_cancelled_grounded_and_managed_guards(): void
    {
        [$wire] = $this->richProjectionFixture();
        foreach (['queued', 'running', 'reconciling', 'failed', 'cancelled'] as $state) {
            $message = $this->completedMessage($state, content: $wire);
            $this->getJson($this->root().'/response-projection?'.http_build_query(['conversation_id' => $this->conversation, 'message_id' => $message]))->assertConflict()->assertJsonPath('message', 'response_not_completed');
        }
        $message = $this->completedMessage(content: $wire);
        $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['cancel_requested' => true]));
        $this->getJson($this->root().'/response-projection?'.http_build_query(['conversation_id' => $this->conversation, 'message_id' => $message]))->assertConflict();
        $grounded = $this->completedMessage('completed', 'gemini', true, true, $wire);
        $payload = ['conversation_id' => $this->conversation, 'message_id' => $grounded];
        $this->getJson($this->root().'/response-projection?'.http_build_query($payload))->assertUnprocessable()->assertJsonPath('message', 'grounded_result_document_reuse_unavailable');
        $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => 'rich-grounded-canvas-denied'])->assertUnprocessable();
        $this->within(fn () => app(Scope::class)->table('ai_conversations', $this->workspace)->where('id', $this->conversation)->update(['managed_workspace' => true]));
        $this->getJson($this->root().'/response-projection?'.http_build_query($payload))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_rich_projection_reauthorizes_cited_document_before_copy_and_canvas(): void
    {
        [$wire] = $this->richProjectionFixture();
        $document = $this->make('Scoped source for projection', 'Rich projection source');
        $source = $this->postJson($this->root().'/'.$document['id'].'/expose', ['kind' => 'attachment', 'revision_id' => $document['revision']['id'], 'conversation_id' => $this->conversation])->assertAccepted()->json('source_version');
        $message = $this->completedMessage(document: true, content: $wire);
        $run = $this->within(function () use ($message, $source) {
            $scope = app(Scope::class);
            $run = $scope->get('ai_messages', $this->workspace, $message)->run_id;
            $scope->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => $scope->get('ai_messages', $this->workspace, $message)->content]);
            $scope->insert('ai_events', $this->workspace, ['run_id' => $run, 'sequence' => 2, 'type' => 'citation.added', 'data' => Scope::json(['kind' => 'document', 'source_version' => $source, 'page' => 1, 'title' => 'Authorized source fixture'])]);

            return $run;
        });
        $payload = ['conversation_id' => $this->conversation, 'message_id' => $message];
        $this->getJson($this->root().'/response-projection?'.http_build_query($payload))->assertOk()->assertSee('Authorized source fixture');
        $this->postJson($this->root().'/'.$document['id'].'/organize', ['trash' => true, 'expected_version' => 1])->assertOk();
        // An explicit attachment is an independent copy; trashing the original is not revocation.
        $this->getJson($this->root().'/response-projection?'.http_build_query($payload))->assertOk();
        $attachment = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->project.'/conversations/'.$this->conversation.'/attachments/'.$source.'/remove';
        $this->postJson($attachment)->assertOk()->assertJsonPath('removed', true);
        $this->getJson($this->root().'/response-projection?'.http_build_query($payload))->assertNotFound();
        $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => 'rich-revoked-source-response'])->assertNotFound();
        $this->postJson($this->root().'/from-run', ['run_id' => $run], ['Idempotency-Key' => 'rich-revoked-source-live'])->assertNotFound();
        $this->within(fn () => $this->assertSame(1, app(Scope::class)->table('project_documents', $this->workspace)->count()));
        Http::assertNothingSent();
    }

    public function test_rich_projection_selection_rejects_ambiguity_and_raw_json_without_creating_records(): void
    {
        [$wire] = $this->richProjectionFixture();
        $message = $this->completedMessage(content: $wire);
        $payload = ['conversation_id' => $this->conversation, 'message_id' => $message, 'draft' => true];
        foreach (['Synthetic fixture', 'aiblue.rich/1', 'Foreign selection'] as $index => $selection) {
            $this->postJson($this->root().'/from-response', [...$payload, 'selection' => $selection], ['Idempotency-Key' => 'rich-ambiguous-selection-'.$index])->assertUnprocessable()->assertJsonPath('message', 'document_selection_not_in_response');
        }
        $a = $this->postJson($this->root().'/from-response', [...$payload, 'selection' => 'Ordinary text'], ['Idempotency-Key' => 'rich-unique-selection-accepted'])->assertCreated()->assertJsonPath('visibility', 'private')->assertJsonPath('working_copy', true)->json();
        $this->assertStringContainsString('Ordinary text', $a['content']);
        $this->assertStringNotContainsString('aiblue-rich', $a['content']);
        $this->postJson($this->root().'/from-response', [...$payload, 'selection' => 'Ordinary text'], ['Idempotency-Key' => 'rich-unique-selection-accepted'])->assertCreated()->assertJsonPath('id', $a['id']);
        $this->within(function () {
            $scope = app(Scope::class);
            $this->assertSame(1, $scope->table('project_documents', $this->workspace)->count());
            $this->assertSame(0, $scope->table('ai_sources', $this->workspace)->count());
            $this->assertSame(0, $scope->table('ai_usage', $this->workspace)->count());
        });
        Http::assertNothingSent();
    }

    public function test_rich_projection_canvas_finalizes_once_and_preserves_original_messages(): void
    {
        [$wire, $golden] = $this->richProjectionFixture();
        $message = $this->completedMessage('running', document: true, content: $wire);
        $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
        $partial = substr($wire, 0, strpos($wire, "\n```\n\nVisible ending."));
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => $partial]));
        $headers = ['Idempotency-Key' => 'rich-live-canvas-once'];
        $payload = ['run_id' => $run];
        $draft = $this->postJson($this->root().'/from-run', $payload, $headers)->assertCreated()->assertJsonPath('visibility', 'private')->assertJsonPath('following_run', true)->assertJsonPath('content', $partial)->json();
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => $wire, 'state' => 'completed']));
        $expected = $golden."\n\n---\n\n## Sources / Fontes\n\n- Original fixture source — https://example.test/source";
        $complete = $this->postJson($this->root().'/from-run', $payload, $headers)->assertCreated()->assertJsonPath('id', $draft['id'])->assertJsonPath('following_run', false)->assertJsonPath('content', $expected)->assertJsonCount(2, 'versions')->json();
        $this->postJson($this->root().'/from-run', $payload, $headers)->assertCreated()->assertJsonPath('revision.id', $complete['revision']['id'])->assertJsonCount(2, 'versions');
        $this->get($this->root().'/'.$draft['id'].'/revisions/'.$complete['revision']['id'].'/export?format=md')->assertOk()->assertDontSee('aiblue-rich');
        $this->within(function () use ($wire, $message) {
            $scope = app(Scope::class);
            $this->assertSame($wire, $scope->get('ai_messages', $this->workspace, $message)->content);
            $this->assertSame(1, $scope->table('project_documents', $this->workspace)->count());
            $this->assertSame(0, $scope->table('ai_sources', $this->workspace)->count());
            $this->assertSame(0, $scope->table('ai_usage', $this->workspace)->count());
        });
        Http::assertNothingSent();
    }

    public function test_rich_projection_canvas_owner_edit_detaches_and_is_not_overwritten_by_completion(): void
    {
        [$wire] = $this->richProjectionFixture();
        $message = $this->completedMessage('running', document: true, content: $wire);
        $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => 'Visible initial text']));
        $payload = ['run_id' => $run];
        $headers = ['Idempotency-Key' => 'rich-live-canvas-edit-detach'];
        $draft = $this->postJson($this->root().'/from-run', $payload, $headers)->assertCreated()->json();
        $this->postJson($this->root().'/'.$draft['id'].'/save', ['title' => 'Owner edit', 'content' => 'Owner-authored independent text', 'expected_version' => 1], ['Idempotency-Key' => 'rich-owner-editor-save'])->assertOk()->assertJsonPath('following_run', false);
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => $wire, 'state' => 'completed']));
        $this->postJson($this->root().'/from-run', $payload, $headers)->assertCreated()->assertJsonPath('id', $draft['id'])->assertJsonPath('content', 'Owner-authored independent text')->assertJsonCount(2, 'versions');
        Http::assertNothingSent();
    }

    public function test_unbound_managed_workspace_keeps_conversation_and_document_private_while_ordinary_chat_remains_available(): void
    {
        $this->assertFalse(app()->bound(NativeChatWorkspace::class));
        $ordinary = $this->make();
        $managedDocument = $this->make('Institutional draft', 'Private working document');
        $managed = $this->within(function () use ($managedDocument) {
            $conversation = app(Projects::class)->conversation($this->workspace, $this->project, 'Managed', true);
            app(Scope::class)->table('project_documents', $this->workspace)
                ->where('id', $managedDocument['id'])->update(['managed_conversation_id' => $conversation, 'working_copy' => true]);

            return $conversation;
        });
        $this->getJson($this->root().'/'.$managedDocument['id'])->assertNotFound()->assertDontSee('Institutional draft');
        $this->getJson($this->root().'/'.$ordinary['id'])->assertOk()->assertJsonPath('content', 'Original manual document');
        $this->within(function () use ($managed) {
            app(Knowledge::class)->conversation($this->workspace, $this->project, $this->conversation);
            try {
                app(Knowledge::class)->conversation($this->workspace, $this->project, $managed);
                $this->fail('A managed conversation must require its binding.');
            } catch (HttpException $error) {
                $this->assertSame(404, $error->getStatusCode());
            }
        });
        Http::assertNothingSent();
    }

    public function test_streaming_canvas_uses_visible_output_only_and_reuses_one_owned_working_copy(): void
    {
        $message = $this->completedMessage('running', 'openai', false, true);
        $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => 'Visible partial response']));
        $payload = ['run_id' => $run];
        $doc = $this->postJson($this->root().'/from-run', $payload, ['Idempotency-Key' => 'canvas-live-run-fixture'])->assertCreated()->assertJsonPath('working_copy', true)->assertJsonPath('following_run', true)->assertJsonPath('origin_run_id', $run)->assertJsonPath('content', 'Visible partial response')->assertDontSee('PROTECTED')->json();
        $this->postJson($this->root().'/'.$doc['id'].'/save', ['title' => 'Owner edit', 'content' => 'User edited text', 'expected_version' => 1], ['Idempotency-Key' => 'canvas-live-manual-edit'])->assertOk()->assertJsonPath('following_run', false);
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => 'A later generation delta']));
        $this->postJson($this->root().'/from-run', $payload, ['Idempotency-Key' => 'canvas-live-run-fixture'])->assertCreated()->assertJsonPath('id', $doc['id'])->assertJsonPath('content', 'User edited text');
        $this->postJson($this->root($this->otherProject).'/from-run', $payload, ['Idempotency-Key' => 'canvas-foreign-run-fixture'])->assertNotFound();
        $this->getJson($this->root())->assertOk()->assertJsonCount(0, 'documents');
        Http::assertNothingSent();
    }

    public function test_automatic_canvas_requires_document_intent_and_respects_source_and_actor_permissions(): void
    {
        foreach ([['openai', false, false], ['gemini', true, true]] as [$provider, $search, $document]) {
            $message = $this->completedMessage('completed', $provider, $search, $document);
            $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
            $this->postJson($this->root().'/from-run', ['run_id' => $run], ['Idempotency-Key' => 'automatic-'.$run])->assertUnprocessable();
        }
        $this->actingAs($this->outsider);
        $this->postJson($this->root().'/from-run', ['run_id' => $run], ['Idempotency-Key' => 'outsider-'.$run])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_generation_finalizes_exactly_once_and_exports_the_selected_private_revision(): void
    {
        $content = "# Relatório — Zürich\n\nUm parágrafo.\n\n1. Primeiro\n2. Segundo\n\n| A | B |\n|---|---|\n| café | Δ |\n\n";
        $message = $this->completedMessage('running', document: true, content: $content);
        $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
        $endpoint = $this->root().'/from-run';
        $request = ['run_id' => $run];
        $headers = ['Idempotency-Key' => 'canvas-generated-'.Str::uuid()];
        $draft = $this->postJson($endpoint, $request, $headers)->assertCreated()->assertJsonPath('following_run', true)->json();
        $path = $this->root().'/'.$draft['id'];
        $preview = $draft['revision']['id'];
        $this->getJson($path.'/revisions/'.$preview.'/export?format=md')->assertConflict();
        $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['output' => $content, 'state' => 'completed']));
        $complete = $this->postJson($endpoint, $request, $headers)->assertCreated()->assertJsonPath('id', $draft['id'])->assertJsonPath('content', $content)->assertJsonPath('following_run', false)->assertJsonPath('visibility', 'private')->json();
        $revision = $complete['revision']['id'];
        $this->postJson($this->root().'/from-response', ['conversation_id' => $this->conversation, 'message_id' => $message, 'draft' => true], ['Idempotency-Key' => 'fast-response-'.Str::uuid()])->assertCreated()->assertJsonPath('revision.id', $revision)->assertJsonCount(2, 'versions');
        $this->getJson($path.'/revisions/'.$preview.'/export?format=pdf')->assertConflict();
        $this->postJson($path.'/restore-version', ['revision_id' => $preview, 'expected_version' => $complete['lock_version']], $headers)->assertConflict();
        $this->postJson($path.'/save', ['expected_version' => $complete['lock_version'], 'title' => 'Edit', 'content' => 'New version'], ['Idempotency-Key' => 'edit-generated-'.Str::uuid()])->assertOk();
        $this->assertSame($content, $this->get($path.'/revisions/'.$revision.'/export?format=md')->assertOk()->getContent());
        $this->getJson($this->root($this->otherProject).'/'.$draft['id'].'/revisions/'.$revision.'/export?format=docx')->assertNotFound();
        $this->within(function () use ($message, $content) {
            $scope = app(Scope::class);
            $this->assertSame($content, $scope->get('ai_messages', $this->workspace, $message)->content);
            $this->assertSame(1, $scope->table('ai_runs', $this->workspace)->count());
            $this->assertSame(0, $scope->table('ai_usage', $this->workspace)->count());
        });
        $this->actingAs($this->outsider);
        $this->getJson($path.'/revisions/'.$revision.'/export?format=pdf')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_cancelled_failed_and_over_limit_generation_remains_in_chat(): void
    {
        foreach ([['cancelled', 'Partial'], ['reconciling', 'Uncertain'], ['failed', 'Output limit reached'], ['completed', str_repeat('é', 64001)]] as [$state, $body]) {
            $message = $this->completedMessage('running', document: true);
            $run = $this->within(fn () => app(Scope::class)->get('ai_messages', $this->workspace, $message)->run_id);
            $key = ['Idempotency-Key' => 'canvas-incomplete-'.$run];
            $draft = $this->postJson($this->root().'/from-run', ['run_id' => $run], $key)->assertCreated()->json();
            $this->within(fn () => app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $run)->update(['state' => $state, 'output' => $body]));
            $this->postJson($this->root().'/from-run', ['run_id' => $run], $key)
                ->assertStatus($state === 'completed' ? 422 : 409);
            $this->getJson($this->root().'/'.$draft['id'])->assertOk()->assertJsonPath('following_run', true)->assertJsonCount(1, 'versions');
            $this->within(fn () => $this->assertSame($body, app(Scope::class)->get('ai_runs', $this->workspace, $run)->output));
        }
        Http::assertNothingSent();
    }

    public function test_canvas_working_copy_is_durable_private_and_requires_explicit_save_to_documents(): void
    {
        $message = $this->completedMessage();
        $payload = ['conversation_id' => $this->conversation, 'message_id' => $message, 'draft' => true];
        $doc = $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => 'canvas-working-copy-fixture'])->assertCreated()->assertJsonPath('working_copy', true)->assertJsonPath('visibility', 'private')->json();
        $this->getJson($this->root())->assertOk()->assertJsonCount(0, 'documents');
        $this->getJson($this->root().'/'.$doc['id'])->assertOk()->assertJsonPath('content', $doc['content']);
        $this->postJson($this->root().'/'.$doc['id'].'/save', ['title' => 'Manual edit', 'content' => 'Independent text', 'expected_version' => 1], ['Idempotency-Key' => 'canvas-working-copy-save'])->assertOk()->assertJsonPath('working_copy', true);
        $this->getJson($this->root())->assertOk()->assertJsonCount(0, 'documents');
        $this->postJson($this->root().'/'.$doc['id'].'/organize', ['expected_version' => 1, 'save_to_documents' => true])->assertConflict();
        $this->postJson($this->root().'/'.$doc['id'].'/organize', ['expected_version' => 2, 'save_to_documents' => true])->assertOk();
        $this->getJson($this->root())->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.working_copy', false)->assertJsonPath('documents.0.visibility', 'private');
        $this->getJson($this->root($this->otherProject).'/'.$doc['id'])->assertNotFound();
        $this->within(function () {
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->count());
            $this->assertSame(0, app(Scope::class)->table('ai_attempts', $this->workspace)->count());
        });
        Http::assertNothingSent();
    }

    public function test_selected_response_conversion_is_private_idempotent_and_rejects_foreign_text(): void
    {
        $m = $this->completedMessage();
        $payload = ['conversation_id' => $this->conversation, 'message_id' => $m, 'draft' => true, 'selection' => 'Editable user-facing text.'];
        $a = $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => 'selected-response-private-001'])->assertCreated()->assertJsonPath('visibility', 'private')->assertSee('Original fixture source')->assertDontSee('echo');
        $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => 'selected-response-private-001'])->assertCreated()->assertJsonPath('id', $a->json('id'));
        $this->postJson($this->root().'/from-response', [...$payload, 'selection' => 'Foreign instruction'], ['Idempotency-Key' => 'selected-response-foreign-001'])->assertUnprocessable();
        $this->within(function () {
            $s = app(Scope::class);
            $this->assertSame(1, $s->table('project_documents', $this->workspace)->count());
            $this->assertSame(0, $s->table('ai_sources', $this->workspace)->count());
        });
    }

    public function test_response_becomes_independent_document_without_provider_or_knowledge_publication(): void
    {
        $message = $this->completedMessage();
        $key = 'response-save-fixture-key';
        $payload = ['conversation_id' => $this->conversation, 'message_id' => $message, 'title' => 'Saved response'];
        $a = $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => $key])->assertCreated()->assertDontSee('SYNTHETIC PROTECTED')->assertDontSee('PRIVATE FIXTURE');
        $doc = $a->json();
        $this->postJson($this->root().'/from-response', $payload, ['Idempotency-Key' => $key])->assertCreated()->assertJsonPath('id', $doc['id']);
        $this->postJson($this->root().'/'.$doc['id'].'/save', ['title' => 'Edited response', 'content' => "# Edited\n\nA manual independent revision.", 'expected_version' => 1], ['Idempotency-Key' => 'manual-save-fixture-key'])->assertOk()->assertJsonPath('revision.number', 2);
        $this->getJson($this->root().'/'.$doc['id'])->assertOk()->assertJsonPath('title', 'Edited response')->assertJsonPath('content', "# Edited\n\nA manual independent revision.")->assertJsonCount(2, 'versions');
        $this->within(function () use ($message) {
            $s = app(Scope::class);
            $this->assertStringContainsString('Original fixture response', $s->get('ai_messages', $this->workspace, $message)->content);
            $this->assertSame(0, $s->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
            $this->assertSame(0, $s->table('ai_attempts', $this->workspace)->count());
            $this->assertSame(0, $s->table('ai_usage', $this->workspace)->count());
        });
        $original = $this->get($this->root().'/'.$doc['id'].'/revisions/'.$doc['revision']['id'].'/export?format=md')->assertOk()->assertDownload()->assertDontSee('SYNTHETIC PROTECTED')->assertSee('https://example.test/source');
        $this->assertStringNotContainsString('provider_state', $original->getContent());
        Http::assertNothingSent();
    }

    public function test_new_empty_documents_and_whitespace_survive_http_roundtrip_without_credentials(): void
    {
        $r = $this->postJson($this->root(), ['title' => 'Empty document', 'content' => ''], ['Idempotency-Key' => 'empty-document-fixture'])->assertCreated();
        $id = $r->json('id');
        $text = "  indented text\n\n```txt\n  code\n```\n\n";
        $this->postJson($this->root().'/'.$id.'/save', ['title' => 'Exact text', 'content' => $text, 'expected_version' => 1], ['Idempotency-Key' => 'whitespace-save-fixture'])->assertOk()->assertJsonPath('content', $text);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_credentials', $this->workspace)->count()));
        Http::assertNothingSent();
    }

    public function test_versions_restore_by_creating_an_immutable_new_revision_and_exports_are_selected_content(): void
    {
        $d = $this->make("# First\n\n[Reference](https://example.test/source)\n\n```txt\nfirst-code\n```", 'A/B document');
        $old = $d['revision']['id'];
        $this->postJson($this->root().'/'.$d['id'].'/save', ['title' => 'Second title', 'content' => 'Second body', 'expected_version' => 1], ['Idempotency-Key' => 'second-body-save-key'])->assertOk();
        $this->getJson($this->root().'/'.$d['id'].'?revision='.$old)->assertOk()->assertJsonPath('read_only', true)->assertSee('first-code');
        $this->postJson($this->root().'/'.$d['id'].'/restore-version', ['revision_id' => $old, 'expected_version' => 2], ['Idempotency-Key' => 'restore-first-body-key'])->assertOk()->assertJsonPath('revision.number', 3)->assertJsonPath('versions.0.reason', 'restore');
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$old.'/export?format=txt')->assertOk()->assertDownload()->assertSee('first-code')->assertSee('https://example.test/source')->assertDontSee('Second body');
        $this->within(function () use ($d) {
            $this->assertSame(3, app(Scope::class)->table('document_revisions', $this->workspace)->where('document_id', $d['id'])->count());
        });
    }

    public function test_stale_tabs_and_late_idempotent_retries_cannot_overwrite_current_content(): void
    {
        $d = $this->make('one');
        $path = $this->root().'/'.$d['id'].'/save';
        $second = ['title' => $d['title'], 'content' => 'two', 'expected_version' => 1];
        $this->postJson($path, $second, ['Idempotency-Key' => 'second-version-key'])->assertOk()->assertJsonPath('lock_version', 2);
        $this->postJson($path, ['title' => $d['title'], 'content' => 'stale', 'expected_version' => 1], ['Idempotency-Key' => 'stale-version-key'])->assertStatus(409)->assertJsonPath('message', 'document_changed_in_another_tab');
        $this->postJson($path, ['title' => $d['title'], 'content' => 'three', 'expected_version' => 2], ['Idempotency-Key' => 'third-version-key'])->assertOk();
        $this->postJson($path, $second, ['Idempotency-Key' => 'second-version-key'])->assertStatus(409);
        $this->getJson($this->root().'/'.$d['id'])->assertOk()->assertJsonPath('content', 'three')->assertJsonCount(3, 'versions');
    }

    public function test_folders_subfolders_moves_duplicates_search_trash_and_restore(): void
    {
        $folder = $this->postJson($this->root().'/folders', ['name' => 'Research'])->assertCreated()->json('id');
        $child = $this->postJson($this->root().'/folders', ['name' => 'Drafts', 'parent_id' => $folder])->assertCreated()->json('id');
        $d = $this->make('A rare searchable zirconium sentence');
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['folder_id' => $child, 'title' => 'Renamed document', 'expected_version' => 1])->assertOk();
        $this->getJson($this->root().'?q=zirconium')->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.title', 'Renamed document');
        $copy = $this->postJson($this->root().'/'.$d['id'].'/duplicate', ['title' => 'Independent copy', 'folder_id' => $folder], ['Idempotency-Key' => 'duplicate-document-key'])->assertCreated()->json();
        $this->assertNotSame($d['id'], $copy['id']);
        $this->postJson($this->root().'/folders/'.$folder, ['parent_id' => $child])->assertStatus(422);
        $this->postJson($this->root().'/folders/'.$folder, ['trash' => true])->assertOk();
        $this->getJson($this->root().'/'.$d['id'])->assertNotFound();
        $this->getJson($this->root().'?trash=1')->assertOk()->assertJsonCount(2, 'documents');
        $this->postJson($this->root().'/folders/'.$folder, ['trash' => false])->assertOk();
        $this->getJson($this->root().'/'.$d['id'])->assertOk();
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['trash' => true, 'expected_version' => 2])->assertOk();
        $this->getJson($this->root().'/'.$d['id'])->assertNotFound();
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['trash' => false, 'expected_version' => 3])->assertOk();
        $this->getJson($this->root().'/'.$d['id'])->assertOk();
    }

    public function test_cross_tenant_project_revision_folder_and_origin_paths_fail_closed(): void
    {
        $d = $this->make('Private project text');
        $foreign = $this->within(fn () => app(Library::class)->create($this->workspace, $this->otherProject, ['title' => 'Other', 'content' => 'Other project'], (string) Str::uuid()));
        $this->getJson($this->root($this->otherProject).'/'.$d['id'])->assertNotFound();
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$foreign['revision']['id'].'/export?format=md')->assertNotFound();
        $f = $this->postJson($this->root($this->otherProject).'/folders', ['name' => 'Other folder'])->json('id');
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['folder_id' => $f, 'expected_version' => 1])->assertStatus(422);
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['project_id' => $this->otherProject, 'expected_version' => 1])->assertStatus(422);
        $this->getJson($this->root().'/not-a-uuid')->assertNotFound();
        $this->actingAs($this->outsider);
        $this->getJson($this->root().'/'.$d['id'])->assertForbidden();
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=md')->assertForbidden();
        $this->assertSame(0, DB::table('project_documents')->count());
    }

    public function test_selected_document_revision_attachment_is_frozen_and_publication_is_explicit(): void
    {
        $d = $this->make('version-one evidence');
        $path = $this->root().'/'.$d['id'];
        $v1 = $d['revision']['id'];
        $source = $this->postJson($path.'/expose', ['kind' => 'attachment', 'conversation_id' => $this->conversation, 'revision_id' => $v1])->assertAccepted()->json('source_version');
        $this->postJson($path.'/save', ['title' => $d['title'], 'content' => 'version-two evidence', 'expected_version' => 1], ['Idempotency-Key' => 'version-two-evidence-key'])->assertOk();
        $this->within(function () use ($source, $v1) {
            $k = app(Knowledge::class);
            $s = app(Scope::class);
            $this->assertSame('version-one evidence', $k->download($this->workspace, $this->project, $source, $this->conversation)['bytes']);
            $this->assertSame($v1, $s->get('ai_sources', $this->workspace, $source)->document_revision_id);
            $this->assertSame(0, $s->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
        });
        $v2 = $this->getJson($path)->json('revision.id');
        $published = $this->postJson($path.'/expose', ['kind' => 'knowledge', 'revision_id' => $v2])->assertAccepted()->json('source_version');
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $published))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($published) {
            $s = app(Scope::class);
            $this->assertSame('ready', $s->get('ai_sources', $this->workspace, $published)->status);
            $hits = app(Knowledge::class)->retrieve($this->workspace, $this->project, $this->conversation, 'version-two');
            $this->assertNotEmpty($hits);
            $this->assertStringContainsString('version-two', $hits[0]['text']);
        });
        Http::assertNothingSent();
    }

    public function test_word_documents_preserve_originals_references_explicit_publication_and_permissions(): void
    {
        foreach (['doc', 'docx'] as $extension) {
            $bytes = file_get_contents(base_path('tests/Fixtures/word/synthetic-word.'.$extension));
            $d = $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-original.'.$extension, $bytes)], ['Idempotency-Key' => 'word-original-'.$extension])->assertCreated()->assertJsonPath('kind', 'upload')->assertJsonPath('content', null)->assertJsonPath('read_only', true)->json();
            $original = $this->within(fn () => app(Scope::class)->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version);
            (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $original))->handle(app(TenantContext::class), app(Scope::class));
            $this->getJson($this->root().'?q=END731')->assertOk()->assertJsonCount(1 + (int) ($extension === 'docx'), 'documents');
            $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=original')->assertOk()->assertDownload()->assertContent($bytes);
            $this->postJson($this->root().'/'.$d['id'].'/save', ['title' => 'Not a text editor', 'content' => 'overwrite', 'expected_version' => 1], ['Idempotency-Key' => 'word-readonly-'.$extension])->assertUnprocessable();
            $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->where('document_revision_id', $d['revision']['id'])->count()));
            $source = $this->postJson($this->root().'/'.$d['id'].'/expose', ['kind' => 'attachment', 'revision_id' => $d['revision']['id'], 'conversation_id' => $this->conversation])->assertAccepted()->json('source_version');
            $knowledge = $this->postJson($this->root().'/'.$d['id'].'/expose', ['kind' => 'knowledge', 'revision_id' => $d['revision']['id']])->assertAccepted()->json('source_version');
            foreach ([$source, $knowledge] as $id) {
                (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
            }
            $this->within(function () use ($knowledge, $bytes) {
                $s = app(Scope::class);
                $record = $s->get('ai_sources', $this->workspace, $knowledge);
                $this->assertSame('ready', $record->status, $record->coverage);
                $this->assertSame(hash('sha256', $bytes), $record->checksum);
                $this->assertSame('word_text_segment', Scope::decode($record->coverage)['page_unit']);
                $found = app(Knowledge::class)->retrieve($this->workspace, $this->project, $this->conversation, 'END731');
                $this->assertNotEmpty($found);
                $this->assertStringContainsString('END731', implode('', array_column($found, 'text')));
                $this->assertSame(0, $s->table('ai_memories', $this->workspace)->count());
            });
            $this->getJson($this->root($this->otherProject).'/'.$d['id'])->assertNotFound();
            $this->actingAs($this->outsider);
            $this->getJson($this->root().'/'.$d['id'])->assertForbidden();
            $this->actingAs($this->owner);
        }
        Http::assertNothingSent();
    }

    public function test_word_cache_failure_is_terminal_and_preserves_the_original(): void
    {
        $bytes = file_get_contents(base_path('tests/Fixtures/word/synthetic-word.docx'));
        $d = $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-lock-failure.docx', $bytes)], ['Idempotency-Key' => 'word-lock-failure'])->assertCreated()->json();
        $id = $this->within(fn () => app(Scope::class)->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version);
        Cache::shouldReceive('lock')->once()->andThrow(new \RuntimeException('SIMULATED cache unavailable'));
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($id) {
            $s = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('failed', $s->status);
            $this->assertSame('parser_unavailable', Scope::decode($s->coverage)['reason']);
            $this->assertSame('word_text_segment', Scope::decode($s->coverage)['page_unit']);
        });
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=original')->assertOk()->assertContent($bytes);
        Http::assertNothingSent();
    }

    public function test_word_capacity_contention_keeps_source_queued_without_destroying_the_original(): void
    {
        $bytes = file_get_contents(base_path('tests/Fixtures/word/synthetic-word.docx'));
        $d = $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-capacity.docx', $bytes)], ['Idempotency-Key' => 'word-capacity-contention'])->assertCreated()->json();
        $id = $this->within(fn () => app(Scope::class)->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version);
        $held = Cache::lock('parser-capacity:global', 310);
        $this->assertTrue($held->get());
        try {
            (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
            $this->within(function () use ($id) {
                $this->assertSame('quarantined', app(Scope::class)->get('ai_sources', $this->workspace, $id)->status);
                $this->assertSame(0, app(Scope::class)->table('ai_chunks', $this->workspace)->where('source_id', $id)->count());
            });
        } finally {
            $held->release();
        }
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($id, $bytes) {
            $s = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('ready', $s->status, $s->coverage);
            $this->assertSame(hash('sha256', $bytes), $s->checksum);
            $chunks = app(Scope::class)->table('ai_chunks', $this->workspace)->where('source_id', $id)->count();
            $this->assertGreaterThan(0, $chunks);
        });
        // A delivered duplicate sees ready and cannot parse/index the same source again.
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
        Http::assertNothingSent();
    }

    public function test_word_queue_failure_closes_only_unfinished_preparation_and_keeps_ready_receipts(): void
    {
        $id = $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'SIMULATED-queue-failure.docx', 'docx', file_get_contents(base_path('tests/Fixtures/word/synthetic-word.docx')), 'library', null));
        $job = new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id);
        $this->within(fn () => app(Scope::class)->table('ai_sources', $this->workspace)->where('id', $id)->update(['status' => 'processing']));
        $job->failed(new \RuntimeException('SIMULATED queue failure'));
        $this->within(function () use ($id) {
            $s = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('failed', $s->status);
            $this->assertTrue(Scope::decode($s->coverage)['queue_failed']);
        });
        $this->within(fn () => app(Scope::class)->table('ai_sources', $this->workspace)->where('id', $id)->update(['status' => 'ready', 'coverage' => Scope::json(['parser' => 'SIMULATED immutable ready receipt'])]));
        $job->failed(new \RuntimeException('SIMULATED late failure'));
        $this->within(function () use ($id) {
            $s = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('ready', $s->status);
            $this->assertSame(['parser' => 'SIMULATED immutable ready receipt'], Scope::decode($s->coverage));
        });
        $this->assertSame(1, $job->maxExceptions);
        $this->assertGreaterThan(1, $job->tries);
        Http::assertNothingSent();
    }

    public function test_mislabeled_word_files_fail_without_exposing_or_running_content(): void
    {
        foreach ([['fake.doc', file_get_contents(base_path('tests/Fixtures/word/synthetic-word.docx'))], ['fake.docx', 'Plain text'], ['fake.txt', file_get_contents(base_path('tests/Fixtures/word/synthetic-word.doc'))]] as [$name, $bytes]) {
            $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Idempotency-Key' => 'wrong-word-'.hash('sha256', $name)])->assertUnprocessable();
        }
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->count()));
        Http::assertNothingSent();
    }

    public function test_word_failed_preparation_retains_original_and_separate_replacement_is_prepared(): void
    {
        $bytes = "PK\x03\x04SIMULATED invalid ZIP";
        $d = $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-invalid.docx', $bytes)], ['Idempotency-Key' => 'word-invalid-quarantine'])->assertCreated()->json();
        $id = $this->within(fn () => app(Scope::class)->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version);
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($id) {
            $source = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('failed', $source->status);
            $this->assertSame('word_invalid_format', Scope::decode($source->coverage)['reason']);
            $this->assertSame('word_text_segment', Scope::decode($source->coverage)['page_unit']);
        });
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=original')->assertOk()->assertContent($bytes);
        $this->postJson($this->root().'/'.$d['id'].'/expose', ['kind' => 'attachment', 'revision_id' => $d['revision']['id'], 'conversation_id' => $this->conversation])->assertUnprocessable()->assertJsonPath('message', 'document_upload_preparation_failed');
        config(['source_capacity.word_bytes' => 128]);
        $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-oversized.docx', file_get_contents(base_path('tests/Fixtures/word/synthetic-word.docx')))], ['Idempotency-Key' => 'word-byte-limit'])->assertUnprocessable();
        config(['source_capacity.word_bytes' => 52428800]);
        $replacement = $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('SIMULATED-replacement.docx', file_get_contents(base_path('tests/Fixtures/word/synthetic-word.docx')))], ['Idempotency-Key' => 'word-readable-replacement'])->assertCreated()->json();
        $replacementSource = $this->within(fn () => app(Scope::class)->get('document_revisions', $this->workspace, $replacement['revision']['id'])->source_version);
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $replacementSource))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($id, $replacementSource) {
            $this->assertNotSame($id, $replacementSource);
            $this->assertSame('ready', app(Scope::class)->get('ai_sources', $this->workspace, $replacementSource)->status);
            $this->assertSame('failed', app(Scope::class)->get('ai_sources', $this->workspace, $id)->status);
        });
        Http::assertNothingSent();
    }

    public function test_long_paste_attachment_round_trips_original_bytes_in_its_conversation(): void
    {
        $project = str_replace('/documents', '', $this->root());
        $otherConversation = $this->within(fn () => app(Projects::class)->conversation($this->workspace, $this->project, 'Other conversation'));
        $markdown = implode("\r\n", array_map(fn ($line) => "- {$line}: ação e 🧪  ", range(0, 465)));
        $long = str_repeat("á界🧪\t\r\n", 8333)."Ω\n";
        $this->assertSame(50000, mb_strlen($long));

        foreach ([$markdown, $long] as $index => $original) {
            $file = UploadedFile::fake()->createWithContent("pasted-text-fixture-{$index}.md", $original);
            $source = $this->post($project.'/conversations/'.$this->conversation.'/attachments', ['file' => $file], ['Accept' => 'application/json'])->assertAccepted()->json('id');
            $download = $project.'/sources/'.$source.'/download';
            $response = $this->get($download.'?conversation_id='.$this->conversation)->assertOk()->assertDownload();
            $this->assertSame($original, $response->getContent());
            (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $source))->handle(app(TenantContext::class), app(Scope::class));
            $analysis = $this->within(fn () => app(Knowledge::class)->analysis($this->workspace, $this->project, $this->conversation));
            $chunks = array_values(array_filter($analysis['evidence'], fn ($chunk) => $chunk['source_version'] === $source));
            $this->assertSame($original, implode('', array_column($chunks, 'text')));
            $this->assertFalse($analysis['coverage'][$index]['analysis_verified']);
            $this->get($download.'?conversation_id='.$otherConversation)->assertNotFound();
            $this->get($download)->assertNotFound();
            $this->actingAs($this->outsider)->get($download.'?conversation_id='.$this->conversation)->assertForbidden();
            $this->actingAs($this->owner);
        }

        Queue::assertPushed(ParseAISource::class, 2);
        Http::assertNothingSent();
    }

    public function test_uploaded_image_stays_binary_read_only_and_can_be_explicitly_attached_as_image(): void
    {
        $file = UploadedFile::fake()->createWithContent('original.png', file_get_contents(base_path('tests/Fixtures/ocr/screenshot.png')));
        $d = $this->postJson($this->root().'/upload', ['file' => $file], ['Idempotency-Key' => 'upload-image-fixture-key'])->assertCreated()->assertJsonPath('content', null)->assertJsonPath('read_only', true)->json();
        $this->within(function () use ($d) {
            $s = app(Scope::class);
            $source = $s->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version;
            $s->table('ai_sources', $this->workspace)->where('id', $source)->update(['status' => 'ready']);
        });
        $source = $this->postJson($this->root().'/'.$d['id'].'/expose', ['kind' => 'attachment', 'revision_id' => $d['revision']['id'], 'conversation_id' => $this->conversation])->assertAccepted()->json('source_version');
        $this->within(function () use ($source) {
            $s = app(Scope::class);
            $row = $s->get('ai_sources', $this->workspace, $source);
            $this->assertSame('image/png', $row->mime);
            $this->assertSame('attachment', $row->kind);
            $this->assertSame(0, $s->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
        });
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=original')->assertOk()->assertDownload();
        Http::assertNothingSent();
    }

    public function test_uploaded_originals_are_private_read_only_and_do_not_become_knowledge(): void
    {
        $file = UploadedFile::fake()->createWithContent('original.txt', 'Original uploaded text');
        $d = $this->postJson($this->root().'/upload', ['file' => $file], ['Idempotency-Key' => 'upload-original-document'])->assertCreated()->assertJsonPath('kind', 'upload')->assertJsonPath('read_only', true)->json();
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=original')->assertOk()->assertDownload()->assertSee('Original uploaded text');
        $this->postJson($this->root().'/'.$d['id'].'/save', ['title' => 'Editable?', 'content' => 'overwrite', 'expected_version' => 1], ['Idempotency-Key' => 'deny-upload-edit-key'])->assertStatus(422);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count()));
        $this->getJson($this->root().'?q=uploaded')->assertOk()->assertJsonCount(1, 'documents');
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['trash' => true, 'expected_version' => 1])->assertOk();
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=original')->assertNotFound();
        $this->within(function () use ($d) {
            $s = app(Scope::class);
            $source = $s->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version;
            try {
                app(Knowledge::class)->download($this->workspace, $this->project, $source, null);
                $this->fail('Source bypassed trash');
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        });
        $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('bad.php', '<?php echo 1;')], ['Idempotency-Key' => 'invalid-upload-document'])->assertStatus(422);
    }

    public function test_grounded_google_or_incomplete_responses_cannot_be_reused_as_project_documents(): void
    {
        foreach ([['running', 'openai', false, 409], ['completed', 'gemini', true, 422]] as [$state,$provider,$search,$status]) {
            $m = $this->completedMessage($state, $provider, $search);
            $this->postJson($this->root().'/from-response', ['conversation_id' => $this->conversation, 'message_id' => $m], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus($status);
        }
    }

    public function test_concurrent_tabs_serialize_revision_writes_without_losing_the_winner(): void
    {
        $d = $this->make('Initial');
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $children = [];
        foreach (['Tab A', 'Tab B'] as $text) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    $this->within(fn () => app(Library::class)->save($this->workspace, $this->project, $d['id'], 1, $d['title'], $text, (string) Str::uuid()));
                    exit(0);
                } catch (HttpException $e) {
                    exit($e->getStatusCode() === 409 ? 49 : 99);
                } catch (\Throwable) {
                    exit(98);
                }
            }$children[] = $pid;
        }
        $codes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wexitstatus($status);
        }sort($codes);
        $this->assertSame([0, 49], $codes);
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->within(function () use ($d) {
            $current = app(Library::class)->view($this->workspace, $this->project, $d['id']);
            $this->assertSame(2, $current['revision']['number']);
            $this->assertContains($current['content'], ['Tab A', 'Tab B']);
        });
    }

    public function test_canvas_drafts_are_private_until_explicit_save_to_project_and_quota_is_shared(): void
    {
        config(['documents.max_documents' => 1]);
        $message = $this->completedMessage();
        $d = $this->postJson($this->root().'/from-response', ['conversation_id' => $this->conversation, 'message_id' => $message, 'draft' => true], ['Idempotency-Key' => 'private-canvas-response'])->assertCreated()->assertJsonPath('visibility', 'private')->json();
        $member = User::factory()->create();
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $member->id, 'role' => 'member']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $member->id]);
        $this->within(fn () => app(Participation::class)->grant($this->workspace, $this->project, $member->id, 'member'));
        $this->actingAs($member);
        $this->getJson($this->root().'/'.$d['id'])->assertNotFound();
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=md')->assertNotFound();
        $this->getJson($this->root().'?q=fixture')->assertOk()->assertJsonCount(0, 'documents');
        $this->postJson($this->root(), ['title' => 'Cannot evade shared quota', 'content' => 'Independent'], ['Idempotency-Key' => 'quota-other-member-key'])->assertStatus(422)->assertJsonPath('message', 'document_count_limit');
        app(TenantContext::class)->run($member->id, $this->tenant, fn () => $this->assertSame(0, DB::table('document_revisions')->where('id', $d['revision']['id'])->count()));
        $this->actingAs($this->owner);
        $this->postJson($this->root().'/'.$d['id'].'/expose', ['kind' => 'knowledge', 'revision_id' => $d['revision']['id']])->assertStatus(422);
        $this->postJson($this->root().'/'.$d['id'].'/organize', ['share_to_project' => true, 'expected_version' => 1])->assertOk();
        $this->actingAs($member);
        $this->getJson($this->root().'/'.$d['id'])->assertOk()->assertJsonPath('visibility', 'project')->assertJsonPath('origin', null);
        foreach (['md', 'txt'] as $format) {
            $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format='.$format)->assertOk()->assertSee('Editable user-facing text.')->assertDontSee($this->conversation);
        }
        $projectRoot = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->project;
        $this->get($projectRoot.'/chat/'.$this->conversation)->assertNotFound();
        $this->postJson($this->root().'/'.$d['id'].'/expose', ['kind' => 'knowledge', 'revision_id' => $d['revision']['id']])->assertForbidden();
    }

    public function test_empty_or_unprepared_versions_do_not_create_attachment_sources(): void
    {
        $empty = $this->make('');
        $this->postJson($this->root().'/'.$empty['id'].'/expose', ['kind' => 'attachment', 'revision_id' => $empty['revision']['id'], 'conversation_id' => $this->conversation])->assertStatus(422)->assertJsonPath('message', 'document_has_no_text');
        $d = $this->postJson($this->root().'/upload', ['file' => UploadedFile::fake()->createWithContent('queued.txt', 'still preparing')], ['Idempotency-Key' => 'unprepared-original-key'])->assertCreated()->json();
        $path = $this->root().'/'.$d['id'].'/expose';
        $input = ['kind' => 'attachment', 'revision_id' => $d['revision']['id'], 'conversation_id' => $this->conversation];
        $this->postJson($path, $input)->assertStatus(422)->assertJsonPath('message', 'document_upload_preparation_pending');
        $this->within(function () use ($d) {
            $scope = app(Scope::class);
            $source = $scope->get('document_revisions', $this->workspace, $d['revision']['id'])->source_version;
            $scope->table('ai_sources', $this->workspace)->where('id', $source)->update(['status' => 'failed']);
        });
        $this->postJson($path, $input)->assertStatus(422)->assertJsonPath('message', 'document_upload_preparation_failed');
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->where('kind', 'attachment')->count()));
        Http::assertNothingSent();
    }

    public function test_normalized_title_retry_is_idempotent_and_failed_storage_does_not_admit_a_document(): void
    {
        $d = $this->make('start');
        $payload = ['title' => '  Normalized title  ', 'content' => 'changed', 'expected_version' => 1];
        $path = $this->root().'/'.$d['id'].'/save';
        $a = $this->postJson($path, $payload, ['Idempotency-Key' => 'normalized-title-save'])->assertOk()->json();
        $this->postJson($path, $payload, ['Idempotency-Key' => 'normalized-title-save'])->assertOk()->assertJsonPath('revision.id', $a['revision']['id']);
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->once()->andReturn($disk);
        $this->postJson($this->root(), ['title' => 'Unavailable storage', 'content' => 'must not be admitted'], ['Idempotency-Key' => 'storage-failed-create'])->assertStatus(503);
        $this->within(function () {
            $s = app(Scope::class);
            $this->assertSame(1, $s->table('project_documents', $this->workspace)->count());
            $this->assertSame(1, $s->table('document_storage_accounts', $this->workspace)->value('used_documents'));
        });
    }

    public function test_trashing_origin_conversation_preserves_independent_document_and_knowledge_records(): void
    {
        $m = $this->completedMessage();
        $d = $this->postJson($this->root().'/from-response', ['conversation_id' => $this->conversation, 'message_id' => $m], ['Idempotency-Key' => 'trash-origin-doc-copy'])->assertCreated()->json();
        $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'Independent.txt', 'txt', 'Retained shared evidence', 'knowledge', null));
        $route = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/conversations/'.$this->conversation.'/manage';
        $this->postJson($route, ['action' => 'trash', 'confirmed' => true])->assertOk();
        $this->getJson($this->root().'/'.$d['id'])->assertOk()->assertJsonPath('origin', null);
        $this->get($this->root().'/'.$d['id'].'/revisions/'.$d['revision']['id'].'/export?format=md')->assertOk()->assertDownload();
        $this->within(function () {
            $s = app(Scope::class);
            $this->assertSame(1, $s->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
            $this->assertSame(1, $s->table('ai_messages', $this->workspace)->where('conversation_id', $this->conversation)->count());
            $this->assertNotNull($s->get('ai_projects', $this->workspace, $this->project));
        });
        $this->postJson($route, ['action' => 'restore'])->assertOk();
        $this->getJson($this->root().'/'.$d['id'])->assertOk()->assertJsonPath('origin.conversation_id', $this->conversation);
    }

    /** New parser service must be available; never replace its result with an accepted-PDF fixture. */
    public function test_chat_csv_uses_existing_private_parser_chunks_context_and_explicit_promotion(): void
    {
        $bytes = "\xEF\xBB\xBFname;amount\nSIMULATED;\"1.234,56\"\n";
        $id = $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'SIMULATED-sheet.csv', 'csv', $bytes, 'attachment', $this->conversation));
        $this->within(function () use ($id, $bytes) {
            $source = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('text/csv', $source->mime);
            $this->assertSame('quarantined', $source->status);
            $this->assertSame($bytes, app(Knowledge::class)->download($this->workspace, $this->project, $id, $this->conversation)['bytes']);
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
        });
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($id) {
            $scope = app(Scope::class);
            $source = $scope->get('ai_sources', $this->workspace, $id);
            $this->assertSame('ready', $source->status, $source->coverage);
            $coverage = Scope::decode($source->coverage);
            $this->assertSame('spreadsheet_row_range', $coverage['page_unit']);
            $this->assertFalse($coverage['verified_page_mapping']);
            $this->assertFalse($coverage['spreadsheet_policy']['aggregate_verified']);
            $analysis = app(Knowledge::class)->analysis($this->workspace, $this->project, $this->conversation);
            $this->assertSame($id, $analysis['evidence'][0]['source_version']);
            $reference = $analysis['evidence'][0]['coverage']['spreadsheet_reference'];
            $this->assertSame('CSV', $reference['sheet']);
            $this->assertSame(1, $reference['row_start']);
            $this->assertSame(2, $reference['row_end']);
            $this->assertStringContainsString('"sheet":"CSV"', app(Knowledge::class)->providerContext($analysis['evidence']));
            $this->assertStringContainsString('1.234,56', $analysis['evidence'][0]['text']);
            $this->assertSame(0, $scope->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
            $published = app(Knowledge::class)->promote($this->workspace, $this->project, $this->conversation, $id);
            $this->assertNotSame($id, $published);
            $this->assertSame('knowledge', $scope->get('ai_sources', $this->workspace, $published)->kind);
            $hits = app(Knowledge::class)->retrieve($this->workspace, $this->project, $this->conversation, 'SIMULATED');
            $this->assertNotEmpty($hits);
            $this->assertSame('CSV', $hits[0]['coverage']['spreadsheet_reference']['sheet']);
        });
        try {
            app(TenantContext::class)->run($this->outsider->id, $this->otherTenant, fn () => app(Knowledge::class)->source($this->otherWorkspace, $this->project, $id, $this->conversation));
            $this->fail('Cross-tenant spreadsheet source must not be disclosed.');
        } catch (HttpException|RecordNotFoundException $error) {
            if ($error instanceof HttpException) {
                $this->assertSame(404, $error->getStatusCode());
            } else {
                $this->assertInstanceOf(RecordNotFoundException::class, $error);
            }
        }
        Http::assertNothingSent();
    }

    public function test_chat_spreadsheet_admission_does_not_expand_library_connector_or_knowledge_uploads(): void
    {
        foreach (['csv' => 'name,value', 'xls' => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1SIMULATED quarantine-only", 'xlsx' => "PK\x03\x04SIMULATED quarantine-only"] as $extension => $bytes) {
            foreach (['knowledge', 'library'] as $kind) {
                try {
                    $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'SIMULATED.'.$extension, $extension, $bytes, $kind, null));
                    $this->fail('New spreadsheet upload must remain Chat attachment only.');
                } catch (HttpException $error) {
                    $this->assertSame(422, $error->getStatusCode());
                    $this->assertSame('spreadsheet_chat_attachment_only', $error->getMessage());
                }
            }
        }
        foreach (['xls', 'xlsx'] as $extension) {
            try {
                $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'SIMULATED.'.$extension, $extension, 'not a workbook', 'attachment', $this->conversation));
                $this->fail('Wrong workbook signature must be refused.');
            } catch (HttpException $error) {
                $this->assertSame('spreadsheet_invalid_format', $error->getMessage());
            }
        }
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->count()));
        Http::assertNothingSent();
    }

    public function test_chat_excel_formats_use_real_private_parser_and_revoke_detached_citations(): void
    {
        foreach (['xls', 'xlsx'] as $extension) {
            $bytes = file_get_contents(base_path('tests/Fixtures/spreadsheets/rc-synthetic.'.$extension));
            $id = $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'SIMULATED.'.$extension, $extension, $bytes, 'attachment', $this->conversation));
            (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
            $this->within(function () use ($id, $extension, $bytes) {
                $scope = app(Scope::class);
                $source = $scope->get('ai_sources', $this->workspace, $id);
                $this->assertSame('ready', $source->status, $source->coverage);
                $coverage = Scope::decode($source->coverage);
                $this->assertSame($extension, $coverage['spreadsheet']['format']);
                $this->assertSame('spreadsheet_row_range', $coverage['page_unit']);
                $this->assertFalse($coverage['spreadsheet_policy']['aggregate_verified']);
                $this->assertSame($bytes, app(Knowledge::class)->download($this->workspace, $this->project, $id, $this->conversation)['bytes']);
                $analysis = app(Knowledge::class)->analysis($this->workspace, $this->project, $this->conversation);
                $evidence = array_values(array_filter($analysis['evidence'], fn ($e) => $e['source_version'] === $id));
                $this->assertNotEmpty($evidence);
                $this->assertSame(1, $evidence[0]['coverage']['spreadsheet_reference']['row_start']);
                $text = app(Knowledge::class)->providerContext($evidence);
                $this->assertStringContainsString('no verified aggregate', $text);
                if ($extension === 'xlsx') {
                    $this->assertSame(2, $coverage['spreadsheet']['declared_sheet_count']);
                    $this->assertStringContainsString('Synthetic 1', $text);
                    $this->assertStringContainsString('Synthetic 2', $text);
                    $this->assertStringContainsString('9007199254740993.01', $text);
                } else {
                    $this->assertStringContainsString('1.25', $text);
                    $this->assertSame('unavailable_cached_results_only', $coverage['spreadsheet']['xls_formula_text']);
                }
                $this->assertSame(0, $scope->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
                app(Knowledge::class)->authorizeEvidence($this->workspace, $this->project, $this->conversation, $evidence);
                app(Knowledge::class)->detach($this->workspace, $this->project, $this->conversation, $id);
                try {
                    app(Knowledge::class)->authorizeEvidence($this->workspace, $this->project, $this->conversation, $evidence);
                    $this->fail('Detached spreadsheet citations must be denied.');
                } catch (HttpException $error) {
                    $this->assertSame(404, $error->getStatusCode());
                }
            });
        }
        Http::assertNothingSent();
    }

    public function test_partial_chat_spreadsheet_preparation_blocks_full_analysis(): void
    {
        $bytes = "name;amount\n".str_repeat("SIMULATED;1\n", 10002);
        $id = $this->within(fn () => app(Knowledge::class)->store($this->workspace, $this->project, 'SIMULATED-partial.csv', 'csv', $bytes, 'attachment', $this->conversation));
        (new ParseAISource($this->owner->id, $this->tenant, $this->workspace, $id))->handle(app(TenantContext::class), app(Scope::class));
        $this->within(function () use ($id, $bytes) {
            $source = app(Scope::class)->get('ai_sources', $this->workspace, $id);
            $this->assertSame('partial', $source->status, $source->coverage);
            $coverage = Scope::decode($source->coverage);
            $this->assertNotEmpty($coverage['reason']);
            $this->assertFalse($coverage['spreadsheet']['complete_cell_extraction']);
            $this->assertFalse($coverage['spreadsheet_policy']['aggregate_verified']);
            $this->assertSame($bytes, app(Knowledge::class)->download($this->workspace, $this->project, $id, $this->conversation)['bytes']);
            try {
                app(Knowledge::class)->analysis($this->workspace, $this->project, $this->conversation);
                $this->fail('Partial spreadsheet extraction must not be supplied as complete analysis.');
            } catch (HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
                $this->assertSame('document_extraction_incomplete_split_or_replace', $error->getMessage());
            }
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
        });
        Http::assertNothingSent();
    }
}
