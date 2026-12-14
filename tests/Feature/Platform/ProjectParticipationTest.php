<?php

namespace Tests\Feature\Platform;

use App\Contracts\AssignableMembers;
use App\Models\User;
use App\Platform\AI\Conversations;
use App\Platform\AI\Credentials;
use App\Platform\AI\DispatchClaims;
use App\Platform\AI\DispatchRefused;
use App\Platform\AI\Gateway;
use App\Platform\AI\Memories;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Provider;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\AI\WorkspaceContext;
use App\Platform\Documents\Library;
use App\Platform\Identity\Invitations;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\WorkspaceAccess;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectParticipationTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $ana;

    private User $bruno;

    private string $tenant;

    private string $workspace;

    private string $contracts;

    private string $marketing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->admin = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->ana = User::factory()->create();
        $this->bruno = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->admin->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->admin->id]);
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->as($this->admin, function () {
            $this->contracts = app(Profiles::class)->create($this->workspace, 'Contracts', 'writing');
            $this->marketing = app(Profiles::class)->create($this->workspace, 'Marketing', 'writing');
            app(Participation::class)->grant($this->workspace, $this->contracts, $this->ana->id, 'member');
            app(Participation::class)->grant($this->workspace, $this->marketing, $this->bruno->id, 'member');
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function as(User $user, Closure $callback): mixed
    {
        return app(TenantContext::class)->run($user->id, $this->tenant, $callback);
    }

    public function test_assignable_directory_uses_current_scope_and_does_not_grant_access(): void
    {
        $this->as($this->admin, function () {
            $directory = app(AssignableMembers::class);
            $this->assertSame([$this->admin->id], array_column($directory->members($this->workspace), 'id'));
            $this->assertEqualsCanonicalizing([$this->admin->id, $this->ana->id],
                array_column($directory->members($this->workspace, $this->contracts), 'id'));
            $directory->assertEligible($this->workspace, $this->ana->id, $this->contracts);
        });
        $this->as($this->ana, function () {
            $this->assertNull(app(Participation::class)->role($this->workspace, $this->marketing));
            try {
                app(AssignableMembers::class)->members($this->workspace, $this->marketing);
                $this->fail('Project without access appeared in the directory');
            } catch (HttpException $error) {
                $this->assertSame(404, $error->getStatusCode());
            }
        });
        DB::connection('migrator')->table('workspace_memberships')
            ->where('workspace_id', $this->workspace)->where('user_id', $this->ana->id)
            ->update(['access_status' => 'suspended']);
        $this->as($this->admin, function () {
            $directory = app(AssignableMembers::class);
            $this->assertSame([$this->admin->id], array_column($directory->members($this->workspace, $this->contracts), 'id'));
            $this->expectException(HttpException::class);
            $this->expectExceptionMessage('assignment_member_unavailable');
            $directory->assertEligible($this->workspace, $this->ana->id, $this->contracts);
        });
    }

    public function test_runtime_rls_and_application_queries_filter_projects_before_counts_and_private_chats_stay_private(): void
    {
        $conversation = $this->as($this->admin, fn () => app(Projects::class)->conversation($this->workspace, $this->contracts, 'Private administrator chat'));
        $this->as($this->ana, function () use ($conversation) {
            $this->assertSame('platform_runtime', DB::selectOne('select current_user as name')->name);
            $this->assertSame([$this->contracts], app(Scope::class)->table('ai_projects', $this->workspace)->pluck('id')->all());
            // Raw runtime queries must not bypass the same restriction.
            $this->assertSame([$this->contracts], DB::table('ai_projects')->pluck('id')->all());
            $this->assertSame('member', app(Participation::class)->role($this->workspace, $this->contracts));
            $this->assertNull(app(Participation::class)->role($this->workspace, $this->marketing));
            $this->assertSame(0, DB::table('ai_conversations')->where('id', $conversation)->count());
            $this->assertSame(0, app(Conversations::class)->page($this->workspace, null)['scope']['total']);
            $this->assertFalse(app(Participation::class)->browse($this->workspace));
        });
        $this->as($this->bruno, fn () => $this->assertSame([$this->marketing], DB::table('ai_projects')->pluck('id')->all()));
        $this->as($this->ana, function () {
            $this->expectException(HttpException::class);
            app(WorkspaceAccess::class)->records($this->workspace);
        });
    }

    public function test_project_archive_separates_active_discovery_from_archive_and_restores_existing_rows(): void
    {
        $workspace = $this->workspace;
        $project = $this->contracts;
        $path = "/tenants/{$this->tenant}/workspaces/{$workspace}/projects";
        $archive = $path.'/'.$project.'/archive';
        $db = DB::connection('migrator');
        [$conversation, $message, $document] = $this->as($this->admin, function () use ($workspace, $project) {
            $conversation = app(Projects::class)->conversation($workspace, $project, 'Existing history');
            $message = app(Scope::class)->insert('ai_messages', $workspace, ['conversation_id' => $conversation, 'role' => 'user', 'content' => 'Historical message']);
            $document = app(Library::class)->create($workspace, $project, ['title' => 'Existing document', 'content' => 'Archived content'], (string) Str::uuid());

            return [$conversation, $message, $document['id']];
        });
        $snapshot = (array) $db->table('ai_projects')->where('id', $project)->first();
        $profile = (array) $db->table('ai_profiles')->where('id', $snapshot['published_profile'])->first();
        $participants = $db->table('project_participants')->where('project_id', $project)->orderBy('user_id')->get()->toJson();
        $history = (array) $db->table('ai_conversations')->where('id', $conversation)->first();
        $messageRow = (array) $db->table('ai_messages')->where('id', $message)->first();
        $documentRow = (array) $db->table('project_documents')->where('id', $document)->first();
        $conversationsUrl = dirname($path).'/conversations';

        $this->getJson($conversationsUrl.'?view=all&q=Existing')->assertOk()->assertJsonPath('conversations.0.id', $conversation);
        $this->actingAs($this->ana)->postJson($archive, ['archived' => true])->assertForbidden();
        $this->actingAs($this->admin)->postJson($archive, ['archived' => true])->assertOk();
        $this->get($path)->assertInertia(fn (Page $page) => $page->component('ai/projects')->where('archived', false)
            ->has('projects', 1)->where('projects.0.id', $this->marketing));
        $this->get($path.'?q=Contracts')->assertInertia(fn (Page $page) => $page->has('projects', 0));
        $this->getJson($conversationsUrl.'?view=all&q=Existing')->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson($conversationsUrl.'?project_id='.$project)->assertOk()->assertJsonPath('conversations.0.id', $conversation);
        $this->get($path.'?entry=connectors&view=archived')->assertInertia(fn (Page $page) => $page->where('archived', false)
            ->has('projects', 1)->where('projects.0.id', $this->marketing));
        $this->get($path.'?view=archived&q=contracts')->assertInertia(fn (Page $page) => $page->where('archived', true)
            ->has('projects', 1)->where('projects.0.id', $project)->where('projects.0.can_archive', true)
            ->has('projects.0.archived_at')->where('archivePage.current', 1));
        $this->getJson($path.'/'.$project.'/connectors')->assertUnprocessable();
        $this->actingAs($this->ana)->postJson($archive, ['archived' => false])->assertForbidden();
        $this->actingAs($this->bruno)->get($path.'?view=archived')->assertInertia(fn (Page $page) => $page->has('projects', 0));

        $otherTenant = (string) Str::uuid();
        $otherWorkspace = (string) Str::uuid();
        $db->table('tenants')->insert(['id' => $otherTenant, 'name' => 'Other tenant']);
        $db->table('workspaces')->insert(['id' => $otherWorkspace, 'tenant_id' => $otherTenant, 'name' => 'Other workspace']);
        $foreign = "/tenants/{$otherTenant}/workspaces/{$otherWorkspace}/projects";
        $this->actingAs($this->admin)->get($foreign.'?view=archived')->assertForbidden();
        $this->postJson($foreign.'/'.$project.'/archive', ['archived' => false])->assertForbidden();
        $this->postJson($archive, ['archived' => false])->assertOk();
        $this->get($path.'?q=Contracts')->assertInertia(fn (Page $page) => $page->has('projects', 1)->where('projects.0.id', $project));
        $this->get($path.'?view=archived')->assertInertia(fn (Page $page) => $page->has('projects', 0));

        $restored = (array) $db->table('ai_projects')->where('id', $project)->first();
        unset($restored['updated_at'], $snapshot['updated_at']);
        $this->assertSame($snapshot, $restored);
        $this->assertSame($profile, (array) $db->table('ai_profiles')->where('id', $restored['published_profile'])->first());
        $this->assertSame($participants, $db->table('project_participants')->where('project_id', $project)->orderBy('user_id')->get()->toJson());
        $this->assertSame($history, (array) $db->table('ai_conversations')->where('id', $conversation)->first());
        $this->assertSame($messageRow, (array) $db->table('ai_messages')->where('id', $message)->first());
        $this->assertSame($documentRow, (array) $db->table('project_documents')->where('id', $document)->first());

        $archived = [];
        for ($index = 0; $index < 21; $index++) {
            $archived[] = ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant, 'workspace_id' => $workspace,
                'name' => 'Archive pagination sample '.$index, 'brand' => '{}', 'archived_at' => now()->subDays($index)];
        }
        $db->table('ai_projects')->insert($archived);
        $this->get($path.'?view=archived&q=pagination')->assertInertia(fn (Page $page) => $page
            ->has('projects', 20)->where('projects.0.id', $archived[0]['id'])->where('archivePage.last', 2));
        $this->get($path.'?view=archived&q=pagination&page=2')->assertInertia(fn (Page $page) => $page
            ->has('projects', 1)->where('projects.0.id', $archived[20]['id'])->where('archivePage.current', 2));
    }

    public function test_removing_one_grant_preserves_other_live_grants_and_last_revocation_denies_access(): void
    {
        $p = app(Participation::class);
        $team = $this->as($this->admin, function () use ($p) {
            $p->team($this->workspace, null, 'create', ['name' => 'Legal team']);
            $id = DB::table('project_teams')->value('id');
            $p->team($this->workspace, $id, 'add_member', ['version' => 1, 'user_id' => $this->ana->id]);
            $p->team($this->workspace, $id, 'assign_project', ['version' => 2, 'project_id' => $this->contracts, 'role' => 'manager']);

            return $id;
        });
        $this->as($this->ana, fn () => $this->assertSame('manager', $p->role($this->workspace, $this->contracts)));
        $this->as($this->admin, function () use ($p) {
            $row = DB::table('project_participants')->where('project_id', $this->contracts)->where('user_id', $this->ana->id)->firstOrFail();
            $p->member($this->workspace, $this->contracts, $row->id, $row->version, null);
        });
        $this->as($this->ana, fn () => $this->assertSame('manager', $p->role($this->workspace, $this->contracts)));
        $this->as($this->admin, fn () => $p->team($this->workspace, $team, 'remove_member', ['version' => 3, 'user_id' => $this->ana->id]));
        $this->as($this->ana, function () use ($p) {
            $this->assertNull($p->role($this->workspace, $this->contracts));
            $this->assertSame(0, DB::table('ai_projects')->count());
        });
        $this->assertNull(DB::selectOne("select nullif(current_setting('platform.tenant_id',true),'') as id")->id);
    }

    public function test_new_project_does_not_implicitly_inherit_existing_memberships_and_team_management_is_not_delegated(): void
    {
        $new = $this->as($this->admin, fn () => app(Profiles::class)->create($this->workspace, 'Future private project', 'writing'));
        $this->as($this->ana, function () use ($new) {
            $this->assertSame(0, DB::table('ai_projects')->where('id', $new)->count());
            $this->expectException(HttpException::class);
            app(Participation::class)->team($this->workspace, null, 'create', ['name' => 'Escalation']);
        });
    }

    public function test_project_invitation_is_recipient_bound_single_use_and_only_associates_the_selected_project(): void
    {
        Mail::fake();
        $person = User::factory()->create();
        $i = $this->as($this->admin, fn () => app(Invitations::class)->prepare($this->workspace, $person->email, $this->contracts, 'member'));
        $this->get('/invitations/'.$i['token'])->assertOk()->assertSee('Contracts');
        $this->post('/invitations/'.$i['token'])->assertSessionHasErrors('email');
        $this->actingAs($person)->post('/invitations/'.$i['token'])->assertRedirect('/login');
        $this->as($person, function () use ($person) {
            $this->assertSame([$this->contracts], DB::table('ai_projects')->pluck('id')->all());
            $this->assertSame('project', DB::table('workspace_memberships')->where('user_id', $person->id)->where('workspace_id', $this->workspace)->value('access_scope'));
            $this->assertFalse(app(Participation::class)->browse($this->workspace));
            $this->assertSame($this->contracts, app(Profiles::class)->basic($this->workspace));
        });
        $this->get('/invitations/'.$i['token'])->assertNotFound();
        $this->post('/invitations/'.$i['token'])->assertNotFound();
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
        $this->get($url.'/projects/'.$this->marketing)->assertNotFound();
        $this->get($url.'/administration/teams')->assertForbidden();
        $this->get($url.'/integrations')->assertForbidden();
    }

    public function test_decline_expiry_revocation_and_role_validation_cannot_create_participation(): void
    {
        $person = User::factory()->create();
        $invitations = $this->as($this->admin, fn () => array_map(fn () => app(Invitations::class)->prepare($this->workspace, $person->email, $this->contracts, 'member'), range(1, 3)));
        $this->post('/invitations/'.$invitations[0]['token'].'/decline')->assertForbidden();
        $this->actingAs($person)->post('/invitations/'.$invitations[0]['token'].'/decline')->assertRedirect('/chat');
        $this->get('/invitations/'.$invitations[0]['token'])->assertNotFound();
        $this->as($this->admin, fn () => app(Invitations::class)->revoke($this->workspace, $this->contracts, $invitations[1]['id']));
        $this->get('/invitations/'.$invitations[1]['token'])->assertNotFound();
        $this->travel(3)->days();
        $this->get('/invitations/'.$invitations[2]['token'])->assertNotFound();
        $this->assertSame(0, DB::connection('migrator')->table('project_participants')->where('user_id', $person->id)->count());
        $this->travelBack();
        $url = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->contracts.'/invitations';
        $this->actingAs($this->admin)->post($url, ['email' => $person->email, 'role' => 'admin'])->assertSessionHasErrors('role');
    }

    public function test_acceptance_waits_for_the_permission_writer_before_locking_the_invitation(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires the Linux CLI concurrency runtime.');
        }
        $person = User::factory()->create();
        $invitation = $this->as($this->admin, fn () => app(Invitations::class)->prepare($this->workspace, $person->email, $this->contracts, 'member'));
        $pipes = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pipes);
        foreach ($pipes as $pipe) {
            stream_set_timeout($pipe, 120);
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        $child = pcntl_fork();
        $this->assertNotSame(-1, $child);
        if ($child === 0) {
            fclose($pipes[0]);
            try {
                DB::purge('pgsql');
                DB::purge('migrator');
                $pid = DB::selectOne('SELECT pg_backend_pid() AS id')->id;
                fwrite($pipes[1], $pid."\n");
                if (trim((string) fgets($pipes[1])) !== 'start') {
                    exit(4);
                }
                app(Invitations::class)->accept($invitation['token'], '', '', $person);
                exit(0);
            } catch (HttpException $e) {
                exit($e->getStatusCode() === 404 ? 2 : 3);
            } catch (\Throwable) {
                exit(3);
            }
        }
        fclose($pipes[1]);
        $backend = (int) fgets($pipes[0]);
        try {
            $this->assertGreaterThan(0, $backend);
            $this->as($this->admin, function () use ($pipes, $backend, $invitation) {
                app(Participation::class)->lock($this->workspace);
                fwrite($pipes[0], "start\n");
                $deadline = microtime(true) + 60;
                do {
                    $wait = DB::connection('migrator')->selectOne('SELECT wait_event_type,wait_event FROM pg_stat_activity WHERE pid=?', [$backend]);
                    if ($wait?->wait_event_type === 'Lock' && $wait->wait_event === 'advisory') {
                        break;
                    }
                    usleep(50000);
                } while (microtime(true) < $deadline);
                $this->assertSame('advisory', $wait?->wait_event, 'Acceptance must wait for the live permission writer.');
                // While acceptance waits, the authorized writer must still be
                // able to lock/revoke the invitation without a deadlock cycle.
                DB::table('invitations')->where('id', $invitation['id'])->lock('FOR UPDATE NOWAIT')->firstOrFail();
                app(Invitations::class)->revoke($this->workspace, $this->contracts, $invitation['id']);
            });
        } finally {
            fclose($pipes[0]);
            pcntl_waitpid($child, $status);
            DB::purge('pgsql');
            DB::purge('migrator');
        }
        $this->assertSame(2, pcntl_wexitstatus($status), 'The single waiting acceptance must observe revocation, not create a grant.');
        $this->assertSame(0, DB::connection('migrator')->table('project_participants')->where('user_id', $person->id)->count());
        Http::assertNothingSent();
    }

    public function test_workspace_sharing_is_explicit_and_excludes_project_only_associations(): void
    {
        $full = User::factory()->create();
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $full->id, 'role' => 'member']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $full->id]);
        $this->as($full, fn () => $this->assertSame(0, DB::table('ai_projects')->count()));
        $this->as($this->admin, fn () => app(Participation::class)->sharing($this->workspace, $this->marketing, 1, true));
        $this->as($full, fn () => $this->assertSame([$this->marketing], DB::table('ai_projects')->pluck('id')->all()));
        $this->as($this->ana, fn () => $this->assertSame([$this->contracts], DB::table('ai_projects')->pluck('id')->all()));
        $this->as($this->admin, fn () => app(Participation::class)->sharing($this->workspace, $this->marketing, 2, false));
        $this->as($full, fn () => $this->assertSame(0, DB::table('ai_projects')->count()));
    }

    public function test_workspace_creation_is_privileged_and_does_not_copy_shared_configuration_or_core_rights(): void
    {
        $this->post('/operator/workspaces', ['tenant_id' => $this->tenant, 'name' => 'New isolated workspace'])->assertRedirect();
        $new = DB::connection('migrator')->table('workspaces')->where('name', 'New isolated workspace')->firstOrFail();
        $this->as($this->admin, function () use ($new) {
            $this->assertSame('admin', DB::table('workspace_memberships')->where('workspace_id', $new->id)->value('role'));
            foreach (['ai_projects', 'ai_credentials', 'ai_workspace_contexts', 'ai_core_bindings', 'ai_core_workspace_policies'] as $table) {
                $this->assertSame(0, DB::table($table)->where('workspace_id', $new->id)->count(), $table);
            }
        });
        $before = DB::connection('migrator')->table('workspaces')->count();
        $this->actingAs($this->ana)->post('/operator/workspaces', ['tenant_id' => $this->tenant, 'name' => 'Denied'])->assertForbidden();
        $this->assertSame($before, DB::connection('migrator')->table('workspaces')->count());
    }

    public function test_concurrent_permission_writers_are_serialized_and_stale_updates_fail(): void
    {
        $this->as($this->admin, function () {
            app(Participation::class)->lock($this->workspace);
            $key = 'project-participation:'.$this->tenant.':'.$this->workspace;
            $this->assertFalse(DB::connection('migrator')->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?,0)) AS acquired', [$key])->acquired);
            $row = DB::table('project_participants')->where('project_id', $this->contracts)->where('user_id', $this->ana->id)->firstOrFail();
            app(Participation::class)->member($this->workspace, $this->contracts, $row->id, $row->version, 'manager');
            try {
                app(Participation::class)->member($this->workspace, $this->contracts, $row->id, $row->version, null);
                $this->fail('Stale writer must not overwrite the role change');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
            $this->assertSame('manager', app(Participation::class)->role($this->workspace, $this->contracts));
        });
    }

    private function queuedForAna(): string
    {
        $this->as($this->admin, function () {
            app(Credentials::class)->write($this->workspace, 'SIMULATED-test-key', [['id' => 'SIMULATED-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true);
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });

        return $this->as($this->ana, function () {
            $conversation = app(Projects::class)->conversation($this->workspace, $this->contracts, 'SIMULATED private run');

            return app(Gateway::class)->submit($this->workspace, $this->contracts, ['conversation_id' => $conversation, 'model' => 'SIMULATED-model', 'input' => 'SIMULATED message'], (string) Str::uuid())->id;
        });
    }

    public function test_team_browser_forms_accept_numeric_string_versions_and_reject_stale_writes(): void
    {
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/administration/teams';
        $this->post($path, ['action' => 'create', 'name' => 'Browser form team'])->assertRedirect();
        $team = DB::connection('migrator')->table('project_teams')->firstOrFail();
        $this->put($path.'/'.$team->id, ['action' => 'rename', 'version' => '1', 'name' => 'Renamed team'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, DB::connection('migrator')->table('project_teams')->where('id', $team->id)->value('version'));
        $this->put($path.'/'.$team->id, ['action' => 'rename', 'version' => '1', 'name' => 'Stale overwrite'])->assertSessionHasErrors('participation');
        $this->assertSame('Renamed team', DB::connection('migrator')->table('project_teams')->where('id', $team->id)->value('name'));
    }

    private function revokeAna(): void
    {
        $this->as($this->admin, function () {
            $row = DB::table('project_participants')->where('project_id', $this->contracts)->where('user_id', $this->ana->id)->firstOrFail();
            app(Participation::class)->member($this->workspace, $this->contracts, $row->id, $row->version, null);
        });
    }

    public function test_revoked_queued_work_is_proven_unsent_and_replay_does_not_dispatch(): void
    {
        $fake = new ParticipationProvider;
        $this->app->instance(Provider::class, $fake);
        $id = $this->queuedForAna();
        $snapshot = DB::connection('migrator')->table('ai_runs')->where('id', $id)->value('snapshot_digest');
        $this->revokeAna();
        app(Runtime::class)->execute($this->ana->id, $this->tenant, $this->workspace, $id);
        app(Runtime::class)->execute($this->ana->id, $this->tenant, $this->workspace, $id);
        $run = DB::connection('migrator')->table('ai_runs')->where('id', $id)->firstOrFail();
        $this->assertSame('cancelled', $run->state);
        $this->assertSame($snapshot, $run->snapshot_digest);
        $this->assertSame(0, $fake->calls);
        $this->assertSame(0, DB::connection('migrator')->table('ai_attempts')->count());
    }

    public function test_receipt_after_project_revocation_is_preserved_without_authorizing_more_provider_work(): void
    {
        $fake = new ParticipationProvider;
        $fake->afterPartial = fn () => $this->revokeAna();
        $this->app->instance(Provider::class, $fake);
        $id = $this->queuedForAna();
        app(Runtime::class)->execute($this->ana->id, $this->tenant, $this->workspace, $id);
        $db = DB::connection('migrator');
        $run = $db->table('ai_runs')->where('id', $id)->firstOrFail();
        $this->assertSame('cancelled', $run->state);
        $this->assertSame('SIMULATED partial response.', $run->output);
        $this->assertSame(15, $db->table('ai_usage')->where('run_id', $id)->value('units'));
        $this->assertSame('settled', $db->table('ai_holds')->where('run_id', $id)->value('state'));
        app(Runtime::class)->execute($this->ana->id, $this->tenant, $this->workspace, $id);
        $this->assertSame(1, $fake->calls);
        $this->as($this->ana, function () use ($id) {
            $this->assertSame(0, DB::table('ai_runs')->where('id', $id)->count());
            $this->assertNull(DB::selectOne("SELECT nullif(current_setting('platform.accounting_run',true),'') AS id")->id);
        });
    }

    public function test_unknown_receipt_after_revocation_keeps_the_exact_hold_and_partial_text_without_retry(): void
    {
        $fake = new ParticipationProvider;
        $fake->unknown = true;
        $fake->afterPartial = fn () => $this->revokeAna();
        $this->app->instance(Provider::class, $fake);
        $id = $this->queuedForAna();
        $db = DB::connection('migrator');
        $hold = $db->table('ai_holds')->where('run_id', $id)->firstOrFail();
        app(Runtime::class)->execute($this->ana->id, $this->tenant, $this->workspace, $id);
        app(Runtime::class)->execute($this->ana->id, $this->tenant, $this->workspace, $id);
        $run = $db->table('ai_runs')->where('id', $id)->firstOrFail();
        $this->assertSame('reconciling', $run->state);
        $this->assertSame('SIMULATED partial response.', $run->output);
        $this->assertSame(0, $db->table('ai_usage')->where('run_id', $id)->count());
        $remaining = $db->table('ai_holds')->where('id', $hold->id)->firstOrFail();
        $this->assertSame($hold->units, $remaining->units);
        $this->assertSame('held', $remaining->state);
        $this->assertSame(1, $fake->calls);
    }

    public function test_project_revocation_refuses_an_already_prepared_terminal_dispatch_claim(): void
    {
        $id = $this->queuedForAna();
        $descriptor = $this->as($this->ana, function () use ($id) {
            app(Scope::class)->table('ai_runs', $this->workspace)->where('id', $id)->update(['state' => 'running', 'lease_until' => now()->addMinutes(5)]);

            return app(DispatchClaims::class)->prepare($this->workspace, $id, 'count', 1);
        });
        $this->revokeAna();
        // Metadata shape is valid; dummy payload hashes deliberately establish no
        // transport proof. Live access must refuse before any transport is reached.
        $metadata = [...$descriptor['identity'], 'purpose' => 'count', 'version' => 1, 'provider' => 'openai', 'model' => 'SIMULATED-model', 'canonical_payload_sha256' => str_repeat('0', 64), 'serialized_body_sha256' => str_repeat('0', 64), 'serialized_body_bytes' => 1, 'effective_sha256' => str_repeat('0', 64), 'effective_bytes' => 1, 'package_sha256' => null, 'package_bytes' => 0, 'core_included' => false, 'core_occurrences' => 0, 'stage' => 'SIMULATED-no-transport'];
        try {
            app(DispatchClaims::class)->claim($descriptor, $metadata);
            $this->fail('Revoked project grant cannot claim transport');
        } catch (DispatchRefused) {
            $this->assertSame('prepared', DB::connection('migrator')->table('ai_dispatch_claims')->where('id', $descriptor['claim_id'])->value('state'));
        }
        Http::assertNothingSent();
    }

    public function test_accounting_capability_cannot_read_another_run_or_restore_source_access(): void
    {
        $first = $this->queuedForAna();
        $second = $this->queuedForAna();
        $this->revokeAna();
        $this->as($this->ana, function () use ($first, $second) {
            app(TenantContext::class)->accountingRun($first, function () use ($first, $second) {
                $this->assertSame([$first], DB::table('ai_runs')->pluck('id')->all());
                $this->assertSame(0, DB::table('ai_runs')->where('id', $second)->count());
                $this->assertSame(0, DB::table('ai_profiles')->count());
                $this->assertSame(0, DB::table('ai_sources')->count());
                $this->assertNull(app(Participation::class)->role($this->workspace, $this->contracts));
            });
            $this->assertSame(0, DB::table('ai_runs')->count());
        });
    }

    public function test_documents_downloads_and_attachment_references_keep_project_and_private_visibility(): void
    {
        [$private, $shared, $foreign, $source, $conversation] = $this->as($this->admin, function () {
            $lib = app(Library::class);
            $private = $lib->create($this->workspace, $this->contracts, ['title' => 'Private draft', 'content' => 'SIMULATED PRIVATE', 'visibility' => 'private'], (string) Str::uuid());
            $shared = $lib->create($this->workspace, $this->contracts, ['title' => 'Shared project document', 'content' => 'SIMULATED SHARED'], (string) Str::uuid());
            $foreign = $lib->create($this->workspace, $this->marketing, ['title' => 'Other project document', 'content' => 'SIMULATED FOREIGN'], (string) Str::uuid());
            $conversation = app(Projects::class)->conversation($this->workspace, $this->contracts, 'Private attachment conversation');
            $source = app(Scope::class)->insert('ai_sources', $this->workspace, ['project_id' => $this->contracts, 'conversation_id' => $conversation, 'kind' => 'attachment', 'name' => 'Private.txt', 'mime' => 'text/plain', 'status' => 'ready', 'coverage' => '{}', 'created_by' => $this->admin->id, 'object_key' => 'must-not-be-read', 'checksum' => str_repeat('1', 64)]);

            return [$private, $shared, $foreign, $source, $conversation];
        });
        $base = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
        $this->actingAs($this->ana);
        $this->get($base.'/projects/'.$this->contracts.'/documents/'.$private['id'])->assertNotFound();
        $this->get($base.'/projects/'.$this->contracts.'/documents/'.$shared['id'])->assertOk();
        foreach (['md', 'txt'] as $format) {
            $this->get($base.'/projects/'.$this->contracts.'/documents/'.$shared['id'].'/revisions/'.$shared['revision']['id'].'/export?format='.$format)->assertOk()->assertSee('SIMULATED SHARED');
            $this->get($base.'/projects/'.$this->contracts.'/documents/'.$private['id'].'/revisions/'.$private['revision']['id'].'/export?format='.$format)->assertNotFound();
        }
        $this->get($base.'/projects/'.$this->marketing.'/documents/'.$foreign['id'])->assertNotFound();
        $this->get($base.'/projects/'.$this->contracts.'/sources/'.$source.'/download?conversation_id='.$conversation)->assertNotFound();
        $this->getJson($base.'/projects/'.$this->marketing.'/documents')->assertNotFound();
        $this->as($this->ana, function () use ($private) {
            $this->assertSame(0, DB::table('project_documents')->where('id', $private['id'])->count());
            $this->assertSame(0, DB::table('document_revisions')->where('document_id', $private['id'])->count());
        });
    }

    public function test_limited_association_does_not_inherit_workspace_context_or_workspace_memory(): void
    {
        $this->as($this->admin, function () {
            $ctx = app(WorkspaceContext::class);
            $state = $ctx->view($this->workspace, true);
            $ctx->mutate($this->workspace, 'save', ['expected_revision' => $state['revision'], 'expected_draft' => $state['draft']['lock_version'], 'configuration' => ['schema_version' => 1, 'sections' => [['id' => 'company', 'title' => 'Synthetic organization', 'kind' => 'factual', 'visibility' => 'workspace_members', 'text' => 'SIMULATED-WORKSPACE-ONLY']]]], (string) Str::uuid());
            $state = $ctx->view($this->workspace, true);
            $ctx->mutate($this->workspace, 'activate', ['expected_revision' => $state['revision'], 'expected_draft' => $state['draft']['lock_version']], (string) Str::uuid());
            app(Memories::class)->mutate($this->workspace, $this->contracts, ['action' => 'save', 'memory_id' => null, 'expected_revision' => 1, 'scope' => 'workspace', 'consent' => true, 'title' => 'Workspace-only memory', 'text' => 'SIMULATED-WORKSPACE-ONLY', 'source' => ['kind' => 'manual'], 'metadata' => [], 'expires_at' => null], (string) Str::uuid());
        });
        $this->as($this->ana, function () {
            $this->assertSame(0, DB::table('ai_workspace_context_versions')->count());
            $this->assertSame(0, DB::table('ai_memories')->whereNull('project_id')->count());
            $this->assertSame(0, DB::table('ai_memory_versions')->count());
            $this->assertSame(['manifest' => null, 'instructions' => '', 'factual' => ''], app(WorkspaceContext::class)->select($this->workspace, []));
        });
        $id = $this->queuedForAna();
        $frozen = DB::connection('migrator')->table('ai_runs')->where('id', $id)->value('snapshot');
        $this->assertStringNotContainsString('SIMULATED-WORKSPACE-ONLY', Crypt::decryptString($frozen));
    }

    public function test_runtime_cannot_grant_its_own_management_or_use_another_tenants_workspace(): void
    {
        $this->as($this->ana, function () {
            $this->assertSame(0, DB::table('project_participants')->where('user_id', $this->ana->id)->update(['role' => 'manager']));
            $this->assertSame('member', app(Participation::class)->role($this->workspace, $this->contracts));
            $this->assertFalse(DB::selectOne('SELECT rolsuper OR rolbypassrls AS privileged FROM pg_roles WHERE rolname=current_user')->privileged);
            $this->assertFalse(DB::selectOne("SELECT has_schema_privilege(current_user,'public','CREATE') AS allowed")->allowed);
        });
        $otherTenant = (string) Str::uuid();
        $otherWorkspace = (string) Str::uuid();
        $db = DB::connection('migrator');
        $db->table('tenants')->insert(['id' => $otherTenant, 'name' => 'Other tenant']);
        $db->table('workspaces')->insert(['id' => $otherWorkspace, 'tenant_id' => $otherTenant, 'name' => 'Other workspace']);
        $url = '/tenants/'.$otherTenant.'/workspaces/'.$otherWorkspace;
        $this->actingAs($this->ana)->get($url.'/projects')->assertForbidden();
        $this->post($url.'/administration/teams', ['action' => 'create', 'name' => 'Denied'])->assertForbidden();
        $this->assertSame(0, $db->table('project_teams')->where('workspace_id', $otherWorkspace)->count());
    }

    public function test_legacy_transition_preserves_exact_historical_run_and_unknown_hold_and_grants_no_future_project(): void
    {
        [$run, $attempt, $hold] = $this->as($this->admin, function () {
            $s = app(Scope::class);
            $p = $s->get('ai_projects', $this->workspace, $this->contracts);
            $conversation = app(Projects::class)->conversation($this->workspace, $this->contracts, 'SIMULATED historical conversation');
            $plain = Scope::json(['SIMULATED' => 'preserved historical snapshot']);
            $run = $s->insert('ai_runs', $this->workspace, ['project_id' => $this->contracts, 'conversation_id' => $conversation, 'principal_id' => $this->admin->id, 'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('1', 64), 'profile_id' => $p->published_profile, 'snapshot' => Crypt::encryptString($plain), 'snapshot_digest' => hash('sha256', $plain), 'state' => 'reconciling', 'output' => 'SIMULATED partial history', 'metrics' => '{}']);
            $attempt = $s->insert('ai_attempts', $this->workspace, ['run_id' => $run, 'step' => 1, 'fence' => (string) Str::uuid(), 'state' => 'accepted']);
            $hold = $s->insert('ai_holds', $this->workspace, ['project_id' => $this->contracts, 'run_id' => $run, 'provider' => 'openai', 'units' => 321, 'state' => 'held']);

            return [$run, $attempt, $hold];
        });
        $before = [];
        foreach (['ai_runs' => $run, 'ai_attempts' => $attempt, 'ai_holds' => $hold] as $table => $id) {
            $before[$table] = (array) DB::connection('migrator')->table($table)->where('id', $id)->firstOrFail();
        }
        $paths = [
            database_path('migrations/2026_11_05_000000_create_project_participation.php'),
            database_path('migrations/2026_11_06_000010_create_community_connectors.php'),
            database_path('migrations/2026_11_06_000030_add_connector_renewal_fencing.php'),
            database_path('migrations/2026_11_07_000035_add_calendar_customer_plans.php'),
            database_path('migrations/2026_11_17_000001_create_customer_tool_plan_rules.php'),
            database_path('migrations/2026_11_22_180000_create_scoped_executions.php'),
            database_path('migrations/2026_11_22_180100_expire_scoped_execution_holds.php'),
        ];
        $migrator = app('migrator');
        $registered = $migrator->getMigrationFiles($migrator->paths());
        $counsel = $registered['2026_11_22_190000_create_counsel_analyses'] ?? null;
        if ($counsel !== null) {
            // The optional module's policies depend on platform_project_role.
            // Include its complete registered migration chain in the fixture.
            array_push($paths, ...array_values(array_filter($registered, fn (string $path) => dirname($path) === dirname($counsel))));
        }
        // Rewind the installed-state observer's project policy before earlier dependencies.
        $installedState = require database_path('migrations/2026_11_30_000001_provision_installed_state_reader.php');
        $migrations = array_map(static fn (string $path) => require $path, $paths);
        DB::setDefaultConnection('migrator');
        try {
            if ($counsel !== null) {
                foreach (['counsel_analyses', 'counsel_stages', 'counsel_events'] as $table) {
                    $this->assertSame(0, DB::table($table)->count(), "Rollback fixture requires empty $table");
                }
            }

            // Keep the schema and migration ledger consistent even if replay fails.
            DB::transaction(function () use ($migrations, $installedState) {
                $searchPath = DB::selectOne("SELECT current_setting('search_path') AS value")->value;
                $installedState->down();
                // Its transaction-local setting must end before replaying unqualified DDL.
                DB::selectOne("SELECT set_config('search_path', ?, true)", [$searchPath]);

                foreach (array_reverse($migrations) as $migration) {
                    $migration->down();
                }
                DB::statement('CREATE UNIQUE INDEX ai_one_default_project ON ai_projects(workspace_id) WHERE is_default');
                DB::table('ai_project_managers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'project_id' => $this->contracts, 'user_id' => $this->ana->id, 'granted_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($migrations as $migration) {
                    $migration->up();
                }
                $installedState->up();
            });
            if ($counsel !== null) {
                $this->assertSame(4, DB::table('pg_policies')->where('schemaname', 'public')
                    ->whereIn('tablename', ['counsel_analyses', 'counsel_stages', 'counsel_events'])->count());
            }
            $this->assertSame(6, DB::table('project_participants')->where('origin', 'legacy_workspace_snapshot')->count());
            foreach (['ai_runs' => $run, 'ai_attempts' => $attempt, 'ai_holds' => $hold] as $table => $id) {
                $this->assertSame($before[$table], (array) DB::table($table)->where('id', $id)->firstOrFail(), $table);
            }
        } finally {
            DB::setDefaultConnection('pgsql');
        }
        $this->as($this->ana, function () {
            $this->assertSame('manager', app(Participation::class)->role($this->workspace, $this->contracts));
            $this->assertSame('member', app(Participation::class)->role($this->workspace, $this->marketing));
        });
        $future = $this->as($this->admin, fn () => app(Profiles::class)->create($this->workspace, 'Future project', 'writing'));
        $this->as($this->ana, fn () => $this->assertSame(0, DB::table('ai_projects')->where('id', $future)->count()));
    }
}

/** SIMULATED transport only. No provider credentials or network requests. */
final class ParticipationProvider implements Provider
{
    public int $calls = 0;

    public ?Closure $afterPartial = null;

    public bool $unknown = false;

    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        $this->calls++;
        $emit('provider.accepted', ['response_id' => 'SIMULATED-response']);
        $emit('message.delta', ['text' => 'SIMULATED partial response.']);
        if ($this->afterPartial) {
            ($this->afterPartial)();
        }
        if ($this->unknown) {
            return ['outcome' => 'uncertain', 'code' => 'SIMULATED_unknown'];
        }
        $usage = ['input_tokens' => 10, 'output_tokens' => 5];
        $emit('provider.receipt', ['protocol' => 'Responses/v1', 'response_id' => 'SIMULATED-response', 'usage' => $usage]);

        return ['outcome' => 'completed', 'response_id' => 'SIMULATED-response', 'usage' => $usage, 'calls' => [], 'continuation' => 'W10='];
    }
}
