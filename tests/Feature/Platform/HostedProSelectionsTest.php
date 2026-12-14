<?php

namespace Tests\Feature\Platform;

use App\Contracts\HostedProductAccess;
use App\Contracts\HostedProPeriods;
use App\Contracts\HostedStorefront;
use App\Contracts\VerifiedHostedProPeriod;
use App\Jobs\ExecuteOfficialModule;
use App\Models\User;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use App\Platform\Documents\Library;
use App\Platform\Modules\HostedProSelections;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class HostedProSelectionsTest extends TestCase
{
    use DatabaseMigrations;

    private const A = 'official.fixture.alpha';

    private const B = 'official.fixture.beta';

    private const C = 'official.fixture.gamma';

    private User $admin;

    private string $tenant;

    private string $workspace;

    private string $project;

    private VerifiedHostedProPeriod $first;

    private SyntheticHostedProFeed $feed;

    private ?string $right = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Http::fake(['https://synthetic.invalid/authorized-read' => Http::response(['synthetic' => true])]);
        $this->admin = User::factory()->create();
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED Pro']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED Pro workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->admin->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->admin->id]);
        DB::setDefaultConnection('pgsql');
        $this->project = $this->within(fn () => app(Profiles::class)->create($this->workspace, 'SIMULATED project', 'writing'));
        $start = now()->startOfMonth();
        $this->first = new VerifiedHostedProPeriod('SIMULATED-hosted', $this->tenant, $start->timestamp, $start->copy()->addMonth()->timestamp);
        $this->feed = new SyntheticHostedProFeed($this->first);
        app()->instance(HostedProductAccess::class, $this->feed);
        app()->instance(HostedProPeriods::class, $this->feed);
        app()->instance(HostedStorefront::class, $this->feed);
        $compiled = [];
        foreach ([self::A, self::B, self::C, 'official.fixture.roadmap', 'official.fixture.ineligible'] as $id) {
            $compiled[$id] = ['id' => $id, 'name' => $id, 'version' => '1.0.0', 'kind' => 'skill', 'category' => 'connector', 'commercial' => true,
                'hosted_pro_eligible' => $id !== 'official.fixture.ineligible', 'release_ready' => $id !== 'official.fixture.roadmap',
                'operations' => ['read' => SyntheticHostedProviderRead::class]];
            DB::table('official_module_states')->insert(['id' => $id, 'version' => '1.0.0', 'active' => true, 'revision' => (string) Str::uuid(), 'updated_at' => now()]);
        }
        config(['ai.installation_id' => $this->first->installation, 'official_modules.compiled' => $compiled, 'official_modules.rights' => [], 'official_modules.rights_directory' => null]);
    }

    protected function tearDown(): void
    {
        if ($this->right !== null) {
            unlink($this->right);
        }
        $this->travelBack();
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $work, ?User $user = null): mixed
    {
        return app(TenantContext::class)->run(($user ?? $this->admin)->id, $this->tenant, $work);
    }

    private function edit(int $slot, string $action, ?string $product = null): void
    {
        $this->within(fn () => app(HostedProSelections::class)->change($this->feed->period->key(), $slot, $action, $product));
    }

    private function state(): array
    {
        return $this->within(fn () => app(HostedProSelections::class)->listing());
    }

    private function job(string $product, ?User $user = null): ExecuteOfficialModule
    {
        return new ExecuteOfficialModule(($user ?? $this->admin)->id, $this->tenant, $this->workspace, $this->project, $product, 'read', ['workspace' => $this->workspace, 'project' => $this->project]);
    }

    private function denied(Closure $work, int $status = 403): void
    {
        try {
            $work();
            self::fail('Expected authorization or conflict refusal');
        } catch (HttpException $exception) {
            self::assertSame($status, $exception->getStatusCode());
        }
    }

    public function test_center_uses_only_the_verified_period_and_explicitly_released_eligible_products(): void
    {
        $endpoint = '/tenants/'.$this->tenant.'/extensions/hosted-pro';
        $body = ['slot' => 1, 'action' => 'claim', 'period' => $this->first->key()];
        foreach (['connector.google_drive', 'connector.github', 'official.fixture.roadmap', 'official.fixture.ineligible'] as $product) {
            $this->postJson($endpoint, [...$body, 'product' => $product])->assertUnprocessable();
        }
        $this->feed->active = 'hosted.standard';
        $this->postJson($endpoint, [...$body, 'product' => self::A])->assertConflict();
        $this->feed->active = 'hosted.pro';
        $this->postJson($endpoint, [...$body, 'product' => self::A])->assertOk();
        $this->getJson('/extensions?tenant_id='.$this->tenant)->assertUnprocessable()->assertJsonValidationErrors('workspace_id');
        $this->get('/extensions?'.http_build_query(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('extensions/hosted')
                ->where('workspace.id', $this->workspace)
                ->where('hostedPro.slots.0.active', self::A)
                ->where('hostedPro.slots.1.active', null)
                ->where('hostedPro.period_end', $this->first->endsAt));
        $this->denied(fn () => $this->job(self::A)->handle());
        Http::assertNothingSent();
    }

    public function test_scheduled_replacement_applies_once_at_verified_renewal_and_keep_cancels_a_pending_change(): void
    {
        $this->edit(1, 'claim', self::A);
        $this->edit(2, 'claim', self::B);
        $this->edit(1, 'schedule', self::C);
        $this->edit(1, 'keep');
        self::assertNull($this->state()['slots'][0]['scheduled']);
        $this->edit(1, 'schedule', self::C);
        self::assertSame(self::A, $this->state()['slots'][0]['active']);
        self::assertSame(self::C, $this->state()['slots'][0]['scheduled']);
        $this->travelTo(Carbon::createFromTimestamp($this->first->endsAt));
        $this->feed->period = new VerifiedHostedProPeriod($this->first->installation, $this->tenant, $this->first->endsAt, now()->addMonth()->timestamp);
        config(['tests.hosted_provider_authorized' => true]);
        $this->denied(fn () => $this->job(self::A)->handle());
        $this->job(self::C)->handle();
        Http::assertSentCount(1);
        $this->edit(1, 'schedule', self::A);
        // Replaying the same verified period must not apply the new pending choice.
        $this->feed->period = clone $this->feed->period;
        self::assertSame(self::C, $this->state()['slots'][0]['active']);
        self::assertSame(self::A, $this->state()['slots'][0]['scheduled']);
        self::assertSame(self::B, $this->state()['slots'][1]['active']);
        self::assertSame(2, $this->within(fn () => DB::table('hosted_pro_extension_periods')->count()));
    }

    public function test_failed_renewal_blocks_serialized_queued_work_at_expiry_and_retains_selections(): void
    {
        $document = $this->within(fn () => app(Library::class)->create($this->workspace, $this->project, ['title' => 'SIMULATED retained document', 'content' => 'SIMULATED retained text'], (string) Str::uuid()));
        $this->edit(1, 'claim', self::A);
        $this->edit(1, 'schedule', self::C);
        $queued = unserialize(serialize($this->job(self::A)));
        config(['tests.hosted_provider_authorized' => true]);
        $queued->handle();
        $this->travelTo(Carbon::createFromTimestamp($this->first->endsAt));
        // A stale paid feed cannot extend a period even if plan status still says Pro.
        $this->denied(fn () => $queued->handle());
        self::assertNull($this->state()['slots'][0]['active']);
        self::assertSame(self::C, $this->state()['slots'][0]['scheduled']);
        self::assertSame(self::A, $this->within(fn () => DB::table('hosted_pro_extension_periods')->value('slot_one')));
        self::assertSame('SIMULATED project', $this->within(fn () => app(Scope::class)->get('ai_projects', $this->workspace, $this->project)->name));
        $export = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->project.'/documents/'.$document['id'].'/revisions/'.$document['revision']['id'].'/export?format=txt';
        $this->get($export)->assertOk()->assertDownload()->assertSee('SIMULATED retained text');
        Http::assertSentCount(1);
    }

    public function test_project_revocation_is_rechecked_and_members_cannot_change_tenant_slots(): void
    {
        $member = User::factory()->create();
        $this->edit(1, 'claim', self::A);
        $this->within(fn () => app(Participation::class)->grant($this->workspace, $this->project, $member->id, 'member'));
        config(['tests.hosted_provider_authorized' => true]);
        $job = $this->job(self::A, $member);
        $job->handle();
        $this->denied(fn () => $this->within(fn () => app(HostedProSelections::class)->change($this->first->key(), 2, 'claim', self::B), $member));
        $this->within(function () use ($member) {
            $record = DB::table('project_participants')->where('project_id', $this->project)->where('user_id', $member->id)->firstOrFail();
            app(Participation::class)->member($this->workspace, $this->project, $record->id, $record->version, null);
        });
        try {
            $job->handle();
            self::fail('A revoked project grant must stop queued dispatch');
        } catch (RecordNotFoundException) {
            Http::assertSentCount(1);
        }
    }

    public function test_independently_signed_license_survives_hosted_expiry(): void
    {
        $this->edit(1, 'claim', self::A);
        $this->right = tempnam(sys_get_temp_dir(), 'SIMULATED-pro-right-');
        chmod($this->right, 0600);
        $keys = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keys);
        $payload = Scope::json(['schema_version' => 2, 'product' => 'official-module', 'module_id' => self::A, 'installation_id' => $this->first->installation,
            'versions' => ['1.0.0'], 'not_before' => time() - 5, 'expires_at' => $this->first->endsAt + 86400, 'revoked' => false,
            'scope' => ['tenant_ids' => [$this->tenant], 'workspace_ids' => [$this->workspace], 'project_ids' => [$this->project]]]);
        file_put_contents($this->right, Scope::json(['payload' => base64_encode($payload), 'signature' => base64_encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($keys)))]));
        $hash = hash_file('sha256', $this->right);
        config(['official_modules.rights' => [self::A => $this->right], 'official_modules.issuer_key' => base64_encode($public), 'official_modules.issuer_sha256' => hash('sha256', $public), 'tests.hosted_provider_authorized' => true]);
        $this->travelTo(Carbon::createFromTimestamp($this->first->endsAt));
        self::assertNull($this->state()['slots'][0]['active']);
        $this->job(self::A)->handle();
        Http::assertSentCount(1);
        self::assertSame($hash, hash_file('sha256', $this->right));
    }

    public function test_concurrent_claims_for_the_last_slot_commit_exactly_once(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), 'The disposable Linux runner must provide pcntl.');
        $this->edit(1, 'claim', self::A);
        DB::purge('pgsql');
        DB::purge('migrator');
        $workers = [];
        foreach ([self::B, self::C] as $product) {
            $pipes = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            self::assertNotFalse($pipes);
            stream_set_timeout($pipes[0], 15);
            stream_set_timeout($pipes[1], 15);
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($pipes[0]);
                fwrite($pipes[1], "ready\n");
                if (trim((string) fgets($pipes[1])) !== 'start') {
                    exit(4);
                }
                try {
                    $this->edit(2, 'claim', $product);
                    exit(0);
                } catch (HttpException $exception) {
                    exit($exception->getStatusCode() === 409 ? 2 : 3);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            fclose($pipes[1]);
            $workers[$pid] = $pipes[0];
        }
        foreach ($workers as $pipe) {
            self::assertSame("ready\n", fgets($pipe));
        }
        foreach ($workers as $pipe) {
            fwrite($pipe, "start\n");
            fclose($pipe);
        }
        $outcomes = [];
        foreach (array_keys($workers) as $pid) {
            pcntl_waitpid($pid, $status);
            $outcomes[] = pcntl_wexitstatus($status);
        }
        sort($outcomes);
        self::assertSame([0, 2], $outcomes);
        self::assertContains($this->state()['slots'][1]['active'], [self::B, self::C]);
        self::assertSame(1, $this->within(fn () => DB::table('hosted_pro_extension_periods')->count()));
    }
}

final class SyntheticHostedProFeed implements HostedProductAccess, HostedProPeriods, HostedStorefront
{
    public ?string $active = 'hosted.pro';

    public function __construct(public VerifiedHostedProPeriod $period) {}

    public function planForTenant(string $tenant): ?string
    {
        return $tenant === $this->period->tenant ? 'hosted.pro' : null;
    }

    public function tierForTenant(string $tenant): ?string
    {
        return $this->planForTenant($tenant);
    }

    public function activePlanForTenant(string $tenant): ?string
    {
        return $tenant === $this->period->tenant ? $this->active : null;
    }

    public function currentForTenant(string $tenant): ?VerifiedHostedProPeriod
    {
        return $tenant === $this->period->tenant ? $this->period : null;
    }
}

final class SyntheticHostedProviderRead
{
    public function handle(array $payload): void
    {
        app(Scope::class)->get('ai_projects', $payload['workspace'], $payload['project']);
        abort_unless(config('tests.hosted_provider_authorized') === true, 403, 'synthetic_provider_grant_required');
        Http::get('https://synthetic.invalid/authorized-read')->throw();
    }
}
