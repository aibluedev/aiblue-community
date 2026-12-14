<?php

namespace Tests\Feature\Platform;

use App\Jobs\SendCsvInvitation;
use App\Models\User;
use App\Platform\Identity\UserCsv;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UserCsvWorkflowTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $member;

    private string $tenant;

    private string $workspace;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->admin = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'CSV SIMULATED']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'CSV workspace']);
        foreach ([$this->admin, $this->member] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->admin->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $u->id]);
        }
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->path = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/administration/users/csv';
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(\Closure $f): mixed
    {
        return app(TenantContext::class)->run($this->admin->id, $this->tenant, $f);
    }

    private function preview(string $content = "email,name\nnew@example.test,New person\n"): string
    {
        return $this->within(fn () => app(UserCsv::class)->preview($this->workspace, $content, ',', 'skip'));
    }

    /** @return list<SendCsvInvitation> */
    private function confirm(string $id): array
    {
        $this->within(fn () => app(UserCsv::class)->confirm($this->workspace, $id));

        return Queue::pushed(SendCsvInvitation::class)->all();
    }

    public function test_preview_is_durable_private_and_identical_upload_is_idempotent(): void
    {
        $id = $this->preview();
        $this->assertSame($id, $this->preview());
        $this->get($this->path.'?operation='.$id)->assertOk()->assertInertia(fn (Assert $p) => $p->component('management/user-csv')->where('operation.items.0.email', 'new@example.test')->where('operation.state', 'preview'));
        $this->assertSame(0, DB::table('user_csv_operations')->count()); // RLS without verified scope.
        $this->within(function () use ($id) {
            app(UserCsv::class)->view($id, $this->workspace);
            $row = DB::table('user_csv_rows')->first();
            $this->assertStringNotContainsString('new@example.test', $row->private_content);
        });
        $this->post('/locale', ['locale' => 'en', 'return_to' => $this->path, 'operation' => $id])->assertRedirect($this->path.'?operation='.$id);
        Queue::assertNothingPushed();
        $this->assertNull(User::where('email', 'new@example.test')->first());
    }

    public function test_import_uses_invitations_and_duplicate_dispatch_never_resends(): void
    {
        $id = $this->preview();
        $jobs = $this->confirm($id);
        Mail::shouldReceive('raw')->once()->andReturn(null);
        $this->assertCount(1, $jobs);
        $this->confirm($id);
        Queue::assertPushed(SendCsvInvitation::class, 1);
        auth()->logout(); // Worker uses verified job context, never a browser impersonation.
        $jobs[0]->handle(app(UserCsv::class));
        $jobs[0]->handle(app(UserCsv::class));
        $this->assertNull(User::where('email', 'new@example.test')->first());
        $this->actingAs($this->admin);
        $view = $this->within(fn () => app(UserCsv::class)->view($id, $this->workspace));
        $this->assertSame('completed', $view['state']);
        $this->assertSame(1, $view['counts']['sent']);
        $this->within(fn () => $this->assertSame(1, DB::table('invitations')->where('workspace_id', $this->workspace)->count()));
    }

    public function test_existing_scope_and_pending_invitations_skip_without_overwriting_identity(): void
    {
        $original = $this->member->name;
        $id = $this->preview("email,name\n{$this->member->email},Overwrite attempt\nnew@example.test,Other\nnew@example.test,Duplicate\n");
        $v = $this->within(fn () => app(UserCsv::class)->view($id, $this->workspace));
        $this->assertSame(1, $v['counts']['already_scoped']);
        $this->assertSame(1, $v['counts']['duplicate_skipped']);
        Mail::shouldReceive('raw')->once()->andReturn(null);
        $this->confirm($id)[0]->handle(app(UserCsv::class));
        $this->assertSame($original, $this->member->fresh()->name);
        $next = $this->preview("email\nnew@example.test\n");
        $v = $this->within(fn () => app(UserCsv::class)->view($next, $this->workspace));
        $this->assertSame(1, $v['counts']['already_scoped']);
    }

    public function test_preview_does_not_disclose_an_account_outside_the_workspace(): void
    {
        User::factory()->create(['email' => 'elsewhere@example.test']);
        $id = $this->preview("email\nelsewhere@example.test\n");
        $v = $this->within(fn () => app(UserCsv::class)->view($id, $this->workspace));
        $this->assertSame(['ready' => 1], $v['counts']);
    }

    public function test_invalid_rows_require_correction_before_any_job_can_be_dispatched(): void
    {
        $id = $this->preview("email,name,role\nnew@example.test,Name,admin\n");
        $this->post($this->path.'/'.$id.'/confirm', ['send_invitations' => '1'])->assertSessionHasErrors('file');
        Queue::assertNothingPushed();
        $this->post($this->path.'/preview', ['file' => UploadedFile::fake()->createWithContent('users.csv', "email\nnew@example.test\n"), 'delimiter' => 'comma', 'duplicates' => 'skip'])->assertRedirect();
        Mail::assertNothingSent();
    }

    public function test_revoked_manager_and_expired_recent_auth_grant_block_queued_work(): void
    {
        $jobs = $this->confirm($this->preview());
        DB::connection('migrator')->table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->admin->id)->update(['role' => 'member']);
        $jobs[0]->handle(app(UserCsv::class));
        Mail::assertNothingSent();
        DB::connection('migrator')->table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->admin->id)->update(['role' => 'admin']);
        $id = $this->preview("email\nsecond@example.test\n");
        $jobs = $this->confirm($id);
        $this->travel(61)->minutes();
        $jobs[1]->handle(app(UserCsv::class));
        Mail::assertNothingSent();
        $v = $this->within(fn () => app(UserCsv::class)->view($id, $this->workspace));
        $this->assertSame(1, $v['counts']['blocked']);
    }

    public function test_uncertain_smtp_acceptance_is_retained_and_not_retried(): void
    {
        $id = $this->preview();
        $job = $this->confirm($id)[0];
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('SIMULATED SMTP disconnected'));
        $job->handle(app(UserCsv::class));
        $job->handle(app(UserCsv::class));
        $v = $this->within(fn () => app(UserCsv::class)->view($id, $this->workspace));
        $this->assertSame('needs_review', $v['state']);
        $this->assertSame(1, $v['counts']['uncertain']);
    }

    public function test_private_export_has_scope_formula_protection_expiry_and_live_download_authorization(): void
    {
        $this->member->forceFill(['name' => '=HYPERLINK("invalid")'])->save();
        User::factory()->create(['email' => 'foreign@example.test']);
        $id = $this->within(fn () => app(UserCsv::class)->export($this->workspace, ','));
        $r = $this->get($this->path.'/'.$id.'/download')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString("'=HYPERLINK", $r->getContent());
        $this->assertStringNotContainsString('foreign@example.test', $r->getContent());
        $this->assertStringNotContainsString('password', $r->getContent());
        $this->actingAs($this->member)->get($this->path.'/'.$id.'/download')->assertForbidden();
        $this->actingAs($this->admin);
        $this->travel(61)->minutes();
        $this->get($this->path.'/'.$id.'/download')->assertNotFound();
    }

    public function test_cross_workspace_import_cannot_be_viewed_or_confirmed_and_member_cannot_access_csv(): void
    {
        $id = $this->preview();
        $other = (string) Str::uuid();
        DB::connection('migrator')->table('workspaces')->insert(['id' => $other, 'tenant_id' => $this->tenant, 'name' => 'Other']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $other, 'user_id' => $this->admin->id]);
        $path = str_replace($this->workspace, $other, $this->path);
        $this->get($path.'?operation='.$id)->assertNotFound();
        $this->post($path.'/'.$id.'/confirm', ['send_invitations' => '1'])->assertNotFound();
        $this->actingAs($this->member)->get($this->path)->assertForbidden();
        $this->get('/operator/users/csv')->assertForbidden();
    }

    public function test_retention_only_removes_expired_private_contents_and_preserves_audit_and_status(): void
    {
        $id = $this->preview();
        $fresh = $this->within(fn () => app(UserCsv::class)->export($this->workspace, ';'));
        DB::connection('migrator')->table('user_csv_operations')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('users:purge-expired-csv')->assertExitCode(0);
        $old = DB::connection('migrator')->table('user_csv_rows')->where('operation_id', $id)->first();
        $this->assertNull($old->private_content);
        $this->assertSame('ready', $old->state);
        $this->assertNotNull(DB::connection('migrator')->table('user_csv_operations')->where('id', $fresh)->value('private_content'));
        $this->assertSame(2, DB::connection('migrator')->table('management_events')->whereIn('type', ['users.csv_previewed', 'users.csv_exported'])->count());
    }

    public function test_authorized_manager_in_another_tenant_cannot_fetch_an_operation_and_revoked_creator_cannot_download(): void
    {
        $id = $this->preview();
        $export = $this->within(fn () => app(UserCsv::class)->export($this->workspace, ','));
        $tenant = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        $db = DB::connection('migrator');
        $db->table('tenants')->insert(['id' => $tenant, 'name' => 'Foreign synthetic tenant']);
        $db->table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $this->admin->id, 'role' => 'admin']);
        $db->table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Foreign workspace']);
        $db->table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $this->admin->id]);
        $path = '/tenants/'.$tenant.'/workspaces/'.$workspace.'/administration/users/csv';
        $this->get($path.'?operation='.$id)->assertNotFound();
        $this->get($path.'/'.$export.'/download')->assertNotFound();
        $db->table('tenant_memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->admin->id)->update(['role' => 'member']);
        $this->get($this->path.'/'.$export.'/download')->assertForbidden();
    }

    public function test_durable_recovery_only_publishes_unclaimed_rows(): void
    {
        $id = $this->preview("email\none@example.test\ntwo@example.test\n");
        $jobs = $this->confirm($id);
        Mail::shouldReceive('raw')->once()->andReturn(null);
        $jobs[0]->handle(app(UserCsv::class));
        Queue::fake();
        app(UserCsv::class)->drain();
        Queue::assertPushed(SendCsvInvitation::class, 1);
        Queue::assertPushed(SendCsvInvitation::class, fn ($job) => $job->row === $jobs[1]->row);
    }

    public function test_concurrent_duplicate_workers_create_one_invitation_only(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl for actual concurrent worker dispatch.');
        }
        $id = $this->preview();
        $job = $this->confirm($id)[0];
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $pids = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::purge('pgsql');
                    $job->handle(app(UserCsv::class));
                    exit(0);
                } catch (\Throwable) {
                    exit(1);
                }
            }
            $this->assertGreaterThan(0, $pid);
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->within(function () use ($id) {
            $v = app(UserCsv::class)->view($id, $this->workspace);
            $this->assertSame(['sent' => 1], $v['counts']);
            $this->assertSame(1, DB::table('invitations')->where('workspace_id', $this->workspace)->count());
        });
    }
}
