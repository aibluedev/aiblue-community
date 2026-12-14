<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Memories;
use App\Platform\AI\Profiles;
use App\Platform\AI\Runtime;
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

class MemoriesTest extends TestCase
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
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic memory tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'Synthetic memory workspace']);
        foreach ([$this->owner, $this->member] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $u->id]);
        }
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->w, 'Synthetic memory project', 'writing');
            app(Participation::class)->grant($this->w, $this->project, $this->member->id, 'member');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Synthetic']);
            app(Credentials::class)->write($this->w, 'synthetic-memory-credential', [['id' => 'synthetic-memory-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 100]], true);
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

    private function remember(string $scope = 'personal', string $text = 'SYNTHETIC amber launch preference'): array
    {
        $m = app(Memories::class);
        $r = $m->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => $scope, 'consent' => true, 'title' => 'Synthetic amber', 'text' => $text, 'source' => ['kind' => 'manual'], 'expires_at' => null], (string) Str::uuid());

        return $m->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => $scope, 'consent' => true, 'expires_at' => null], (string) Str::uuid());
    }

    private function enable(bool $personal = true, bool $project = true, bool $workspace = true): void
    {
        $m = app(Memories::class);
        $v = $m->preferences($this->w, $this->project);
        $m->configure($this->w, $this->project, ['personal' => $personal, 'project' => $project, 'workspace' => $workspace, 'revision' => $v['revision']]);
    }

    public function test_paginated_memory_filter_never_exposes_other_users_private_records(): void
    {
        $this->within(function () {
            for ($i = 0; $i < 103; $i++) {
                $this->remember('personal', 'Synthetic private memory '.$i);
            }
            $this->remember('project', 'Synthetic project-shared memory');
            $this->remember('workspace', 'Synthetic workspace-shared memory');
        });
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project.'/memories';
        $queries = 0;
        $tracking = true;
        DB::listen(function () use (&$queries, &$tracking) {
            if ($tracking) {
                $queries++;
            }
        });
        $first = $this->getJson($url.'?scope=personal')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        $tracking = false;
        $this->assertLessThan(350, $queries, 'Manual-memory listing must not repeat version/history/permission queries for every record.');
        $this->assertCount(50, $first['items']);
        $this->assertIsInt($first['next_offset']);
        $second = $this->getJson($url.'?scope=personal&offset='.$first['next_offset'])->assertOk()->json();
        $this->assertCount(50, $second['items']);
        $this->assertIsInt($second['next_offset']);
        $third = $this->getJson($url.'?scope=personal&offset='.$second['next_offset'])->assertOk()->json();
        $this->assertCount(3, $third['items']);
        $this->assertNull($third['next_offset']);
        $this->assertCount(103, array_unique(array_column([...$first['items'], ...$second['items'], ...$third['items']], 'id')));
        $this->getJson($url.'?scope=project')->assertOk()->assertJsonCount(1, 'items');
        $this->getJson($url.'?scope=invalid')->assertStatus(422);
        $this->getJson($url.'?offset=1000001')->assertStatus(422);
        $this->actingAs($this->member);
        $this->getJson($url.'?scope=personal')->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('next_offset', null);
        $shared = $this->getJson($url)->assertOk()->assertJsonCount(2, 'items')->json('items');
        $this->assertFalse($shared[0]['can_edit']);
        $this->assertFalse($shared[1]['can_edit']);
        $this->actingAs($this->owner);
        $secondProject = $this->within(fn () => app(Profiles::class)->create($this->w, 'Synthetic second project', 'writing'));
        $otherUrl = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$secondProject.'/memories';
        $this->getJson($otherUrl.'?scope=personal')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson($otherUrl.'?scope=project')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson($otherUrl.'?scope=workspace')->assertOk()->assertJsonCount(1, 'items');
        Http::assertNothingSent();
    }

    public function test_listing_rechecks_management_rights_before_returning_batched_private_history(): void
    {
        $this->within(fn () => $this->remember('project'));
        $changed = false;
        DB::listen(function ($query) use (&$changed) {
            if (! $changed && str_contains($query->sql, 'DISTINCT ON (memory_id)')) {
                $changed = true;
                DB::connection('migrator')->table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->owner->id)->update(['role' => 'member']);
            }
        });
        $this->within(function () {
            try {
                app(Memories::class)->view($this->w, $this->project);
                $this->fail('Revoked management must not receive a stale private-history result.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        });
        $this->assertTrue($changed);
        Http::assertNothingSent();
    }

    public function test_memory_explicit_approval_opt_in_lexical_selection_forget_and_encrypted_versions(): void
    {
        $this->within(function () {
            $m = app(Memories::class);
            $r = $this->remember();
            $this->assertSame([], $m->select($this->w, $this->project, 'amber')['manifest']['records']);
            $this->enable();
            $selection = $m->select($this->w, $this->project, 'amber');
            $this->assertCount(1, $selection['manifest']['records']);
            $this->assertSame([], $m->select($this->w, $this->project, 'unmatchedxyz')['manifest']['records']);
            $stored = app(Scope::class)->get('ai_memory_versions', $this->w, $r['version_id']);
            foreach (['content', 'search_terms', 'search'] as $field) {
                $this->assertStringNotContainsString('amber', $stored->$field);
            }
            $d = ['action' => 'forget', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => 'personal', 'consent' => true, 'expires_at' => null];
            $key = (string) Str::uuid();
            $forgot = $m->mutate($this->w, $this->project, $d, $key);
            $this->assertEquals($forgot, $m->mutate($this->w, $this->project, $d, $key));
            $this->assertSame([], $m->select($this->w, $this->project, 'amber')['manifest']['records']);
            $this->assertSame(1, app(Scope::class)->table('ai_memory_versions', $this->w)->count());
            try {
                $m->select($this->w, $this->project, '', $selection['manifest']);
                $this->fail('forgotten');
            } catch (HttpException $e) {
                $this->assertSame('memory_no_longer_available', $e->getMessage());
            }
            try {
                $m->mutate($this->w, $this->project, $d, (string) Str::uuid());
                $this->fail('stale update');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        });
        Http::assertNothingSent();
    }

    public function test_personal_isolation_shared_authority_project_scope_and_source_boundaries(): void
    {
        $private = $this->within(fn () => $this->remember());
        $this->within(fn () => $this->remember('project', 'Project amber'));
        $this->within(fn () => $this->remember('workspace', 'Workspace amber'));
        $this->actingAs($this->member);
        $this->within(function () use ($private) {
            $m = app(Memories::class);
            $this->enable();
            $v = $m->view($this->w, $this->project);
            $this->assertCount(2, $v['items']);
            $this->assertCount(2, $m->select($this->w, $this->project, 'amber')['manifest']['records']);
            $this->assertSame(0, app(Scope::class)->table('ai_memories', $this->w)->where('id', $private['memory_id'])->count());
            foreach (['project', 'workspace'] as $scope) {
                try {
                    $this->remember($scope);
                    $this->fail('shared permission');
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode());
                }
            }
            $this->remember('personal', 'member amber');
            $this->assertCount(3, $m->select($this->w, $this->project, 'amber')['manifest']['records']);
        });
        $this->actingAs($this->owner);
        $this->within(function () {
            $other = app(Profiles::class)->create($this->w, 'Another synthetic project', 'writing');
            $m = app(Memories::class);
            $m->configure($this->w, $other, ['personal' => true, 'project' => true, 'workspace' => false, 'revision' => 1]);
            $this->assertSame([], $m->select($this->w, $other, 'amber')['manifest']['records']);
        });
    }

    public function test_memory_selected_versions_are_frozen_and_scope_revocation_blocks_before_transport(): void
    {
        $id = $this->within(function () {
            $this->remember();
            $this->enable();

            return app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'amber plan', 'model' => 'synthetic-memory-model'], (string) Str::uuid())->id;
        });
        $f = $this->within(fn () => Scope::decode(Crypt::decryptString(app(Scope::class)->get('ai_runs', $this->w, $id)->snapshot)));
        $this->assertCount(1, $f['memory_context']['records']);
        $this->assertSame(0, $f['evidence_integrity']['authorized_source_count']);
        $this->assertStringNotContainsString('SYNTHETIC amber launch preference', $f['request']['instructions']);
        $this->assertSame(1, substr_count(Scope::json($f['request']['messages']), 'SYNTHETIC amber launch preference'));
        $this->within(function () use ($f) {
            app(Memories::class)->assertSnapshot($this->w, $this->project, $f);
            $this->enable(false, false, false);
        });
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->w, $id);
        $this->within(function () use ($f, $id) {
            $r = app(Scope::class)->get('ai_runs', $this->w, $id);
            $this->assertSame('failed', $r->state);
            $this->assertSame('memory_scope_disabled', $r->error_code);
            $this->assertSame($f, Scope::decode(Crypt::decryptString($r->snapshot)));
            $this->assertSame(0, app(Scope::class)->table('ai_attempts', $this->w)->count());
        });
        $this->get('/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/runs/'.$id.'/events')->assertOk();
        Http::assertNothingSent();
    }

    public function test_memory_expiry_and_key_rotation_fail_closed(): void
    {
        $this->within(function () {
            $m = app(Memories::class);
            $r = $this->remember();
            $this->enable();
            $m->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => 'personal', 'consent' => true, 'expires_at' => now()->addMinute()->format('c')], (string) Str::uuid());
            $this->travel(2)->minutes();
            $this->assertSame([], $m->select($this->w, $this->project, 'amber')['manifest']['records']);
            $this->travelBack();
            $key = config('app.key');
            config(['app.key' => 'synthetic-rotated-key']);
            try {
                $m->select($this->w, $this->project, 'amber');
                $this->fail('index key rotation');
            } catch (HttpException $e) {
                $this->assertSame('memory_index_requires_rebuild_after_key_rotation', $e->getMessage());
            } finally {
                config(['app.key' => $key]);
            }
        });
    }

    public function test_memory_api_authorization_and_consent_validation(): void
    {
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->w.'/projects/'.$this->project;
        $this->getJson($path.'/memories')->assertOk();
        $this->postJson($path.'/memories', ['action' => 'save'])->assertUnprocessable();
        $this->getJson(str_replace($this->w, (string) Str::uuid(), $path).'/memories')->assertNotFound();
        $this->getJson(str_replace($this->tenant, (string) Str::uuid(), $path).'/memories')->assertForbidden();
        $this->get('/settings/memory')->assertOk();
    }

    public function test_document_source_revocation_excludes_new_selection_and_blocks_frozen_use(): void
    {
        $this->within(function () {
            $library = app(Library::class);
            $doc = $library->create($this->w, $this->project, ['title' => 'Synthetic amber source', 'content' => 'amber fact', 'visibility' => 'private'], (string) Str::uuid());
            $m = app(Memories::class);
            $r = $m->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'personal', 'consent' => true, 'title' => 'amber', 'text' => 'amber source statement', 'source' => ['kind' => 'document_revision', 'document_id' => $doc['id'], 'revision_id' => $doc['selected_revision']['id']], 'expires_at' => null], (string) Str::uuid());
            $m->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => 'personal', 'consent' => true, 'expires_at' => null], (string) Str::uuid());
            $this->enable();
            $selected = $m->select($this->w, $this->project, 'amber');
            $this->assertCount(1, $selected['manifest']['records']);
            $library->organize($this->w, $this->project, $doc['id'], $doc['lock_version'], ['trash' => true]);
            $new = $m->select($this->w, $this->project, 'amber');
            $this->assertSame([], $new['manifest']['records']);
            $this->assertSame('source_unavailable', $new['manifest']['excluded'][0]['reason']);
            $redacted = $m->view($this->w, $this->project)['items'][0];
            $this->assertSame('source_unavailable', $redacted['status']);
            $this->assertSame('', $redacted['text']);
            try {
                $m->select($this->w, $this->project, '', $selected['manifest']);
                $this->fail('revoked source');
            } catch (HttpException $e) {
                $this->assertSame('memory_source_unavailable', $e->getMessage());
            }
        });
    }

    public function test_memory_duplicate_content_is_selected_once_and_budget_exclusions_are_explicit(): void
    {
        $this->within(function () {
            $this->remember();
            $this->remember();
            $this->enable();
            $s = app(Memories::class)->select($this->w, $this->project, 'amber');
            $this->assertCount(1, $s['manifest']['records']);
            $this->assertSame('duplicate_content_and_source', $s['manifest']['excluded'][0]['reason']);
            foreach (range(1, 5) as $i) {
                $this->remember('personal', 'amber '.str_repeat('Synthetic '.$i.' ', 300));
            }
            $s = app(Memories::class)->select($this->w, $this->project, 'amber');
            $this->assertContains('selection_budget', array_column($s['manifest']['excluded'], 'reason'));
            $this->assertLessThanOrEqual(12000, mb_strlen($s['factual']));
        });
    }

    public function test_concurrent_memory_updates_preserve_one_winner_and_one_stale_draft(): void
    {
        $r = $this->within(fn () => $this->remember());
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $children = [];
        foreach (['A', 'B'] as $tab) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    $this->within(fn () => app(Memories::class)->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => 'personal', 'consent' => true, 'title' => 'Concurrent synthetic', 'text' => 'Tab '.$tab, 'source' => ['kind' => 'manual'], 'expires_at' => null], (string) Str::uuid()));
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
        $this->within(fn () => $this->assertSame(2, app(Scope::class)->table('ai_memory_versions', $this->w)->count()));
    }

    public function test_grounded_google_assistant_text_cannot_be_promoted_to_cross_model_memory(): void
    {
        $this->within(function () {
            $run = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic historical grounding fixture', 'model' => 'synthetic-memory-model'], (string) Str::uuid());
            $s = app(Scope::class);
            // Synthetic historical metadata only; no Gemini credential, transport or provider call.
            $s->table('ai_runs', $this->w)->where('id', $run->id)->update(['provider' => 'gemini', 'native_search_requested' => true]);
            $id = $s->insert('ai_messages', $this->w, ['conversation_id' => $this->conversation, 'run_id' => $run->id, 'role' => 'assistant', 'content' => 'SIMULATED restricted grounding text']);
            try {
                app(Memories::class)->mutate($this->w, $this->project, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'personal', 'consent' => true, 'title' => 'Synthetic', 'text' => 'Synthetic amber claim', 'source' => ['kind' => 'conversation_message', 'conversation_id' => $this->conversation, 'message_id' => $id], 'expires_at' => null], (string) Str::uuid());
                $this->fail('grounded reuse');
            } catch (HttpException $e) {
                $this->assertSame('google_grounded_memory_reuse_unavailable', $e->getMessage());
            }
            $this->assertSame(0, $s->table('ai_memories', $this->w)->count());
        });
        Http::assertNothingSent();
    }

    public function test_forgetting_expired_memory_preserves_its_expiry_and_historical_version(): void
    {
        $this->within(function () {
            $m = app(Memories::class);
            $r = $this->remember();
            $expiry = now()->addMinute()->format('c');
            $r = $m->mutate($this->w, $this->project, ['action' => 'approve', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => 'personal', 'consent' => true, 'expires_at' => $expiry], (string) Str::uuid());
            $this->travel(2)->minutes();
            $m->mutate($this->w, $this->project, ['action' => 'forget', 'memory_id' => $r['memory_id'], 'expected_revision' => $r['revision'], 'scope' => 'personal', 'consent' => true, 'expires_at' => null], (string) Str::uuid());
            $stored = app(Scope::class)->get('ai_memories', $this->w, $r['memory_id']);
            $this->assertSame('forgotten', $stored->status);
            $this->assertSame(strtotime($expiry), strtotime($stored->expires_at));
            $this->assertSame(1, app(Scope::class)->table('ai_memory_versions', $this->w)->count());
            $this->travelBack();
        });
    }
}
