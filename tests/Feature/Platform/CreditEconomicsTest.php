<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\DispatchCancelled;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Provider;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Credits\CreditReports;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Processing\AudioProbe;
use App\Platform\Processing\Broker;
use App\Platform\Processing\Processor;
use App\Platform\Processing\Settings;
use App\Platform\Processing\Voice;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CreditEconomicsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $other;

    private string $tenant;

    private string $workspace;

    private string $otherTenant;

    private string $otherWorkspace;

    private string $project;

    private string $conversation;

    private CreditFixtureProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->other = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        $this->otherTenant = (string) Str::uuid();
        $this->otherWorkspace = (string) Str::uuid();
        foreach ([[$this->tenant, $this->workspace, $this->owner], [$this->otherTenant, $this->otherWorkspace, $this->other]] as [$t,$w,$u]) {
            DB::table('tenants')->insert(['id' => $t, 'name' => 'Synthetic credit tenant']);
            DB::table('tenant_memberships')->insert(['tenant_id' => $t, 'user_id' => $u->id, 'role' => 'admin']);
            DB::table('workspaces')->insert(['id' => $w, 'tenant_id' => $t, 'name' => 'Synthetic credit workspace']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $t, 'workspace_id' => $w, 'user_id' => $u->id]);
        }
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->workspace, 'Synthetic economics project', 'writing');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->workspace, ['project_id' => $this->project, 'title' => 'Synthetic', 'created_by' => $this->owner->id]);
            foreach (['openai', 'anthropic', 'gemini', 'xai'] as $p) {
                app(Credentials::class)->write($this->workspace, 'synthetic-key-'.$p, [['id' => $this->model($p), 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true, null, $p);
            }
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
        });
        $this->provider = new CreditFixtureProvider;
        $this->app->instance(Provider::class, $this->provider);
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

    private function route(): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace;
    }

    private function model(string $provider): string
    {
        return match ($provider) {
            'anthropic' => 'claude-haiku-5-5', 'gemini' => 'gemini-3.8-flash', 'xai' => 'grok-4.7', default => 'configured-credit-model'
        };
    }

    private function dates(): array
    {
        return ['effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => now()->addDay()->toIso8601String()];
    }

    private function rate(string $p = 'openai', array $change = []): string
    {
        return app(CreditSettings::class)->publishRate([...$this->dates(), 'provider' => $p, 'api' => UsageNormalizer::api($p), 'model' => $this->model($p), 'currency' => 'USD', 'input_ceiling' => 2000000, 'service_tier' => 'standard', 'synthetic' => true, 'source_reference' => 'Synthetic fixture only', 'prices' => ['input' => '1', 'cached_input' => '0.5', 'cache_write_5m' => '1.25', 'cache_write_1h' => '2', 'cache_write_unknown' => '2', 'output' => '2', 'web_search_call' => '1'], ...$change]);
    }

    private function policy(array $change = []): string
    {
        return app(CreditSettings::class)->publishPolicy([...$this->dates(), 'name' => 'Synthetic 300% policy', 'kind' => 'licensed_hosted', 'debit_enabled' => true, 'authorized' => true, 'currency' => 'USD', 'markup_bps' => 30000, 'rounding' => 'ceil', 'credit_value' => '0.01', 'max_credits_per_attempt' => 10000, 'account_scope' => 'workspace', 'waive_free' => false, 'excluded_costs' => ['infrastructure', 'taxes', 'payment_fees', 'storage', 'support'], 'license_reference' => 'SYNTHETIC; not a Core license', ...$change]);
    }

    private function enable(int $balance = 1000, array $change = []): string
    {
        $p = $this->policy($change);
        $this->within(function () use ($p, $balance) {
            app(CreditSettings::class)->bind($this->workspace, $p, 0);
            if ($balance > 0) {
                app(PlanFoundation::class)->adjust($this->owner->id, $balance, 'Synthetic initial credits', 'workspace', $this->workspace, (string) Str::uuid());
            }
        });

        return $p;
    }

    private function submit(string $p = 'openai', ?string $key = null): string
    {
        return $this->within(fn () => app(Gateway::class)->submit($this->workspace, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Synthetic bounded request', 'model' => $this->model($p), 'provider' => $p, 'web_search' => false], $key ?? (string) Str::uuid())->id);
    }

    private function execute(string $run): void
    {
        app(Runtime::class)->execute($this->owner->id, $this->tenant, $this->workspace, $run);
    }

    private function wallet(): object
    {
        return DB::table('plan_accounts')->where('user_id', $this->owner->id)->where('scope_key', 'workspace:'.$this->workspace)->firstOrFail();
    }

    public function test_default_byok_and_free_do_not_automatically_debit_hosted_credits(): void
    {
        $r = $this->submit();
        $this->execute($r);
        $this->within(function () use ($r) {
            $this->assertSame('completed', app(Scope::class)->get('ai_runs', $this->workspace, $r)->state);
            $this->assertSame(0, DB::table('credit_entries')->count());
            $this->assertSame(0, DB::table('plan_accounts')->count());
            $this->assertSame('unpriced_byok', DB::table('credit_reservations')->value('state'));
        });
        $this->assertSame(1, $this->provider->calls);
    }

    public function test_each_provider_settles_once_from_its_own_reported_usage_semantics(): void
    {
        $this->enable();
        foreach (['openai', 'anthropic', 'gemini', 'xai'] as $p) {
            $this->rate($p);
            $r = $this->submit($p);
            $this->execute($r);
            $this->execute($r);
            $this->within(function () use ($r, $p) {
                $run = app(Scope::class)->get('ai_runs', $this->workspace, $r);
                $this->assertSame('completed', $run->state, $p.': '.($run->error_code ?? 'no error code'));
                $e = app(CreditEngine::class)->forRun($this->workspace, $r);
                $this->assertSame(1, DB::table('credit_settlements')->where('execution_id', $e->id)->count());
                $this->assertSame(0, $this->wallet()->credit_reserved);
            });
        }
        $this->within(function () {
            $this->assertSame(996, $this->wallet()->credit_balance);
            $this->assertSame(4, DB::table('credit_entries')->where('kind', 'provider_usage')->count());
        });
        $this->assertSame(4, $this->provider->calls);
    }

    public function test_duplicate_admission_and_duplicate_receipt_do_not_duplicate_reservations_or_debits(): void
    {
        $this->rate();
        $this->enable();
        $key = (string) Str::uuid();
        $r = $this->submit(key: $key);
        $this->assertSame($r, $this->submit(key: $key));
        $this->execute($r);
        $this->within(function () use ($r) {
            $a = DB::table('ai_attempts')->where('run_id', $r)->firstOrFail();
            app(CreditEngine::class)->receiveRun($this->workspace, $r, $a->id, CreditFixtureProvider::usage('openai'), 'provider_reported');
            $this->assertSame(1, DB::table('credit_settlements')->count());
            $this->assertSame(1, DB::table('credit_entries')->where('kind', 'provider_usage')->count());
            $this->assertSame(999, $this->wallet()->credit_balance);
        });
    }

    public function test_unused_reservation_is_released_after_actual_usage_without_releasing_other_holds(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->within(fn () => $this->assertGreaterThan(1, $this->wallet()->credit_reserved));
        $this->execute($r);
        $this->within(function () {
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(999, $this->wallet()->credit_balance);
            $this->assertSame(1, DB::table('credit_entries')->where('delta', -1)->count());
        });
    }

    public function test_queued_stop_releases_only_unsent_credits_and_never_dispatches(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->within(fn () => app(Runtime::class)->cancel($this->workspace, $r));
        $this->execute($r);
        $this->within(function () use ($r) {
            $this->assertSame('cancelled', app(Scope::class)->get('ai_runs', $this->workspace, $r)->state);
            $this->assertSame(1000, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(0, DB::table('credit_settlements')->count());
        });
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_stop_with_known_partial_usage_preserves_text_and_charges_actual_usage(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->provider->before = function () use ($r) {
            $this->within(fn () => app(Runtime::class)->cancel($this->workspace, $r));
        };
        $this->execute($r);
        $this->within(function () use ($r) {
            $run = app(Scope::class)->get('ai_runs', $this->workspace, $r);
            $this->assertSame('cancelled', $run->state);
            $this->assertSame('Synthetic partial answer.', $run->output);
            $this->assertSame(999, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
        });
    }

    public function test_uncertain_outcome_retains_both_holds_until_a_reliable_late_receipt(): void
    {
        $this->rate();
        $this->enable();
        $this->provider->outcome = 'uncertain';
        $r = $this->submit();
        $this->execute($r);
        $held = $this->within(function () use ($r) {
            $this->assertSame('reconciling', app(Scope::class)->get('ai_runs', $this->workspace, $r)->state);
            $this->assertSame(1000, $this->wallet()->credit_balance);

            return $this->wallet()->credit_reserved;
        });
        $this->assertGreaterThan(0, $held);
        $this->within(function () use ($r) {
            $a = DB::table('ai_attempts')->where('run_id', $r)->firstOrFail();
            app(Runtime::class)->reconcile($this->workspace, $r, $a->id, CreditFixtureProvider::usage('openai'), 'Synthetic reliable late receipt; no external call');
            $this->assertSame(999, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(1, DB::table('ai_usage')->count());
            $this->assertSame(1, DB::table('credit_settlements')->count());
        });
        $this->assertSame(1, $this->provider->calls);
    }

    public function test_known_generation_with_incomplete_financial_metadata_stays_completed_and_late_pricing_is_once_only(): void
    {
        $this->rate();
        $this->enable();
        $this->provider->missingCache = true;
        $r = $this->submit();
        $this->execute($r);
        $this->within(function () use ($r) {
            $this->assertSame('completed', app(Scope::class)->get('ai_runs', $this->workspace, $r)->state);
            $this->assertSame(1000, $this->wallet()->credit_balance);
            $this->assertGreaterThan(0, $this->wallet()->credit_reserved);
            $a = DB::table('ai_attempts')->where('run_id', $r)->firstOrFail();
            $before = DB::table('ai_usage')->value('usage');
            app(CreditEngine::class)->receiveRun($this->workspace, $r, $a->id, CreditFixtureProvider::usage('openai'), 'operator_reviewed', 'SYNTHETIC late cache receipt');
            app(CreditEngine::class)->receiveRun($this->workspace, $r, $a->id, CreditFixtureProvider::usage('openai'), 'operator_reviewed', 'SYNTHETIC duplicate');
            $this->assertSame($before, DB::table('ai_usage')->value('usage'));
            $this->assertSame(999, $this->wallet()->credit_balance);
            $this->assertSame(2, DB::table('credit_usage_receipts')->count());
        });
        $this->assertSame(1, $this->provider->calls);
    }

    public function test_explicit_api_rejection_is_zero_usage_not_uncertain_acceptance(): void
    {
        $this->rate();
        $this->enable();
        $this->provider->outcome = 'rejected';
        $r = $this->submit();
        $this->execute($r);
        $this->within(function () {
            $this->assertSame(1000, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(0, DB::table('credit_settlements')->value('credits'));
        });
    }

    public function test_rates_and_policies_are_frozen_and_expired_new_requests_do_not_fall_back_to_old_prices(): void
    {
        $first = $this->rate();
        $policy = $this->enable();
        $r = $this->submit();
        $this->rate(change: ['previous_id' => $first, 'prices' => ['input' => '10', 'cached_input' => '5', 'output' => '20']]);
        $this->policy(['previous_id' => $policy, 'name' => 'Future pricing', 'markup_bps' => 40000]);
        $this->execute($r);
        $this->within(function () use ($r, $first, $policy) {
            $f = Scope::decode(app(CreditEngine::class)->forRun($this->workspace, $r)->snapshot);
            $this->assertSame($first, $f['rate']['id']);
            $this->assertSame($policy, $f['policy']['id']);
            $this->assertSame(999, $this->wallet()->credit_balance);
        });
        $this->travel(2)->days();
        try {
            $this->submit();
            $this->fail('Expired configured debit policy must fail closed');
        } catch (HttpException $e) {
            $this->assertSame('credit_policy_not_effective', $e->getMessage());
        }
        $this->travelBack();
    }

    public function test_licensed_markup_floor_and_custom_override_are_explicit(): void
    {
        try {
            $this->policy(['markup_bps' => 29999]);
            $this->fail('Below minimum');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        try {
            $this->policy(['kind' => 'custom_hosted', 'markup_bps' => 10000, 'license_reference' => null]);
            $this->fail('Override reason required');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $id = $this->policy(['kind' => 'custom_hosted', 'markup_bps' => 10000, 'license_reference' => null, 'override_reason' => 'Synthetic explicit custom policy']);
        $this->assertSame(10000, app(CreditSettings::class)->policy($id)['markup_bps']);
    }

    public function test_rate_effective_times_keep_their_offset_with_a_local_application_clock(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/Sao_Paulo');
        $this->travelTo(CarbonImmutable::parse('2026-11-17T01:20:00Z'));
        try {
            $dates = ['effective_from' => '2026-11-17T00:46:00Z', 'effective_until' => '2026-11-17T02:00:00Z'];
            $current = ['anthropic' => $this->rate('anthropic', $dates), 'openai' => $this->rate('openai', $dates)];
            $this->rate('anthropic', [...$dates, 'previous_id' => $current['anthropic'], 'effective_from' => '2026-11-17T01:30:00Z']);
            $this->enable(change: ['kind' => 'byok', ...$dates]);

            $this->within(function () use ($current) {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                $this->assertSame('-03:00', now()->format('P'));
                foreach ($current as $provider => $rate) {
                    $funding = app(CreditSettings::class)->freeze($this->workspace, $provider, UsageNormalizer::api($provider), $this->model($provider), false);
                    $this->assertSame($rate, $funding['rate']['id']);
                }
            });
        } finally {
            $this->travelBack();
            date_default_timezone_set($timezone);
        }
    }

    public function test_free_subsidy_is_explicit_and_byok_observation_does_not_spend_internal_credits(): void
    {
        $this->rate();
        $this->enable(1000, ['waive_free' => true]);
        $r = $this->submit();
        $this->execute($r);
        $this->within(function () {
            $this->assertSame(1000, $this->wallet()->credit_balance);
            $this->assertSame(0, DB::table('credit_settlements')->value('credits'));
            $this->assertGreaterThan(0, (int) DB::table('credit_settlements')->value('cost_nanos'));
        });
    }

    public function test_missing_rate_or_currency_mismatch_blocks_debit_without_provider_work(): void
    {
        $this->rate(change: ['currency' => 'BRL']);
        $this->enable();
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('credit_rate_missing_or_stale');
        try {
            $this->submit();
        } finally {
            $this->assertSame(0, $this->provider->calls);
            $this->within(fn () => $this->assertSame(0, DB::table('ai_runs')->count()));
        }
    }

    public function test_manual_withdrawal_cannot_consume_reserved_credits(): void
    {
        $this->rate();
        $this->enable(15);
        $this->submit();
        $this->expectException(HttpException::class);
        $this->within(fn () => app(PlanFoundation::class)->adjust($this->owner->id, -10, 'Synthetic withdrawal blocked by held usage', 'workspace', $this->workspace, (string) Str::uuid()));
    }

    public function test_concurrent_admissions_cannot_spend_the_same_available_credits(): void
    {
        $this->rate();
        $this->enable(15);
        DB::purge('pgsql');
        DB::purge('migrator');
        $conversations = [$this->conversation, $this->within(fn () => app(Scope::class)->insert('ai_conversations', $this->workspace, ['project_id' => $this->project, 'title' => 'Second synthetic', 'created_by' => $this->owner->id]))];
        $pids = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    $this->conversation = $conversations[$i];
                    $this->submit();
                    exit(0);
                } catch (HttpException $e) {
                    exit($e->getMessage() === 'credit_balance_insufficient' ? 2 : 3);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            $pids[] = $pid;
        }
        $results = [];
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $results[] = pcntl_wexitstatus($status);
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        sort($results);
        $this->assertSame([0, 2], $results);
        $this->within(function () {
            $this->assertSame(1, DB::table('ai_runs')->count());
            $this->assertLessThanOrEqual(15, $this->wallet()->credit_reserved);
            $this->assertSame(15, $this->wallet()->credit_balance);
        });
    }

    public function test_credit_records_are_tenant_isolated_and_immutable(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->execute($r);
        $this->assertSame(0, DB::table('credit_executions')->count());
        app(TenantContext::class)->run($this->other->id, $this->otherTenant, fn () => $this->assertSame(0, DB::table('credit_settlements')->count()));
        $this->expectException(QueryException::class);
        $this->within(fn () => DB::table('credit_settlements')->update(['credits' => 0]));
    }

    public function test_c2_proven_unsent_cancellation_releases_only_its_attached_credit_reservation(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->provider->beforeDispatch = fn () => $this->within(fn () => app(Runtime::class)->cancel($this->workspace, $r));
        $this->execute($r);
        $this->execute($r);
        $this->within(function () use ($r) {
            $this->assertSame('cancelled', app(Scope::class)->get('ai_runs', $this->workspace, $r)->state);
            $this->assertSame('cancelled_before_dispatch', DB::table('ai_attempts')->value('state'));
            $this->assertSame(1000, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame('released', DB::table('credit_reservations')->value('state'));
            $this->assertNotNull(DB::table('credit_reservations')->value('attempt_id'));
            $this->assertSame(0, DB::table('credit_settlements')->count());
            $this->assertSame(0, DB::table('credit_usage_receipts')->count());
            $this->assertSame(0, DB::table('ai_usage')->count());
        });
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_c2_untrusted_cancellation_error_keeps_unknown_holds_and_cannot_claim_not_dispatched(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->provider->beforeDispatch = function () use ($r) {
            $this->within(fn () => app(Runtime::class)->cancel($this->workspace, $r));
            throw new \RuntimeException('cancelled_before_dispatch');
        };
        $this->execute($r);
        $this->within(function () use ($r) {
            $this->assertSame('reconciling', app(Scope::class)->get('ai_runs', $this->workspace, $r)->state);
            $this->assertGreaterThan(0, $this->wallet()->credit_reserved);
            $this->assertSame(1000, $this->wallet()->credit_balance);
            $this->assertSame(0, DB::table('ai_usage')->count());
            $this->assertSame(0, DB::table('credit_settlements')->count());
            try {
                app(CreditEngine::class)->releaseNotDispatched($this->workspace, $r, DB::table('ai_attempts')->value('id'));
                $this->fail('Unknown dispatch cannot be released');
            } catch (HttpException $error) {
                $this->assertSame('credit_dispatch_evidence_required', $error->getMessage());
            }
            $this->assertGreaterThan(0, $this->wallet()->credit_reserved);
        });
    }

    public function test_transcription_settles_exact_reported_audio_usage_and_replay_does_not_debit_again(): void
    {
        $this->rate(change: ['api' => 'audio-transcriptions/v1', 'model' => 'gpt-transcribe', 'prices' => ['audio_second' => '0.001']]);
        $this->enable();
        $this->app->instance(AudioProbe::class, new class extends AudioProbe
        {
            public function available(): bool
            {
                return true;
            }

            public function inspect(string $bytes): array
            {
                return ['wav' => $bytes, 'seconds' => 3.0, 'signal_present' => true];
            }
        });
        Storage::fake('local');
        Cache::put('voice-worker-heartbeat', time(), 100);
        $this->within(fn () => app(Settings::class)->save($this->workspace, 'voice', ['enabled' => true, 'backend' => 'openai', 'model' => 'gpt-transcribe', 'dimensions' => 512, 'budget_limit' => 1000, 'authorized' => true]));
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Synthetic receipt test.', 'usage' => ['type' => 'duration', 'seconds' => 3]], 200)]);
        $file = UploadedFile::fake()->createWithContent('recording.wav', 'RIFF'.str_repeat('synthetic-audio', 20));
        $id = $this->postJson($this->route().'/projects/'.$this->project.'/voice', ['audio' => $file, 'conversation_id' => $this->conversation], ['Idempotency-Key' => 'synthetic-credit-voice-0001'])->assertAccepted()->json('id');
        app(Voice::class)->execute($this->owner->id, $this->tenant, $this->workspace, $id);
        app(Voice::class)->execute($this->owner->id, $this->tenant, $this->workspace, $id);
        $this->getJson($this->route().'/projects/'.$this->project.'/voice/'.$id)->assertJsonPath('state', 'completed')->assertJsonPath('transcript', 'Synthetic receipt test.');
        $this->within(function () {
            $this->assertSame(998, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(1, DB::table('credit_settlements')->count());
            $this->assertSame(3, DB::table('ai_processing_usage')->value('units'));
        });
        Http::assertSentCount(1);
    }

    public function test_embedding_query_uses_the_existing_processor_and_settles_once(): void
    {
        $this->rate(change: ['api' => 'embeddings/v1', 'model' => 'text-embedding-3-small']);
        $this->enable();
        $id = $this->within(function () {
            app(Settings::class)->save($this->workspace, 'embedding', ['enabled' => true, 'backend' => 'openai', 'model' => 'text-embedding-3-small', 'dimensions' => 128, 'budget_limit' => 1000, 'authorized' => true]);

            return app(Broker::class)->submit($this->workspace, $this->project, 'embedding', ['kind' => 'query', 'query' => 'Synthetic bounded embedding', 'conversation_id' => $this->conversation], 'synthetic-credit-embedding-0001', 100)->id;
        });
        Http::fake(['api.openai.com/v1/embeddings' => Http::response(['model' => 'text-embedding-3-small', 'data' => [['index' => 0, 'embedding' => array_fill(0, 128, 0.1)]], 'usage' => ['prompt_tokens' => 10, 'total_tokens' => 10]], 200)]);
        app(Processor::class)->run($this->owner->id, $this->tenant, $this->workspace, $id);
        app(Processor::class)->run($this->owner->id, $this->tenant, $this->workspace, $id);
        $this->within(function () use ($id) {
            $this->assertSame('completed', app(Scope::class)->get('ai_processing_operations', $this->workspace, $id)->state);
            $this->assertSame(999, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(1, DB::table('credit_settlements')->count());
            $this->assertSame(10, DB::table('ai_processing_usage')->value('units'));
        });
        Http::assertSentCount(1);
    }

    public function test_personal_and_admin_interfaces_enforce_identity_mfa_and_workspace_boundaries(): void
    {
        $this->get('/settings/usage')->assertOk()->assertInertia(fn ($p) => $p->component('settings/usage')->has('usage.workspaces', 1)->where('usage.payments_verified', false));
        $this->get('/operator/credit-economics')->assertOk()->assertInertia(fn ($p) => $p->component('management/economics')->has('rates', 0));
        $this->get($this->route().'/administration/credit-economics')->assertOk();
        $this->owner->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->get('/operator/credit-economics')->assertRedirect('/settings/security');
        $this->owner->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->withSession(['auth.password_confirmed_at' => 0])->get('/operator/credit-economics')->assertRedirect('/user/confirm-password');
        $this->actingAs($this->other)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/settings/usage')->assertOk()->assertInertia(fn ($p) => $p->has('usage.workspaces', 1)->where('usage.workspaces.0.id', $this->otherWorkspace));
        $this->get('/operator/credit-economics')->assertForbidden();
        $this->post('/operator/credit-economics/rates', [])->assertForbidden();
        $this->postJson('/operator/credit-economics/free-estimate', [])->assertForbidden();
        $this->postJson('/operator/credit-economics/guided-rate', [])->assertForbidden();
        $this->get($this->route().'/administration/credit-economics')->assertForbidden();
    }

    public function test_rate_forms_return_to_economics_when_the_previous_get_was_a_brand_asset(): void
    {
        $route = '/operator/credit-economics/rates';
        $form = [...$this->dates(), 'provider' => 'openai', 'api' => UsageNormalizer::api('openai'),
            'model' => $this->model('openai'), 'currency' => 'USD', 'input_ceiling' => 2000000,
            'service_tier' => 'standard', 'synthetic' => true, 'source_reference' => 'Synthetic fixture only',
            'prices' => ['input' => '1', 'output' => '2']];

        $this->withSession(['_previous' => ['url' => url('/branding/logo')]])
            ->post($route, [...$form, 'api' => UsageNormalizer::api('anthropic')])
            ->assertRedirect('/operator/credit-economics')->assertSessionHasErrors('api');
        $this->assertDatabaseCount('credit_rate_cards', 0);

        $this->withSession(['_previous' => ['url' => url('/branding/logo')]])
            ->post($route, $form)->assertRedirect('/operator/credit-economics');
        $this->assertDatabaseCount('credit_rate_cards', 1);
    }

    public function test_reordered_json_maps_preserve_the_frozen_snapshot_and_duplicate_receipt_identity(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->execute($r);
        $this->within(function () use ($r) {
            $a = DB::table('ai_attempts')->where('run_id', $r)->firstOrFail();
            $u = array_reverse(CreditFixtureProvider::usage('openai'), true);
            app(CreditEngine::class)->receiveRun($this->workspace, $r, $a->id, $u, 'provider_reported');
            $this->assertSame(1, DB::table('credit_settlements')->count());
            $this->assertSame(999, $this->wallet()->credit_balance);
            $report = app(CreditReports::class)->administrative($this->workspace);
            $this->assertSame('0.010000000', $report['totals'][0]['charged_value']);
            $this->assertFalse($report['totals'][0]['payment_received']);
        });
    }

    public function test_conflicting_late_receipt_cannot_rewrite_existing_usage_or_charge_twice(): void
    {
        $this->rate();
        $this->enable();
        $r = $this->submit();
        $this->execute($r);
        $this->within(function () use ($r) {
            $a = DB::table('ai_attempts')->where('run_id', $r)->firstOrFail();
            try {
                app(CreditEngine::class)->receiveRun($this->workspace, $r, $a->id, [...CreditFixtureProvider::usage('openai'), 'total_tokens' => 121], 'operator_reviewed', 'Synthetic conflict');
                $this->fail('Historical receipt cannot be rewritten');
            } catch (HttpException $e) {
                $this->assertSame('credit_receipt_cannot_rewrite_token_usage', $e->getMessage());
            }
            $this->assertSame(1, DB::table('credit_settlements')->count());
            $this->assertSame(999, $this->wallet()->credit_balance);
        });
    }

    public function test_routing_funding_preview_checks_balance_without_reservation_or_receipt(): void
    {
        $this->rate();
        $this->enable();
        $this->within(function () {
            $before = $this->wallet();
            $preview = app(CreditEngine::class)->previewFunding($this->workspace, 'openai', $this->model('openai'), 400, 200, true, false);
            $this->assertSame(64, strlen($preview['pricing_sha256']));
            $this->assertSame($before->credit_balance, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(0, DB::table('credit_reservations')->count());
            $this->assertSame(0, DB::table('credit_usage_receipts')->count());
        });
        Http::assertNothingSent();
    }

    public function test_routing_preview_with_no_credit_balance_fails_without_changing_account(): void
    {
        $this->rate();
        $this->enable(0);
        $this->within(function () {
            try {
                app(CreditEngine::class)->previewFunding($this->workspace, 'openai', $this->model('openai'), 400, 200, true, false);
                $this->fail('No funded balance must fail before dispatch.');
            } catch (HttpException $e) {
                $this->assertSame('credit_balance_insufficient', $e->getMessage());
            }
            $this->assertSame(0, $this->wallet()->credit_balance);
            $this->assertSame(0, DB::table('credit_reservations')->count());
        });
        Http::assertNothingSent();
    }

    public function test_concurrent_duplicate_settlement_debits_once(): void
    {
        $this->rate();
        $this->enable();
        $this->provider->missingCache = true;
        $r = $this->submit();
        $this->execute($r);
        $a = $this->within(fn () => DB::table('ai_attempts')->where('run_id', $r)->firstOrFail());
        DB::purge('pgsql');
        DB::purge('migrator');
        $pids = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    $this->within(fn () => app(CreditEngine::class)->receiveRun($this->workspace, $r, $a->id, CreditFixtureProvider::usage('openai'), 'operator_reviewed', 'Synthetic concurrent reliable receipt'));
                    exit(0);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->within(function () {
            $this->assertSame(999, $this->wallet()->credit_balance);
            $this->assertSame(0, $this->wallet()->credit_reserved);
            $this->assertSame(1, DB::table('credit_settlements')->count());
        });
        $this->assertSame(1, $this->provider->calls);
    }

    public function test_historical_runs_without_credit_snapshot_are_never_back_billed(): void
    {
        $this->rate();
        $this->enable();
        $this->within(function () {
            $s = app(Scope::class);
            $profile = $s->get('ai_projects', $this->workspace, $this->project)->published_profile;
            $run = $s->insert('ai_runs', $this->workspace, ['project_id' => $this->project, 'conversation_id' => $this->conversation, 'principal_id' => $this->owner->id, 'idempotency_key' => 'synthetic-legacy', 'request_hash' => str_repeat('1', 64), 'profile_id' => $profile, 'metrics' => '{}', 'snapshot' => 'opaque-not-read', 'snapshot_digest' => str_repeat('2', 64), 'state' => 'reconciling']);
            $this->assertNull(app(CreditEngine::class)->forRun($this->workspace, $run));
            $this->assertSame(0, DB::table('credit_settlements')->count());
        });
    }
}

/** Registered only by this isolated test, never by app configuration. */
final class CreditFixtureProvider implements Provider
{
    public int $calls = 0;

    public string $outcome = 'completed';

    public bool $missingCache = false;

    public ?Closure $before = null;

    public ?Closure $beforeDispatch = null;

    public static function usage(string $provider): array
    {
        return match ($provider) {
            'anthropic' => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120, 'provider_usage' => ['input_tokens' => 80, 'output_tokens' => 20, 'cache_read_input_tokens' => 20, 'cache_creation_input_tokens' => 0]],
            'gemini' => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120, 'provider_usage' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 15, 'thoughtsTokenCount' => 5, 'cachedContentTokenCount' => 20, 'totalTokenCount' => 120]],
            default => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120, 'input_tokens_details' => ['cached_tokens' => 20], 'output_tokens_details' => ['reasoning_tokens' => 5], 'web_search_calls' => 0],
        };
    }

    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array
    {
        if ($this->beforeDispatch) {
            ($this->beforeDispatch)();
        }
        if ($cancelled()) {
            throw new DispatchCancelled;
        }
        $this->calls++;
        if ($this->outcome === 'rejected') {
            return ['outcome' => 'rejected', 'code' => 'provider_http_429'];
        }
        $emit('provider.accepted', ['response_id' => 'synthetic-credit-'.$this->calls]);
        $emit('message.delta', ['text' => 'Synthetic partial answer.']);
        if ($this->before) {
            ($this->before)();
        }
        if ($this->outcome === 'uncertain') {
            return ['outcome' => 'uncertain', 'code' => 'synthetic_interruption'];
        }
        $u = self::usage($request['provider']);
        if ($this->missingCache) {
            unset($u['input_tokens_details']);
        }

        return ['outcome' => 'completed', 'usage' => $u, 'calls' => [], 'continuation' => 'W10=', 'web_calls' => 0];
    }
}
