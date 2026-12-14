<?php

namespace Tests\Feature\Platform;

use App\Contracts\RegulatoryContext;
use App\Contracts\ScopedDraftReference;
use App\Contracts\ScopedDraftSource;
use App\Infrastructure\AI\GuardedRequest;
use App\Jobs\ExecuteAIRun;
use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\AI\ScopedDrafts;
use App\Platform\Tenancy\TenantContext;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ScopedDraftsTest extends TestCase
{
    use DatabaseMigrations;

    private const INPUT = 'Synthetic approved follow-up input.';

    private const OUTPUT = 'Synthetic private draft result.';

    private const MODEL = 'gpt-6.1-sol';

    private User $owner;

    private string $tenant;

    private string $workspace;

    private string $project;

    private ScopedDraftReference $reference;

    private DraftSourceFixture $source;

    private array $transport = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        config(['ai.serialized_request_guard' => true, 'ai.private_packages_path' => null, 'ai.core_license_directory' => null]);
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic draft tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Synthetic draft workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->owner->id]);
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->within(function (): void {
            $this->project = app(Profiles::class)->create($this->workspace, 'Synthetic draft project', 'writing');
            app(Credentials::class)->write($this->workspace, 'synthetic-no-provider-key',
                [['id' => self::MODEL, 'tools' => true, 'web_search' => false, 'context_tokens' => 24000, 'max_output_tokens' => 256]], true, self::MODEL);
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });
        $this->reference = new ScopedDraftReference('fixture.drafts', (string) Str::uuid(), 'review-1', hash('sha256', self::INPUT));
        $this->source = new DraftSourceFixture($this->workspace, $this->project, $this->owner->id, $this->reference);
        app()->instance(DraftSourceFixture::class, $this->source);
        app()->tag([DraftSourceFixture::class], ScopedDrafts::TAG);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    public function test_source_binding_is_required_and_must_be_unambiguous(): void
    {
        $unknown = new ScopedDraftReference('fixture.absent', (string) Str::uuid(), 'review-1', hash('sha256', self::INPUT));
        $this->reject(fn () => $this->submit($unknown), 403, 'scoped_draft_source_unavailable');

        app()->instance('fixture.duplicate-draft-policy', clone $this->source);
        app()->tag(['fixture.duplicate-draft-policy'], ScopedDrafts::TAG);
        $this->reject(fn () => $this->submit(), 403, 'scoped_draft_source_conflict');

        $this->assertInventory(0, 0, 0);
        Http::assertNothingSent();
    }

    public function test_regulatory_evidence_requirement_rejects_before_reservation_or_provider(): void
    {
        $policy = new DraftRegulatoryFixture('Synthetic regulated record outside the source scope.');
        app()->instance(RegulatoryContext::class, $policy);
        $this->installTerminal();

        $this->reject(fn () => $this->submit(), 422, 'scoped_draft_regulatory_inputs_unavailable');

        $this->assertSame(1, $policy->selections);
        $this->assertSame([], $this->transport);
        $this->assertInventory(0, 0, 0);
        Queue::assertNothingPushed();
    }

    public function test_governance_instructions_dispatch_and_required_output_verification_still_applies(): void
    {
        $policy = new DraftRegulatoryFixture('');
        app()->instance(RegulatoryContext::class, $policy);
        $this->installTerminal();
        $run = $this->submit();
        $conversation = $this->runRow($run)->conversation_id;
        $this->execute($run);

        $this->assertSame(['count', 'generation'], array_column($this->transport, 'kind'));
        foreach ($this->transport as $request) {
            $this->assertStringContainsString(DraftRegulatoryFixture::INSTRUCTION, $request['body']);
            $this->assertStringContainsString(self::INPUT, $request['body']);
            $this->assertEmpty(json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR)['tools'] ?? []);
        }
        $this->assertGreaterThanOrEqual(2, $policy->checks);
        $this->assertSame('regulatory_citation_unconfirmed', $this->runRow($run)->error_code);
        $this->assertNull($this->draftResult($run)['output']);
        $this->getJson($this->url().'/conversations/'.$conversation)->assertOk()->assertDontSee(self::OUTPUT);
        $this->get($this->url().'/runs/'.$run.'/events')->assertOk()->assertDontSee(self::OUTPUT);
        $this->assertInventory(1, 1, 1);
    }

    public function test_identical_replay_reuses_the_run_and_rejects_conflicting_revision_or_content(): void
    {
        $this->installTerminal();
        $run = $this->submit();
        $this->assertSame($run, $this->submit());
        $this->reject(fn () => $this->submit(new ScopedDraftReference($this->reference->module, $this->reference->operation,
            'review-2', $this->reference->contentSha256)), 409, 'scoped_draft_operation_conflict');
        $changed = 'Synthetic modified content.';
        $this->reject(fn () => $this->submit(new ScopedDraftReference($this->reference->module, $this->reference->operation,
            $this->reference->revision, hash('sha256', $changed)), $changed), 409, 'scoped_draft_operation_conflict');
        $this->reject(fn () => $this->submit($this->reference, $changed), 422, 'scoped_draft_content_mismatch');
        Queue::assertPushed(ExecuteAIRun::class, 1);

        $this->execute($run);
        $this->assertSame($run, $this->submit());
        $this->execute($run);

        $this->assertSame(self::OUTPUT, $this->draftResult($run)['output']);
        $this->assertCount(1, $this->draftResult($run)['usage']);
        $this->assertSame(['count', 'generation'], array_column($this->transport, 'kind'));
        $this->assertInventory(1, 1, 1);
    }

    public function test_concurrent_identical_submissions_share_one_run_conversation_and_hold(): void
    {
        $this->assertTrue(function_exists('pcntl_fork'), 'Concurrency requires pcntl on the PostgreSQL test runner.');
        DB::purge('pgsql');
        DB::purge('migrator');
        $children = [];
        foreach ([1, 2] as $_) {
            [$parent, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            $this->assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($parent);
                foreach ($children as [, $other]) {
                    fclose($other);
                }
                fread($worker, 1);
                try {
                    fwrite($worker, $this->submit());
                    exit(0);
                } catch (\Throwable $e) {
                    fwrite($worker, $e::class.': '.$e->getMessage());
                    exit(1);
                }
            }
            fclose($worker);
            stream_set_timeout($parent, 30);
            $children[] = [$pid, $parent];
        }
        foreach ($children as [, $socket]) {
            fwrite($socket, '1');
        }
        $runs = [];
        foreach ($children as [$pid, $socket]) {
            $result = stream_get_contents($socket);
            fclose($socket);
            pcntl_waitpid($pid, $exit);
            $this->assertTrue(pcntl_wifexited($exit));
            $this->assertSame(0, pcntl_wexitstatus($exit), $result);
            $runs[] = $result;
        }

        $this->assertTrue(Str::isUuid($runs[0]));
        $this->assertSame($runs[0], $runs[1]);
        $this->assertInventory(1, 1, 0);
        $this->installTerminal();
        foreach ($runs as $run) {
            $this->execute($run);
        }
        $this->assertSame(['count', 'generation'], array_column($this->transport, 'kind'));
        $this->assertInventory(1, 1, 1);
    }

    #[DataProvider('dispatchStages')]
    public function test_revocation_at_the_terminal_dispatch_boundary(string $stage): void
    {
        $run = $this->submit();
        $this->installTerminal(function (string $purpose) use ($stage): void {
            if ($stage === $purpose) {
                $this->source->allowed = false;
            }
        });

        $this->execute($run);

        $this->assertSame($stage === 'count' ? [] : ['count'], array_column($this->transport, 'kind'));
        $this->assertSame('failed', $this->runRow($run)->state);
        $this->within(function () use ($run, $stage): void {
            $scope = app(Scope::class);
            $claim = $scope->table('ai_dispatch_claims', $this->workspace)->where('run_id', $run)->where('purpose', $stage)->firstOrFail();
            $this->assertSame('prepared', $claim->state);
            $this->assertNull($claim->evidence);
            $this->assertSame('settled', $scope->table('ai_holds', $this->workspace)->where('run_id', $run)->value('state'));
            if ($stage === 'generation') {
                $this->assertSame('not_dispatched', $scope->table('ai_attempts', $this->workspace)->where('run_id', $run)->value('state'));
            }
        });
        $this->assertInventory(1, 1, 0);
    }

    public static function dispatchStages(): array
    {
        return [['count'], ['generation']];
    }

    public function test_guard_disabled_after_admission_cannot_send_the_count(): void
    {
        $run = $this->submit();
        $this->installTerminal(function (string $purpose): void {
            if ($purpose === 'count') {
                config(['ai.serialized_request_guard' => false]);
            }
        });

        $this->execute($run);

        $this->assertSame([], $this->transport);
        $this->assertSame('failed', $this->runRow($run)->state);
        $this->assertInventory(1, 1, 0);
        $this->within(function () use ($run): void {
            $scope = app(Scope::class);
            $this->assertSame('prepared', $scope->table('ai_dispatch_claims', $this->workspace)->where('run_id', $run)->where('purpose', 'count')->value('state'));
            $this->assertSame('settled', $scope->table('ai_holds', $this->workspace)->where('run_id', $run)->value('state'));
        });
    }

    public function test_revocation_denies_direct_reads_sse_and_cancellation_while_running_and_keeps_usage(): void
    {
        $run = $this->submit();
        $conversation = $this->runRow($run)->conversation_id;
        $this->getJson($this->url().'/conversations/'.$conversation)->assertOk();
        $this->get($this->url().'/runs/'.$run.'/events')->assertOk();
        $this->getJson($this->url().'/conversations/'.$conversation.'/shares')->assertNotFound();
        $this->installTerminal(duringGeneration: function () use ($run, $conversation): void {
            $this->assertSame('running', $this->runRow($run)->state);
            $this->source->allowed = false;
            $this->assertDraftAccessDenied($run, $conversation);
            $this->assertFalse($this->runRow($run)->cancel_requested);
        });

        $this->execute($run);

        $this->assertDraftAccessDenied($run, $conversation);
        $this->assertInventory(1, 1, 1);
        $this->assertSame(['count', 'generation'], array_column($this->transport, 'kind'));
    }

    public function test_chat_keeps_ordinary_admission_replay_and_sse_with_guard_enabled(): void
    {
        $this->source->allowed = false;
        $this->installTerminal();
        $conversation = $this->within(fn () => app(Projects::class)->conversation($this->workspace, $this->project, 'Normal chat'));
        $form = ['conversation_id' => $conversation, 'provider' => 'openai', 'model' => self::MODEL, 'input' => 'Ordinary Chat fixture.', 'web_search' => false];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $endpoint = $this->url().'/projects/'.$this->project.'/runs';

        $run = $this->postJson($endpoint, $form, $headers)->assertAccepted()->json('id');
        $this->postJson($endpoint, $form, $headers)->assertAccepted()->assertJsonPath('id', $run);
        $this->execute($run);

        $this->getJson($this->url().'/conversations/'.$conversation)->assertOk()->assertSee('Ordinary Chat fixture.')->assertSee(self::OUTPUT);
        $this->get($this->url().'/runs/'.$run.'/events')->assertOk()->assertSee('message.delta')->assertSee(self::OUTPUT);
        $this->assertSame(['count', 'generation'], array_column($this->transport, 'kind'));
        $this->assertInventory(1, 1, 1);
    }

    private function assertDraftAccessDenied(string $run, string $conversation): void
    {
        $this->getJson($this->url().'/conversations/'.$conversation)->assertForbidden()->assertDontSee(self::OUTPUT);
        $this->getJson($this->url().'/runs/'.$run.'/events')->assertForbidden()->assertDontSee(self::OUTPUT);
        $this->postJson($this->url().'/runs/'.$run.'/cancel')->assertForbidden();
        $this->reject(fn () => $this->draftResult($run), 403, 'synthetic_source_revoked');
        $this->reject(fn () => $this->within(fn () => app(ScopedDrafts::class)->cancel($this->workspace, $this->project, $this->reference, $run)), 403, 'synthetic_source_revoked');
    }

    private function assertInventory(int $runs, int $holds, int $usage): void
    {
        $this->within(function () use ($runs, $holds, $usage): void {
            $scope = app(Scope::class);
            $this->assertSame($runs, $scope->table('ai_runs', $this->workspace)->count());
            $this->assertSame($runs, $scope->table('ai_conversations', $this->workspace)->count());
            $this->assertSame($holds, $scope->table('ai_holds', $this->workspace)->count());
            $this->assertSame($usage, $scope->table('ai_usage', $this->workspace)->count());
        });
    }

    private function installTerminal(?Closure $before = null, ?Closure $duringGeneration = null): void
    {
        Http::swap(new Factory);
        $handler = function ($request) use ($duringGeneration) {
            $counting = str_ends_with($request->getUri()->getPath(), '/input_tokens');
            $this->transport[] = ['kind' => $counting ? 'count' : 'generation', 'body' => (string) $request->getBody()];
            if ($counting) {
                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"object":"response.input_tokens","input_tokens":250}'));
            }
            $duringGeneration?->__invoke();
            $events = [
                ['type' => 'response.created', 'response' => ['id' => 'synthetic-draft-response']],
                ['type' => 'response.output_text.delta', 'delta' => self::OUTPUT],
                ['type' => 'response.completed', 'response' => ['id' => 'synthetic-draft-response', 'output' => [], 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]],
            ];

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(fn ($e) => 'data: '.Scope::json($e)."\n\n", $events))));
        };
        app()->instance(GuardedRequest::class, new class($handler, $before) extends GuardedRequest
        {
            public function __construct(private Closure $handler, private ?Closure $before) {}

            public function attach(PendingRequest $client, string $provider, array $request, array $body, string $purpose = 'generation'): PendingRequest
            {
                ($this->before)?->__invoke($purpose);

                return parent::attach($client, $provider, $request, $body, $purpose);
            }

            public function terminal(): callable
            {
                return $this->handler;
            }
        });
    }

    private function within(Closure $action): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $action);
    }

    private function submit(?ScopedDraftReference $source = null, string $input = self::INPUT): string
    {
        return $this->within(fn () => app(ScopedDrafts::class)->submit($this->workspace, $this->project, $source ?? $this->reference, 'openai', $input));
    }

    private function draftResult(string $run): array
    {
        return $this->within(fn () => app(ScopedDrafts::class)->result($this->workspace, $this->project, $this->reference, $run));
    }

    private function runRow(string $run): \stdClass
    {
        return $this->within(fn () => app(Scope::class)->get('ai_runs', $this->workspace, $run));
    }

    private function execute(string $run): void
    {
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->workspace, $run);
    }

    private function url(): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
    }

    private function reject(Closure $action, int $status, string $code): void
    {
        try {
            $action();
            $this->fail('Expected rejection '.$code);
        } catch (HttpException $failure) {
            $this->assertSame($status, $failure->getStatusCode());
            $this->assertSame($code, $failure->getMessage());
        }
    }
}

