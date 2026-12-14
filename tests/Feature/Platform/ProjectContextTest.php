<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProjectContext;
use App\Platform\AI\Scope;
use App\Platform\Documents\Library;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectContextTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $member;

    private string $tenant;

    private string $w;

    private string $project;

    private string $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->w = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'Synthetic workspace']);
        foreach ([$this->owner, $this->member] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $u->id]);
        }
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->w, 'Synthetic context project', 'writing');
            app(Participation::class)->grant($this->w, $this->project, $this->member->id, 'member');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Synthetic']);
            app(Credentials::class)->write($this->w, 'synthetic-context-credential', [['id' => 'synthetic-context-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 100]], true);
            app(Scope::class)->table('ai_credentials', $this->w)->update(['verified_at' => now()]);
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $f): mixed
    {
        return app(TenantContext::class)->run(auth()->id(), $this->tenant, $f);
    }

    private function config(string $text = 'SYNTHETIC-UNVERIFIED-PROJECT'): array
    {
        return ['schema_version' => 1, 'sections' => [['id' => 'purpose', 'title' => 'Purpose', 'kind' => 'purpose', 'visibility' => 'project_members', 'text' => $text, 'references' => []], ['id' => 'restricted', 'title' => 'Restricted', 'kind' => 'constraints', 'visibility' => 'managers', 'text' => 'SYNTHETIC-MANAGER-ONLY', 'references' => []]]];
    }

    private function change(string $action, ?array $configuration = null): array
    {
        $c = app(ProjectContext::class);
        $v = $c->view($this->w, $this->project);

        return $c->mutate($this->w, $this->project, $action, ['expected_revision' => $v['revision'], 'expected_draft' => $v['draft']['id'] ?? null, ...($configuration === null ? [] : ['configuration' => $configuration])], (string) Str::uuid());
    }

    public function test_project_context_versions_drafts_conflict_privacy_and_idempotency(): void
    {
        $this->within(function () {
            $c = app(ProjectContext::class);
            $d = ['expected_revision' => 1, 'expected_draft' => null, 'configuration' => $this->config()];
            $key = (string) Str::uuid();
            $saved = $c->mutate($this->w, $this->project, 'save', $d, $key);
            $this->assertSame($saved, $c->mutate($this->w, $this->project, 'save', $d, $key));
            $this->assertNull($c->select($this->w, $this->project)['manifest']);
            $this->change('activate');
            $old = $c->select($this->w, $this->project);
            $this->change('reload');
            $this->change('save', $this->config('NEW-SYNTHETIC-FACT'));
            $this->change('activate');
            $this->assertSame($old, $c->select($this->w, $this->project, $old['manifest']));
            $this->assertStringContainsString('NEW-SYNTHETIC-FACT', $c->select($this->w, $this->project)['factual']);
            $this->assertStringNotContainsString('SYNTHETIC-UNVERIFIED', DB::table('ai_project_context_versions')->first()->content);
            try {
                $c->mutate($this->w, $this->project, 'save', $d, (string) Str::uuid());
                $this->fail('stale tab');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        });
        $this->actingAs($this->member);
        $this->within(function () {
            $c = app(ProjectContext::class);
            $view = $c->view($this->w, $this->project);
            $this->assertFalse($view['can_edit']);
            $this->assertNull($view['draft']);
            $this->assertCount(1, $view['active']['sections']);
            try {
                $this->change('deactivate');
                $this->fail('member write');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        });
    }

    public function test_factual_context_is_separate_frozen_and_live_deactivation_blocks_queued_use(): void
    {
        $this->within(function () {
            $this->change('save', $this->config());
            $this->change('activate');
            $gateway = app(Gateway::class);
            $submitted = $gateway->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic project question', 'model' => 'synthetic-context-model'], (string) Str::uuid());
            $id = $submitted->id;
            $r = app(Scope::class)->get('ai_runs', $this->w, $id);
            $plain = Crypt::decryptString($r->snapshot);
            $f = Scope::decode($plain);
            $this->assertNotNull($f['project_context']);
            $this->assertSame(4, $f['evidence_integrity']['version']);
            $this->assertSame(3, $f['runtime_manifest']['version']);
            $this->assertSame(0, $f['evidence_integrity']['authorized_source_count']);
            $this->assertStringNotContainsString('SYNTHETIC-UNVERIFIED-PROJECT', $f['request']['instructions']);
            $this->assertSame(1, substr_count(Scope::json($f['request']['messages']), 'SYNTHETIC-UNVERIFIED-PROJECT'));
            app(ProjectContext::class)->assertSnapshot($this->w, $this->project, $f);
            $this->change('deactivate');
            try {
                app(ProjectContext::class)->assertSnapshot($this->w, $this->project, $f);
                $this->fail('inactive');
            } catch (HttpException $e) {
                $this->assertSame('project_context_inactive', $e->getMessage());
            }
            $this->assertSame($plain, Crypt::decryptString(app(Scope::class)->get('ai_runs', $this->w, $id)->snapshot));
            $this->assertSame(0, app(Scope::class)->table('ai_attempts', $this->w)->count());
        });
    }

    public function test_project_context_references_require_shared_live_same_project_revision(): void
    {
        $this->within(function () {
            $library = app(Library::class);
            $doc = $library->create($this->w, $this->project, ['title' => 'Synthetic reference', 'content' => 'SYNTHETIC ONLY', 'visibility' => 'private'], (string) Str::uuid());
            $v = $library->view($this->w, $this->project, $doc['id']);
            $config = $this->config();
            $config['sections'][0]['references'] = [['document_id' => $doc['id'], 'revision_id' => $v['selected_revision']['id']]];
            try {
                $this->change('save', $config);
                $this->fail('private shared ref');
            } catch (HttpException $e) {
                $this->assertSame('context_reference_requires_shared_document', $e->getMessage());
            }
        });
    }

    public function test_revoked_reference_blocks_new_use_but_keeps_remediation_and_history_available(): void
    {
        $this->within(function () {
            $library = app(Library::class);
            $doc = $library->create($this->w, $this->project, ['title' => 'Synthetic shared reference', 'content' => 'SYNTHETIC ONLY', 'visibility' => 'project'], (string) Str::uuid());
            $config = $this->config();
            $config['sections'][0]['references'] = [['document_id' => $doc['id'], 'revision_id' => $doc['selected_revision']['id']]];
            $this->change('save', $config);
            $activated = $this->change('activate');
            $old = app(ProjectContext::class)->select($this->w, $this->project);
            $library->organize($this->w, $this->project, $doc['id'], $doc['lock_version'], ['trash' => true]);
            $view = app(ProjectContext::class)->view($this->w, $this->project);
            $this->assertSame('', $view['active']['sections'][0]['text']);
            $this->assertSame(['purpose'], $view['active']['unavailable_sections']);
            $this->assertSame('', $view['draft']['configuration']['sections'][0]['text']);
            try {
                app(ProjectContext::class)->select($this->w, $this->project, $old['manifest']);
                $this->fail('source withdrawn');
            } catch (HttpException $e) {
                $this->assertSame('project_context_source_unavailable', $e->getMessage());
            }
            $this->change('deactivate');
            $this->assertNull(app(ProjectContext::class)->select($this->w, $this->project)['manifest']);
            $this->assertSame($activated['version_id'], $view['active_version_id']);
        });
    }
}
