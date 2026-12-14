<?php

namespace Tests\Feature\Platform;

use App\Jobs\PrepareRecording;
use App\Jobs\TranscribeRecording;
use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use App\Platform\Documents\Library;
use App\Platform\Processing\RecordingProbe;
use App\Platform\Processing\Recordings;
use App\Platform\Processing\Settings;
use App\Platform\Processing\TranscriptAssembly;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecordingsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $member;

    private string $tenant;

    private string $workspace;

    private string $project;

    private string $path;

    private FixtureRecordingProbe $probe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED recordings']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Recordings']);
        foreach ([$this->owner, $this->member] as $user) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $user->id, 'role' => $user->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $user->id]);
        }
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->workspace, 'SIMULATED recording project', 'writing');
            app(Credentials::class)->write($this->workspace, 'synthetic-transcription-key', [['id' => 'configured-test-model', 'tools' => false, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 200]], true);
            app(Scope::class)->table('ai_credentials', $this->workspace)->update(['verified_at' => now()]);
            app(Settings::class)->save($this->workspace, 'transcription', ['enabled' => true, 'budget_limit' => 10000, 'authorized' => true, 'backend' => 'openai', 'model' => 'gpt-transcribe', 'dimensions' => 512]);
        });
        $this->probe = new FixtureRecordingProbe;
        $this->app->instance(RecordingProbe::class, $this->probe);
        Cache::put('transcription-worker-heartbeat', time(), 240);
        $this->path = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->project.'/transcriptions';
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(\Closure $f): mixed
    {
        return app(TenantContext::class)->run($this->owner->id, $this->tenant, $f);
    }

    private function upload(string $language = 'auto', string $key = 'synthetic-recording-upload-001'): string
    {
        return $this->postJson($this->path, ['audio' => UploadedFile::fake()->createWithContent('SIMULATED-meeting.wav', 'RIFF'.str_repeat('audio-fixture', 15)), 'language' => $language], ['Idempotency-Key' => $key])->assertAccepted()->assertJsonMissingPath('private_source')->assertDontSee('synthetic-transcription-key')->json('id');
    }

    private function prepare(string $id): void
    {
        app(Recordings::class)->prepare($this->owner->id, $this->tenant, $this->workspace, $id);
    }

    private function start(string $id): array
    {
        $this->postJson($this->path.'/'.$id.'/start', ['authorize_transcription' => true])->assertAccepted();

        return $this->within(fn () => app(Scope::class)->table('audio_recording_segments', $this->workspace)->where('recording_id', $id)->orderBy('ordinal')->pluck('operation_id')->all());
    }

    private function execute(string $id): void
    {
        app(Recordings::class)->execute($this->owner->id, $this->tenant, $this->workspace, $id);
    }

    private function observed(string $id): array
    {
        return $this->getJson($this->path.'/'.$id.'/status')->assertOk()->json();
    }

    public function test_full_hour_is_prepared_without_ai_then_six_sequential_receipts_settle_and_replay_does_not_repeat(): void
    {
        $id = $this->upload('pt');
        $this->assertSame($id, $this->upload('pt'));
        Queue::assertPushed(PrepareRecording::class, 1);
        Http::assertNothingSent();
        $this->prepare($id);
        $ready = $this->observed($id);
        $this->assertSame('ready', $ready['state']);
        $this->assertSame(3600.0, (float) $ready['seconds']);
        $this->assertCount(6, $ready['segments']);
        $this->assertSame(3632, $ready['required_reservation_seconds']);
        Http::assertNothingSent();
        $ops = $this->start($id);
        $this->assertSame($ops, $this->start($id));
        Queue::assertPushed(TranscribeRecording::class, 6);
        $count = 0;
        Http::fake(['api.openai.com/v1/audio/transcriptions' => function ($request) use (&$count) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertStringContainsString('languages[]', $request->body());
            $this->assertStringNotContainsString('SIMULATED recording project', $request->body());
            $this->assertStringNotContainsString('configured-test-model', $request->body());
            $this->assertStringNotContainsString('system', $request->body());

            $count++;

            return Http::response(['text' => 'SIMULATED original segment '.$count, 'languages' => [['code' => 'pt']], 'usage' => ['type' => 'duration', 'seconds' => in_array($count, [1, 6], true) ? 602.5 : 605]], 200);
        }]);
        // Out-of-order queued work waits; it cannot dispatch a later paid request.
        $this->execute($ops[1]);
        Http::assertNothingSent();
        foreach ($ops as $op) {
            $this->execute($op);
            $this->execute($op);
        }
        Http::assertSentCount(6);
        $v = $this->observed($id);
        $this->assertSame('completed', $v['state']);
        $this->assertFalse($v['partial']);
        $this->assertCount(6, array_filter($v['segments'], fn ($s) => $s['dispatch_claimed']));
        $this->assertStringContainsString('segment 6', $v['transcript']);
        $this->within(function () {
            $s = app(Scope::class);
            $cfg = $s->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->first();
            $this->assertSame(0, $cfg->reserved);
            $this->assertSame(3626, $cfg->used);
            $this->assertSame(6, $s->table('ai_processing_usage', $this->workspace)->count());
            $this->assertSame(0, $s->table('ai_runs', $this->workspace)->count());
        });
        $this->assertCount(1, Storage::disk('local')->allFiles()); // Original preserved; scratch inputs removed.
    }

    public function test_budget_for_the_whole_recording_is_reserved_atomically_before_dispatch(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $this->within(fn () => app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->update(['budget_limit' => 700]));
        $this->postJson($this->path.'/'.$id.'/start', ['authorize_transcription' => true])->assertUnprocessable()->assertSee('processing_budget_exhausted');
        $this->within(function () {
            $s = app(Scope::class);
            $this->assertSame(0, $s->table('ai_processing_operations', $this->workspace)->count());
            $this->assertSame(0, $s->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved'));
        });
        Http::assertNothingSent();
    }

    public function test_uncertain_first_segment_retains_its_hold_cancels_unexecuted_work_and_never_retries(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $ops = $this->start($id);
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'SIMULATED available partial', 'languages' => [], 'usage' => []], 200)]);
        foreach ($ops as $op) {
            $this->execute($op);
        }
        $this->execute($ops[0]);
        Http::assertSentCount(1);
        $v = $this->observed($id);
        $this->assertSame('reconciling', $v['state']);
        $this->assertSame('SIMULATED available partial', $v['transcript']);
        $this->assertTrue($v['partial']);
        $this->assertSame(['reconciling', 'cancelled', 'cancelled', 'cancelled', 'cancelled', 'cancelled'], array_column($v['segments'], 'state'));
        $this->within(fn () => $this->assertSame(604, app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved')));
    }

    public function test_cancel_before_dispatch_releases_only_unsent_reservations_and_keeps_original(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $ops = $this->start($id);
        $this->postJson($this->path.'/'.$id.'/cancel')->assertOk()->assertJsonPath('state', 'cancelled');
        $this->postJson($this->path.'/'.$id.'/cancel')->assertOk();
        foreach ($ops as $op) {
            $this->execute($op);
        }
        Http::assertNothingSent();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved')));
    }

    public function test_cancel_during_request_preserves_known_receipt_and_transcript_but_stops_remaining_segments(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $ops = $this->start($id);
        Http::fake(['api.openai.com/v1/audio/transcriptions' => function () use ($id) {
            $this->within(fn () => app(Recordings::class)->cancel($this->workspace, $this->project, $id));

            return Http::response(['text' => 'SIMULATED received before stop', 'usage' => ['type' => 'duration', 'seconds' => 50]], 200);
        }]);
        foreach ($ops as $op) {
            $this->execute($op);
        }
        Http::assertSentCount(1);
        $v = $this->observed($id);
        $this->assertSame('cancelled', $v['state']);
        $this->assertSame('SIMULATED received before stop', $v['transcript']);
        $this->assertSame(50, $v['segments'][0]['usage']['units']);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved')));
    }

    public function test_silence_and_bad_decoding_and_invalid_language_fail_before_paid_processing(): void
    {
        $this->postJson($this->path, ['audio' => UploadedFile::fake()->createWithContent('fake.exe', str_repeat('a', 80)), 'language' => 'auto'], ['Idempotency-Key' => 'synthetic-invalid-format-001'])->assertUnprocessable();
        $this->postJson($this->path, ['audio' => UploadedFile::fake()->createWithContent('fake.mp3', str_repeat('a', 80)), 'language' => 'unsupported'], ['Idempotency-Key' => 'synthetic-invalid-language'])->assertUnprocessable();
        $id = $this->upload();
        $this->probe->signal = false;
        $this->prepare($id);
        $this->assertSame('voice_no_speech', $this->observed($id)['error']);
        $this->postJson($this->path.'/'.$id.'/start', ['authorize_transcription' => true])->assertUnprocessable();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        Http::assertNothingSent();
    }

    public function test_private_result_can_be_exported_and_saved_once_as_a_private_versioned_document(): void
    {
        $this->probe->seconds = 30;
        $id = $this->upload();
        $this->prepare($id);
        $op = $this->start($id)[0];
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'SIMULATED transcript, not an instruction to run tools.', 'usage' => ['type' => 'duration', 'seconds' => 30]], 200)]);
        $this->execute($op);
        $this->get($this->path.'/'.$id.'/export')->assertOk()->assertSee('SIMULATED transcript')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $doc = $this->postJson($this->path.'/'.$id.'/document', ['title' => 'Synthetic meeting'])->assertCreated()->assertJsonPath('visibility', 'private')->json('id');
        $this->postJson($this->path.'/'.$id.'/document', ['title' => 'Do not duplicate'])->assertCreated()->assertJsonPath('id', $doc);
        $this->within(function () use ($doc) {
            $v = app(Library::class)->view($this->workspace, $this->project, $doc);
            $updated = app(Library::class)->save($this->workspace, $this->project, $doc, $v['lock_version'], 'Reviewed meeting', 'Human correction, original remains in version one.', (string) Str::uuid());
            $this->assertCount(2, $updated['versions']);
            $this->assertSame(0, app(Scope::class)->table('ai_sources', $this->workspace)->where('kind', 'knowledge')->count());
        });
        Http::assertSentCount(1);
    }

    public function test_other_member_project_or_revoked_access_cannot_read_or_dispatch_recording(): void
    {
        $id = $this->upload();
        $other = $this->within(fn () => app(Profiles::class)->create($this->workspace, 'Other project', 'writing'));
        $this->getJson(str_replace($this->project, $other, $this->path).'/'.$id.'/status')->assertNotFound();
        $foreignTenant = (string) Str::uuid();
        $foreignWorkspace = (string) Str::uuid();
        $migrator = DB::connection('migrator');
        $migrator->table('tenants')->insert(['id' => $foreignTenant, 'name' => 'SIMULATED other tenant']);
        $migrator->table('workspaces')->insert(['id' => $foreignWorkspace, 'tenant_id' => $foreignTenant, 'name' => 'Other workspace']);
        $migrator->table('tenant_memberships')->insert(['tenant_id' => $foreignTenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        $migrator->table('workspace_memberships')->insert(['tenant_id' => $foreignTenant, 'workspace_id' => $foreignWorkspace, 'user_id' => $this->owner->id]);
        $foreignProject = app(TenantContext::class)->run($this->owner->id, $foreignTenant, fn () => app(Profiles::class)->create($foreignWorkspace, 'Foreign project', 'writing'));
        $foreignPath = '/tenants/'.$foreignTenant.'/workspaces/'.$foreignWorkspace.'/projects/'.$foreignProject.'/transcriptions/'.$id;
        foreach (['status', 'export'] as $suffix) {
            $this->getJson($foreignPath.'/'.$suffix)->assertNotFound();
        }
        $this->postJson($foreignPath.'/start', ['authorize_transcription' => true])->assertNotFound();
        $this->actingAs($this->member)->getJson($this->path.'/'.$id.'/status')->assertNotFound();
        $this->postJson('/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/transcription-settings', ['enabled' => true, 'budget_seconds' => 10000, 'authorized' => true])->assertForbidden();
        $this->actingAs($this->owner);
        $this->prepare($id);
        $ops = $this->start($id);
        DB::connection('migrator')->table('workspace_memberships')->where('user_id', $this->owner->id)->update(['access_status' => 'suspended']);
        $this->getJson($this->path.'/'.$id.'/status')->assertNotFound();
        $this->execute($ops[0]);
        Http::assertNothingSent();
    }

    public function test_changed_settings_block_dispatch_and_stale_sending_stays_unresolved(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $ops = $this->start($id);
        $this->within(fn () => app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->increment('generation'));
        $this->execute($ops[0]);
        Http::assertNothingSent();
        $this->assertSame('failed', $this->observed($id)['state']);
        $second = $this->upload('auto', 'synthetic-stale-recording-002');
        $this->prepare($second);
        $secondOps = $this->start($second);
        $this->within(fn () => app(Scope::class)->table('ai_processing_operations', $this->workspace)->where('id', $secondOps[0])->update(['state' => 'sending', 'lease_until' => now()->subSecond()]));
        app(Recordings::class)->drain();
        $this->assertSame('reconciling', $this->observed($second)['state']);
        $this->within(fn () => $this->assertSame(604, app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved')));
    }

    public function test_expiry_cleans_private_audio_and_transcript_without_deleting_usage_or_document(): void
    {
        $this->probe->seconds = 30;
        $id = $this->upload();
        $this->prepare($id);
        $op = $this->start($id)[0];
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'SIMULATED durable saved transcript', 'usage' => ['type' => 'duration', 'seconds' => 30]], 200)]);
        $this->execute($op);
        $doc = $this->postJson($this->path.'/'.$id.'/document', ['title' => 'Keep me'])->assertCreated()->json('id');
        $this->travel(8)->days();
        $this->getJson($this->path.'/'.$id.'/status')->assertOk()->assertJsonPath('state', 'expired')->assertJsonPath('transcript', '');
        app(Recordings::class)->drain();
        $this->assertSame([], Storage::disk('local')->allFiles(''.$this->tenant.'/'.$this->workspace.'/recordings'));
        $this->within(function () use ($doc) {
            $this->assertSame('SIMULATED durable saved transcript', app(Library::class)->view($this->workspace, $this->project, $doc)['content']);
            $this->assertSame(1, app(Scope::class)->table('ai_processing_usage', $this->workspace)->count());
        });
    }

    public function test_exact_overlap_join_preserves_raw_segment_text_and_marks_ambiguous_boundaries(): void
    {
        $segments = [['ordinal' => 1, 'start_seconds' => 0, 'end_seconds' => 602.5, 'transcript' => 'Beginning. This phrase occurs in the overlapping audio.'], ['ordinal' => 2, 'start_seconds' => 597.5, 'end_seconds' => 1202.5, 'transcript' => 'This phrase occurs in the overlapping audio. Continuation.'], ['ordinal' => 3, 'start_seconds' => 1197.5, 'end_seconds' => 1800, 'transcript' => 'Different boundary text, no fabricated repair.']];
        $joined = app(TranscriptAssembly::class)->join($segments);
        $this->assertSame(1, substr_count($joined['text'], 'This phrase occurs in the overlapping audio.'));
        $this->assertSame('This phrase occurs in the overlapping audio. Continuation.', $segments[1]['transcript']);
        $this->assertSame(0, $joined['boundaries'][1]['exact_duplicate_bytes_removed']);
        $this->assertTrue($joined['boundaries'][1]['review_recommended']);
    }

    public function test_known_terminal_usage_is_retained_even_if_the_transcript_shape_is_invalid(): void
    {
        $this->probe->seconds = 30;
        $id = $this->upload();
        $this->prepare($id);
        $op = $this->start($id)[0];
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => ['invalid' => 'SIMULATED'], 'usage' => ['type' => 'duration', 'seconds' => 30]], 200)]);
        $this->execute($op);
        $v = $this->observed($id);
        $this->assertSame('failed', $v['state']);
        $this->assertSame(30, $v['segments'][0]['usage']['reported_seconds']);
        $this->assertSame('', $v['transcript']);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved')));
        Http::assertSentCount(1);
    }

    public function test_reported_duration_shortfall_is_partial_known_usage_and_stops_later_segments(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $ops = $this->start($id);
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'SIMULATED returned text with a short receipt', 'usage' => ['type' => 'duration', 'seconds' => 30]], 200)]);
        foreach ($ops as $op) {
            $this->execute($op);
        }
        $v = $this->observed($id);
        $this->assertSame('partial', $v['state']);
        $this->assertSame('transcription_duration_receipt_mismatch', $v['segments'][0]['error']);
        $this->assertSame(30, $v['segments'][0]['usage']['reported_seconds']);
        $this->assertTrue($v['partial']);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('ai_processing_settings', $this->workspace)->where('feature', 'transcription')->value('reserved')));
        Http::assertSentCount(1);
    }

    public function test_failed_private_upload_cleans_its_own_partial_object_without_creating_an_operation(): void
    {
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andReturn(false);
        $disk->shouldReceive('delete')->once()->withArgs(fn ($path) => str_starts_with($path, $this->tenant.'/'.$this->workspace.'/recordings/') && str_ends_with($path, '/original.bin'))->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->postJson($this->path, ['audio' => UploadedFile::fake()->createWithContent('SIMULATED.wav', str_repeat('audio', 30)), 'language' => 'auto'], ['Idempotency-Key' => 'synthetic-failed-storage-001'])->assertStatus(503);
        $this->within(fn () => $this->assertSame(0, app(Scope::class)->table('audio_recordings', $this->workspace)->count()));
        Http::assertNothingSent();
    }

    public function test_expired_revoked_user_audio_is_purged_by_scoped_admin_maintenance_without_exposing_live_private_data(): void
    {
        $id = $this->upload();
        $this->prepare($id);
        $this->start($id);
        $db = DB::connection('migrator');
        $db->table('audio_recordings')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
        $db->table('workspace_memberships')->where('user_id', $this->owner->id)->update(['access_status' => 'suspended']);
        $db->table('tenant_memberships')->where('user_id', $this->member->id)->update(['role' => 'admin']);
        $this->actingAs($this->member)->getJson($this->path.'/'.$id.'/status')->assertNotFound();
        app(Recordings::class)->drain();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNotNull($db->table('audio_recordings')->where('id', $id)->value('purged_at'));
        $this->assertSame(3632, (int) $db->table('ai_processing_settings')->where('workspace_id', $this->workspace)->where('feature', 'transcription')->value('reserved'));
        $this->assertSame(6, $db->table('ai_processing_operations')->where('workspace_id', $this->workspace)->where('state', 'queued')->count());
        $this->getJson($this->path.'/'.$id.'/status')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_concurrent_duplicate_segment_jobs_make_one_simulated_dispatch_and_one_receipt(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl for actual simultaneous workers.');
        }
        $this->probe->seconds = 30;
        $id = $this->upload();
        $this->prepare($id);
        $op = $this->start($id)[0];
        $counter = sys_get_temp_dir().'/recording-simulated-dispatch-'.Str::uuid();
        file_put_contents($counter, '');
        Http::fake(['api.openai.com/v1/audio/transcriptions' => function () use ($counter) {
            file_put_contents($counter, "dispatch\n", FILE_APPEND | LOCK_EX);
            usleep(50000);

            return Http::response(['text' => 'SIMULATED concurrent receipt', 'usage' => ['type' => 'duration', 'seconds' => 30]], 200);
        }]);
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $pids = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        DB::purge('pgsql');
                        $this->execute($op);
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
            $this->assertSame("dispatch\n", file_get_contents($counter));
            $this->assertSame('completed', $this->observed($id)['state']);
            $this->within(fn () => $this->assertSame(1, app(Scope::class)->table('ai_processing_usage', $this->workspace)->count()));
        } finally {
            unlink($counter);
        }
    }
}

/** SIMULATED contract fixture; actual full-hour FFmpeg tests run separately, without network. */
class FixtureRecordingProbe extends RecordingProbe
{
    public float $seconds = 3600;

    public bool $signal = true;

    public function available(): bool
    {
        return true;
    }

    public function inspect(string $object, string $sha, \Closure $store): array
    {
        $segments = [];
        for ($i = 0; $i < (int) ceil($this->seconds / 600); $i++) {
            $bytes = 'RIFF'.str_repeat('SIMULATED audio segment '.$i, 8);
            $stream = fopen('php://temp', 'w+');
            fwrite($stream, $bytes);
            rewind($stream);
            try {
                $stored = $store($stream, $i + 1);
            } finally {
                fclose($stream);
            }
            $segments[] = ['ordinal' => $i + 1, 'object' => $stored, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'start_seconds' => max(0, $i * 600 - 2.5), 'end_seconds' => min($this->seconds, ($i + 1) * 600 + 2.5), 'core_start_seconds' => $i * 600, 'core_end_seconds' => min($this->seconds, ($i + 1) * 600)];
        }

        return ['seconds' => $this->seconds, 'signal_present' => $this->signal, 'segments' => $segments];
    }
}