final class DraftSourceFixture implements ScopedDraftSource
{
    public bool $allowed = true;

    public function __construct(private string $workspace, private string $project, private int $actor, private ScopedDraftReference $reference) {}

    public function module(): string
    {
        return $this->reference->module;
    }

    public function authorize(string $workspace, string $project, ScopedDraftReference $reference, ?string $run): void
    {
        abort_unless($this->allowed && $workspace === $this->workspace && $project === $this->project
            && app(TenantContext::class)->userId() === $this->actor && $reference->freeze() === $this->reference->freeze(), 403, 'synthetic_source_revoked');
    }
}

final class DraftRegulatoryFixture implements RegulatoryContext
{
    public const INSTRUCTION = 'Synthetic regulated draft must contain citation [SYNTHETIC-42].';

    public int $selections = 0;

    public int $checks = 0;

    public function __construct(private string $evidence) {}

    public function managementLink(string $workspace, string $project): ?string
    {
        return null;
    }

    public function select(string $workspace, string $project, string $question, int $remaining): ?array
    {
        $this->selections++;

        return ['manifest' => ['required' => true, 'citations' => ['SYNTHETIC-42']],
            'instructions' => self::INSTRUCTION, 'evidence' => $this->evidence];
    }

    public function assertCurrent(string $workspace, string $project, array $manifest, bool $historical = false): void
    {
        abort_unless($manifest === ['required' => true, 'citations' => ['SYNTHETIC-42']], 403, 'synthetic_policy_changed');
        $this->checks++;
    }
}
