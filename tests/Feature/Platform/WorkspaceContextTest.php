<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Provider;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\AI\WorkspaceContext;
use App\Platform\AI\WorkspaceInheritance;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WorkspaceContextTest extends TestCase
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

    private function sections(string $marker = 'SYNTHETIC-WORKSPACE-INSTRUCTION'): array
    {
        return ['schema_version' => 1, 'sections' => [
            ['id' => 'writing', 'title' => 'Writing', 'kind' => 'instructions', 'visibility' => 'workspace_members', 'text' => $marker],
            ['id' => 'organization', 'title' => 'Organization', 'kind' => 'factual', 'visibility' => 'workspace_members', 'text' => 'SYNTHETIC-UNVERIFIED-ORGANIZATION'],
            ['id' => 'restricted', 'title' => 'Restricted', 'kind' => 'factual', 'visibility' => 'administrators', 'text' => 'SYNTHETIC-ADMIN-ONLY'],
        ]];
    }

    private function change(string $action, ?array $configuration = null, ?string $key = null): array
    {
        $c = app(WorkspaceContext::class);
        $v = $c->view($this->w, true);

        return $c->mutate($this->w, $action, ['expected_revision' => $v['revision'], 'expected_draft' => $v['draft']['lock_version'], ...($configuration === null ? [] : ['configuration' => $configuration])], $key ?? (string) Str::uuid());
    }

    private function activate(): string
    {
        $this->change('save', $this->sections());

        return $this->change('activate')['version_id'];
    }

    private function optIn(string $version): array
    {
        $p = app(Scope::class)->get('ai_projects', $this->w, $this->project);

        return app(WorkspaceInheritance::class)->configure($this->w, $this->project, $p->published_profile, ['enabled' => true, 'version_id' => $version, 'instruction_sections' => ['writing'], 'factual_sections' => ['organization']], (string) Str::uuid());
    }

    private function submit(): string
    {
        return $this->within(fn () => app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'model' => 'synthetic-context-model', 'input' => 'Bounded synthetic task', 'web_search' => false], (string) Str::uuid())->id);
    }

    public function test_concurrent_draft_writers_have_one_winner_and_one_conflict(): void
    {
        $v = $this->within(fn () => app(WorkspaceContext::class)->view($this->w, true));
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $children = [];
        foreach (['Tab A', 'Tab B'] as $marker) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    $this->within(fn () => app(WorkspaceContext::class)->mutate($this->w, 'save', ['expected_revision' => $v['revision'], 'expected_draft' => $v['draft']['lock_version'], 'configuration' => $this->sections($marker)], (string) Str::uuid()));
                    exit(0);
                } catch (HttpException $e) {
                    exit($e->getStatusCode() === 409 ? 49 : 99);
                } catch (\Throwable) {
                    exit(98);
                }
            }
            $children[] = $pid;
        }
        $codes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wexitstatus($status);
        }
        sort($codes);
        $this->assertSame([0, 49], $codes);
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->within(function () {
            $this->assertSame(1, app(Scope::class)->table('ai_workspace_context_versions', $this->w)->count());
            $v = app(WorkspaceContext::class)->view($this->w, true);
            $this->assertSame(2, $v['draft']['lock_version']);
            $this->assertContains($v['draft']['configuration']['sections'][0]['text'], ['Tab A', 'Tab B']);
        });
    }

    public function test_cross_workspace_and_tenant_version_paths_and_private_drafts_are_denied(): void
    {
        $otherW = (string) Str::uuid();
        $otherT = (string) Str::uuid();
        DB::connection('migrator')->table('workspaces')->insert(['id' => $otherW, 'tenant_id' => $this->tenant, 'name' => 'Other synthetic workspace']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $otherW, 'user_id' => $this->owner->id]);
        $foreign = $this->within(function () use ($otherW) {
            $original = $this->w;
            $this->w = $otherW;
            try {
                return $this->activate();
            } finally {
                $this->w = $original;
            }
        });
        $draft = $this->within(fn () => $this->change('save', $this->sections()));
        $base = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/workspace-context';
        $this->getJson($base.'/versions/'.$foreign)->assertNotFound();
        $this->getJson($base.'/versions/'.$draft['version_id'])->assertNotFound();
        DB::connection('migrator')->table('tenants')->insert(['id' => $otherT, 'name' => 'Foreign tenant']);
        $this->getJson('/tenants/'.$otherT.'/workspaces/'.$this->w.'/workspace-context')->assertForbidden();
    }

    public function test_digest_and_schema_failures_and_unknown_snapshot_versions_fail_closed(): void
    {
        $this->within(function () {
            $c = app(WorkspaceContext::class);
            $v = $this->activate();
            $this->optIn($v);
            $profile = app(Scope::class)->get('ai_profiles', $this->w, app(Scope::class)->get('ai_projects', $this->w, $this->project)->published_profile);
            $configuration = app(Profiles::class)->configuration($profile);
            $selected = $c->select($this->w, $configuration);
            try {
                $c->assertSnapshot($this->w, ['configuration' => $configuration, 'workspace_context' => [...$selected['manifest'], 'schema_version' => 999]]);
                $this->fail();
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $row = app(Scope::class)->get('ai_workspace_context_versions', $this->w, $v);
            $id = app(Scope::class)->insert('ai_workspace_context_versions', $this->w, ['context_id' => $row->context_id, 'created_by' => $this->owner->id, 'number' => 50, 'schema_version' => 1, 'content' => Crypt::encryptString(Scope::json($this->sections())), 'digest' => str_repeat('0', 64)]);
            app(Scope::class)->insert('ai_workspace_context_events', $this->w, ['context_id' => $row->context_id, 'created_by' => $this->owner->id, 'version_id' => $id, 'action' => 'activated', 'revision' => 2]);
            try {
                $c->version($this->w, $id);
                $this->fail();
            } catch (HttpException $e) {
                $this->assertSame('workspace_context_integrity_failed', $e->getMessage());
            }
        });
    }

    public function test_private_draft_is_encrypted_immutable_idempotent_and_only_activation_makes_it_readable(): void
    {
        $page = $this->get('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/workspace-context/manage')->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->within(function () {
            $c = app(WorkspaceContext::class);
            $v = $c->view($this->w, true);
            $data = ['expected_revision' => $v['revision'], 'expected_draft' => $v['draft']['lock_version'], 'configuration' => $this->sections()];
            $key = (string) Str::uuid();
            $saved = $c->mutate($this->w, 'save', $data, $key);
            $row = app(Scope::class)->get('ai_workspace_context_versions', $this->w, $saved['version_id']);
            $this->assertStringNotContainsString('SYNTHETIC-WORKSPACE-INSTRUCTION', $row->content);
            $this->assertSame($row->digest, hash('sha256', Crypt::decryptString($row->content)));
            $this->assertNull($c->view($this->w)['active']);
            $this->assertEquals($saved, $c->mutate($this->w, 'save', $data, $key));
            $this->assertSame(1, app(Scope::class)->table('ai_workspace_context_versions', $this->w)->count());
            try {
                DB::transaction(fn () => app(Scope::class)->table('ai_workspace_context_versions', $this->w)->where('id', $row->id)->update(['digest' => str_repeat('0', 64)]));
                $this->fail('Immutable version changed');
            } catch (QueryException) {
            }
            $this->change('activate');
            $this->assertSame($row->id, $c->view($this->w)['active']['id']);
            $this->assertSame('SYNTHETIC-WORKSPACE-INSTRUCTION', $c->version($this->w, $row->id)['sections'][0]['text']);
            // A delayed accepted save is a receipt, never a rewrite of the newer active state.
            $this->assertEquals($saved, $c->mutate($this->w, 'save', $data, $key));
            $this->assertSame($row->id, $c->view($this->w)['active_version_id']);
        });
        Http::assertNothingSent();
    }

    public function test_stale_tabs_and_stale_activation_are_explicit_conflicts(): void
    {
        $this->within(function () {
            $c = app(WorkspaceContext::class);
            $before = $c->view($this->w, true);
            $this->change('save', $this->sections());
            try {
                $c->mutate($this->w, 'save', ['expected_revision' => $before['revision'], 'expected_draft' => $before['draft']['lock_version'], 'configuration' => $this->sections('Stale')], (string) Str::uuid());
                $this->fail();
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
            $this->change('activate');
            $current = $c->view($this->w, true);
            $this->assertSame('SYNTHETIC-WORKSPACE-INSTRUCTION', $current['draft']['configuration']['sections'][0]['text']);
            try {
                $c->mutate($this->w, 'deactivate', ['expected_revision' => 1, 'expected_draft' => $current['draft']['lock_version']], (string) Str::uuid());
                $this->fail();
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        });
    }

    public function test_profiles_default_off_and_pinned_selection_survives_new_active_version_without_substitution(): void
    {
        $this->within(function () {
            $s = app(Scope::class);
            $profiles = app(Profiles::class);
            $old = $profiles->configuration($s->get('ai_profiles', $this->w, $s->get('ai_projects', $this->w, $this->project)->published_profile));
            $this->assertArrayNotHasKey('workspace_context', $old);
            $this->assertNull(app(WorkspaceContext::class)->select($this->w, $old)['manifest']);
            $version = $this->activate();
            $this->assertTrue($this->optIn($version)['activated']);
            $current = $profiles->configuration($s->get('ai_profiles', $this->w, $s->get('ai_projects', $this->w, $this->project)->published_profile));
            $this->assertSame($old['instructions'], $current['instructions']);
            $this->assertSame($old['identity'], $current['identity']);
            $this->change('save', $this->sections('NEW-VERSION-ONLY'));
            $this->change('activate');
            $selection = app(WorkspaceContext::class)->select($this->w, $current);
            $this->assertSame($version, $selection['manifest']['version_id']);
            $this->assertStringNotContainsString('NEW-VERSION-ONLY', $selection['instructions']);
            $this->assertStringNotContainsString('SYNTHETIC-ADMIN-ONLY', $selection['factual']);
            $this->assertSame(1, substr_count($selection['instructions'], 'SYNTHETIC-WORKSPACE-INSTRUCTION'));
        });
    }

    public function test_members_cannot_edit_even_as_workspace_admin_and_only_permitted_activated_sections_are_readable(): void
    {
        $version = $this->within(fn () => $this->activate());
        $this->within(fn () => $this->change('save', $this->sections('PRIVATE-UNACTIVATED')));
        DB::connection('migrator')->table('workspace_memberships')->where('user_id', $this->member->id)->update(['role' => 'admin']);
        $this->actingAs($this->member);
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/workspace-context';
        $this->getJson($url)->assertOk()->assertDontSee('SYNTHETIC-ADMIN-ONLY')->assertDontSee('PRIVATE-UNACTIVATED');
        $this->getJson($url.'/manage')->assertForbidden();
        $this->postJson($url, ['action' => 'deactivate', 'expected_revision' => 2, 'expected_draft' => 1])->assertForbidden();
        $this->getJson($url.'/versions/'.$version)->assertOk()->assertJsonCount(2, 'sections');
    }

    public function test_reader_inheritance_view_is_selected_read_only_and_never_contains_private_drafts(): void
    {
        $this->within(fn () => $this->optIn($this->activate()));
        $this->within(fn () => $this->change('save', $this->sections('PRIVATE-UNACTIVATED')));
        $this->actingAs($this->member);
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project.'/inherited-context';
        $this->getJson($url)->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('can_edit', false)->assertJsonCount(2, 'sections')->assertDontSee('SYNTHETIC-ADMIN-ONLY')->assertDontSee('PRIVATE-UNACTIVATED')->assertDontSee('draft');
        $this->postJson($url, ['enabled' => true])->assertStatus(405);
        $this->getJson(str_replace($this->project, (string) Str::uuid(), $url))->assertNotFound();
        $this->actingAs($this->owner);
        $other = $this->within(fn () => app(Profiles::class)->create($this->w, 'Synthetic no inheritance', 'writing'));
        $this->getJson(str_replace($this->project, $other, $url))->assertOk()->assertJsonPath('enabled', false)->assertJsonCount(0, 'sections');
        Http::assertNothingSent();
    }

    public function test_manager_can_opt_in_but_cannot_write_workspace_or_override_configuration(): void
    {
        $version = $this->within(function () {
            app(ProjectAccess::class)->grantManager($this->w, $this->project, $this->member->id, true);

            return $this->activate();
        });
        $this->actingAs($this->member);
        $this->within(fn () => $this->assertTrue($this->optIn($version)['activated']));
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project.'/workspace-inheritance';
        $this->getJson($url)->assertOk();
        $this->postJson($url, ['expected_profile_id' => (string) Str::uuid(), 'selection' => ['enabled' => false, 'version_id' => null, 'instruction_sections' => [], 'factual_sections' => []], 'core_entitlement' => 'invented'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_cross_workspace_and_unknown_or_misclassified_sections_fail_closed(): void
    {
        $this->within(function () {
            $version = $this->activate();
            foreach ([(string) Str::uuid(), $version] as $id) {
                $config = ['workspace_context' => ['enabled' => true, 'version_id' => $id, 'instruction_sections' => ['organization'], 'factual_sections' => []]];
                try {
                    app(WorkspaceContext::class)->select($this->w, $config);
                    $this->fail();
                } catch (ModelNotFoundException|RecordNotFoundException|HttpException $e) {
                    $this->assertTrue(true);
                }
            }
        });
    }

    public function test_snapshot_freezes_selection_facts_are_not_instructions_and_replay_does_not_dispatch(): void
    {
        $version = $this->within(function () {
            $id = $this->activate();
            $this->optIn($id);

            return $id;
        });
        $id = $this->submit();
        $this->within(function () use ($id, $version) {
            $r = app(Scope::class)->get('ai_runs', $this->w, $id);
            $f = Scope::decode(Crypt::decryptString($r->snapshot));
            $this->assertSame($version, $f['workspace_context']['version_id']);
            $this->assertSame(4, $f['evidence_integrity']['version']);
            $this->assertSame(3, $f['runtime_manifest']['version']);
            $this->assertSame(1, substr_count($f['request']['instructions'], 'SYNTHETIC-WORKSPACE-INSTRUCTION'));
            $this->assertStringNotContainsString('SYNTHETIC-UNVERIFIED-ORGANIZATION', $f['request']['instructions']);
            $this->assertStringContainsString('SYNTHETIC-UNVERIFIED-ORGANIZATION', Scope::json($f['request']['messages']));
            $this->assertSame(0, $f['evidence_integrity']['authorized_source_count']);
            $this->assertNull($f['core']);
            $this->assertGreaterThan(0, $f['limits']['context_budget']['components']['workspace_instruction_bytes']);
            app(WorkspaceContext::class)->assertSnapshot($this->w, $f);
        });
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/runs/'.$id.'/events';
        $this->get($url)->assertOk();
        $this->get($url)->assertOk();
        Http::assertNothingSent();
    }

    public function test_activated_workspace_context_does_not_change_a_legacy_opted_out_request(): void
    {
        $first = $this->submit();
        $this->within(function () {
            $this->activate();
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Second synthetic conversation']);
        });
        $second = $this->submit();
        $this->within(function () use ($first, $second) {
            $s = app(Scope::class);
            $a = Scope::decode(Crypt::decryptString($s->get('ai_runs', $this->w, $first)->snapshot));
            $b = Scope::decode(Crypt::decryptString($s->get('ai_runs', $this->w, $second)->snapshot));
            $this->assertSame($a['request'], $b['request']);
            $this->assertSame($a['effective_instruction_sha256'], $b['effective_instruction_sha256']);
            $this->assertSame($a['runtime_manifest'], $b['runtime_manifest']);
            $this->assertNull($b['workspace_context']);
            $this->assertSame(4, $b['evidence_integrity']['version']);
        });
        Http::assertNothingSent();
    }

    public function test_inheritance_preserves_authorized_skills_knowledge_and_only_its_conversation_history(): void
    {
        Storage::fake('local');
        $this->within(function () {
            $s = app(Scope::class);
            $profiles = app(Profiles::class);
            $skill = $profiles->package($this->w, ['name' => 'Synthetic declarative skill', 'kind' => 'skill', 'version' => '1.0.0', 'instructions' => 'SYNTHETIC-SKILL-PRESERVED', 'references' => []]);
            $profiles->publish($this->w, $this->project, $profiles->advanced($this->w, $this->project, [...$profiles->template('writing'), 'skills' => [$skill]]));
            $s->insert('ai_messages', $this->w, ['conversation_id' => $this->conversation, 'role' => 'user', 'content' => 'SYNTHETIC-SAME-CONVERSATION-HISTORY']);
            $foreign = $s->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Other synthetic history']);
            $s->insert('ai_messages', $this->w, ['conversation_id' => $foreign, 'role' => 'user', 'content' => 'SYNTHETIC-OTHER-CONVERSATION-MUST-NOT-LEAK']);
            $text = 'Bounded synthetic task source fact 42.';
            $object = $this->tenant.'/'.$this->w.'/sources/context-fixture.bin';
            Storage::disk('local')->put($object, $text);
            $source = $s->insert('ai_sources', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'name' => 'Synthetic knowledge.txt', 'kind' => 'knowledge', 'mime' => 'text/plain', 'checksum' => hash('sha256', $text), 'status' => 'ready', 'coverage' => Scope::json(['pages' => 1, 'characters' => strlen($text)]), 'object_key' => $object]);
            $s->insert('ai_chunks', $this->w, ['project_id' => $this->project, 'source_id' => $source, 'page' => 1, 'position' => 0, 'content' => $text, 'checksum' => hash('sha256', $text)]);
            $this->optIn($this->activate());
        });
        $id = $this->submit();
        $this->within(function () use ($id) {
            $f = Scope::decode(Crypt::decryptString(app(Scope::class)->get('ai_runs', $this->w, $id)->snapshot));
            $this->assertSame(1, substr_count($f['request']['instructions'], 'SYNTHETIC-SKILL-PRESERVED'));
            $this->assertSame(1, substr_count($f['request']['instructions'], 'SYNTHETIC-WORKSPACE-INSTRUCTION'));
            $messages = Scope::json($f['request']['messages']);
            $this->assertStringContainsString('SYNTHETIC-SAME-CONVERSATION-HISTORY', $messages);
            $this->assertStringNotContainsString('SYNTHETIC-OTHER-CONVERSATION-MUST-NOT-LEAK', $messages);
            $this->assertStringContainsString('Bounded synthetic task source fact 42.', $messages);
            $this->assertStringNotContainsString('Bounded synthetic task source fact 42.', $f['request']['instructions']);
            $this->assertSame(1, $f['evidence_integrity']['authorized_source_count']);
            $this->assertSame(1, $f['history_message_count']);
            $this->assertGreaterThan(0, $f['limits']['context_budget']['components']['declarative_package_bytes']);
        });
        Http::assertNothingSent();
    }

    public function test_stop_of_a_context_run_remains_idempotent_and_replay_never_dispatches(): void
    {
        $this->within(fn () => $this->optIn($this->activate()));
        $id = $this->submit();
        $spy = new ContextProvider;
        app()->instance(Provider::class, $spy);
        $this->within(function () use ($id) {
            app(Runtime::class)->cancel($this->w, $id);
            app(Runtime::class)->cancel($this->w, $id);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame(0, $spy->calls);
        $this->within(function () use ($id) {
            $this->assertSame('cancelled', app(Scope::class)->get('ai_runs', $this->w, $id)->state);
            $this->assertSame(0, app(Scope::class)->table('ai_usage', $this->w)->where('run_id', $id)->count());
        });
        $this->get('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/runs/'.$id.'/events')->assertOk();
    }

    public function test_queued_deactivated_context_refuses_before_provider_and_keeps_historical_snapshot(): void
    {
        $this->within(function () {
            $this->optIn($this->activate());
        });
        $id = $this->submit();
        $before = $this->within(fn () => app(Scope::class)->get('ai_runs', $this->w, $id)->snapshot_digest);
        $this->within(fn () => $this->change('deactivate'));
        $spy = new ContextProvider;
        app()->instance(Provider::class, $spy);
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->assertSame(0, $spy->calls);
        $this->within(function () use ($id, $before) {
            $r = app(Scope::class)->get('ai_runs', $this->w, $id);
            $this->assertSame($before, $r->snapshot_digest);
            $this->assertSame('failed', $r->state);
            $this->assertSame(0, app(Scope::class)->table('ai_attempts', $this->w)->where('run_id', $id)->count());
        });
        $this->get('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/runs/'.$id.'/events')->assertOk();
    }

    public function test_missing_workspace_membership_blocks_frozen_context_and_budget_overflow_never_dispatches(): void
    {
        $this->within(function () {
            $this->change('save', $this->sections(str_repeat('bounded ', 4000)));
            $v = $this->change('activate');
            $result = $this->optIn($v['version_id']);
            $this->assertFalse($result['activated']);
            $this->assertArrayHasKey('draft_profile_id', $result);
        });
        $this->within(function () {
            $v = $this->activate();
            $this->optIn($v);
            $config = app(Profiles::class)->configuration(app(Scope::class)->get('ai_profiles', $this->w, app(Scope::class)->get('ai_projects', $this->w, $this->project)->published_profile));
            $manifest = app(WorkspaceContext::class)->select($this->w, $config)['manifest'];
            DB::table('workspace_memberships')->where('workspace_id', $this->w)->where('user_id', $this->owner->id)->update(['access_status' => 'suspended']);
            try {
                app(WorkspaceContext::class)->select($this->w, $config);
                $this->fail();
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
            $this->assertSame(1, $manifest['schema_version']);
        });
        Http::assertNothingSent();
    }
}

final class ContextProvider implements Provider
{
    public int $calls = 0;

    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        $this->calls++;

        return ['outcome' => 'completed', 'response_id' => 'synthetic-context', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1], 'calls' => [], 'continuation' => 'W10='];
    }
}
