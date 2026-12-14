<?php

namespace Tests\Feature\Platform;

use App\Contracts\MerchantBillingTotals;
use App\Models\User;
use App\Platform\Commerce\CommunityDeliveryIdentity;
use App\Platform\Installation\BrowserInstaller;
use App\Platform\Installation\InitializeInstallation;
use App\Platform\Installation\InstallerConfiguration;
use App\Platform\Installation\InstallerState;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BrowserInstallerTest extends TestCase
{
    use DatabaseMigrations;

    private string $directory;

    private string $proof;

    private InstallerState $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Notification::fake();
        Storage::fake('local');
        $root = sys_get_temp_dir().'/aiblue-SIMULATED-installer-'.Str::uuid();
        $this->app->useStoragePath($root);
        foreach (['app/private', 'framework/sessions', 'app/parser', 'app/parser-word', 'app/website-exchange'] as $path) {
            mkdir($root.'/'.$path, 0700, true);
        }
        foreach (['app/parser/document-heartbeat', 'app/parser/audio-heartbeat', 'app/parser-word/word-heartbeat', 'app/website-exchange/website-heartbeat'] as $path) {
            file_put_contents($root.'/'.$path, (string) time());
        }
        config(['installer.path' => $root.'/installer', 'queue.default' => 'redis']);
        Redis::shouldReceive('ping')->andReturn('PONG');
        $this->directory = $root.'/installer';
        mkdir($this->directory, 0700); // Fresh named volumes exist before bootstrap.
        $this->state = new InstallerState;
        $this->state->prepare((string) config('app.key'));
        $this->proof = file_get_contents($this->directory.'/ownership.key');
        $this->withSession(['installer.locale' => 'en']);
    }

    private function input(): array
    {
        return ['public_url' => 'http://localhost:8093', 'timezone' => 'America/Sao_Paulo', 'locale' => 'en', 'installation_name' => 'SIMULATED operator', 'name' => 'SIMULATED Admin', 'email' => 'installer@example.test', 'password' => 'synthetic-password-for-installer', 'password_confirmation' => 'synthetic-password-for-installer', 'mail_mode' => 'server'];
    }

    public function test_language_and_ownership_page_does_not_initialize_schema_or_core(): void
    {
        $this->get('/')->assertRedirect('/install');
        $this->get('/login')->assertRedirect('/install');
        $this->get('/install')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('ownership_proof')->assertDontSee($this->proof)->assertDontSee(config('app.key'));
        $this->post('/install/locale', ['locale' => 'pt_BR'])->assertRedirect('/install');
        $this->get('/install')->assertOk()->assertSee('Comprove a posse da instalação');
        $this->post('/install/locale', ['locale' => 'en'])->assertRedirect('/install');
        $this->get('/install')->assertOk()->assertSee('Install Community');
        $this->post('/install/locale', ['locale' => '../../private'])->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('ai_core_entitlements', 0);
    }

    public function test_environment_check_refuses_a_missing_runtime_database_login(): void
    {
        $original = DB::getFacadeRoot();
        $manager = \Mockery::mock(DatabaseManager::class);
        $migrator = \Mockery::mock(Connection::class);
        $migrator->shouldReceive('select')->with('select 1')->once()->andReturn([]);
        $runtime = \Mockery::mock(Connection::class);
        $runtime->shouldReceive('select')->with('select 1')->once()->andThrow(new RuntimeException('SIMULATED unavailable runtime login'));
        $manager->shouldReceive('connection')->with('migrator')->andReturn($migrator);
        $manager->shouldReceive('connection')->with('pgsql')->andReturn($runtime);
        DB::swap($manager);
        try {
            $this->assertFalse(app(BrowserInstaller::class)->checks()['database']);
        } finally {
            DB::swap($original);
        }
    }

    public function test_setup_form_renders_using_shipped_catalogs_without_any_database_access(): void
    {
        $original = DB::getFacadeRoot();
        DB::swap(\Mockery::mock(DatabaseManager::class));
        try {
            $this->get('/install')->assertOk()->assertSee('ownership_proof');
        } finally {
            DB::swap($original);
        }
    }

    public function test_missing_seal_or_corrupt_journal_cannot_reopen_completed_installation(): void
    {
        $this->post('/install/claim', ['ownership_proof' => $this->proof]);
        $this->post('/install/initialize', $this->input())->assertRedirect('/install/complete');
        unlink($this->directory.'/sealed'); // Only this test's disposable synthetic state.
        $this->get('/install')->assertNotFound();
        file_put_contents($this->directory.'/state.json', 'SIMULATED-CORRUPTION');
        $this->get('/install')->assertNotFound();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_private_claim_and_initialization_seal_without_verifying_email_or_mfa(): void
    {
        $key = config('app.key');
        $delivery = $this->directory.'/commerce-delivery.key';
        config(['official_modules.delivery_key_file' => $delivery]);
        $this->post('/install/claim', ['ownership_proof' => $this->proof])->assertRedirect('/install');
        $this->get('/install')->assertOk()->assertSee('Environment checks')->assertDontSee($this->proof);
        $this->post('/install/initialize', $this->input())->assertRedirect('/install/complete');
        $user = User::firstOrFail();
        $this->assertTrue($user->is_operator);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('installation_initializations', 1);
        $this->assertDatabaseCount('ai_core_entitlements', 0);
        $this->assertSame($key, config('app.key'));
        $this->assertFileExists($this->directory.'/sealed');
        $this->assertSame(0600, fileperms($delivery) & 0777);
        $identity = app(CommunityDeliveryIdentity::class);
        $hash = hash('sha256', $identity->key());
        $identity->prepare();
        $this->assertSame($hash, hash('sha256', $identity->key()));
        $this->get('/install/complete')->assertOk()->assertSee('sealed');
        $this->get('/install')->assertNotFound();
        $this->get('/login')->assertStatus(503);
        $migrationPassword = config('database.connections.migrator.password');
        config(['database.connections.migrator.password' => null]);
        $this->get('/login')->assertOk();
        config(['database.connections.migrator.password' => $migrationPassword]);
        $this->post('/install/initialize', $this->input())->assertRedirect('/install');
        $this->assertDatabaseCount('users', 1);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_wrong_proof_and_missing_session_cannot_initialize_or_expose_credentials(): void
    {
        $this->post('/install/claim', ['ownership_proof' => str_repeat('0', 64)])->assertRedirect('/install')->assertSessionMissing('installer.proof');
        $this->post('/install/initialize', $this->input())->assertRedirect('/install');
        $this->assertDatabaseCount('users', 0);
        $this->get('/install')->assertDontSee($this->input()['password'])->assertDontSee($this->proof);
    }

    public function test_clean_installation_overview_is_available_only_to_the_operator_without_modules(): void
    {
        $this->post('/install/claim', ['ownership_proof' => $this->proof])->assertRedirect('/install');
        $this->post('/install/initialize', $this->input())->assertRedirect('/install/complete');
        $operator = User::firstOrFail();
        $operator->forceFill(['email_verified_at' => now(), 'two_factor_confirmed_at' => now(), 'last_login_at' => now()])->save();
        $member = User::factory()->create();
        $this->assertFalse(app()->bound(MerchantBillingTotals::class));
        $this->assertDatabaseCount('ai_core_entitlements', 0);
        $this->assertDatabaseCount('ai_credentials', 0);

        Cache::put('operations:worker-heartbeat', time(), 180);
        Storage::disk('local')->put('.readiness', 'initialized');
        $migrator = config('database.connections.migrator.password');
        config(['database.connections.migrator.password' => null]);
        DB::setDefaultConnection('pgsql');
        try {
            $this->actingAs($operator)->get('/operator/overview?days=7')->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertInertia(fn ($page) => $page->component('platform/installation-overview')
                    ->where('days', 7)->where('activity.signedIn', 1)
                    ->where('billing.state', 'unavailable')->where('billing.totals', null)
                    ->where('system.ready', true)->where('system.installed', null));
            $this->get('/official-store/administration/operations')->assertNotFound();
            $this->actingAs($member)->get('/operator/overview')->assertForbidden();
        } finally {
            DB::setDefaultConnection('migrator');
            config(['database.connections.migrator.password' => $migrator]);
        }
        Http::assertNothingSent();
    }

    public function test_existing_account_is_never_overwritten_and_prepare_command_refuses(): void
    {
        $existing = User::factory()->create();
        $password = $existing->password;
        $this->post('/install/claim', ['ownership_proof' => $this->proof]);
        $this->post('/install/initialize', $this->input())->assertRedirect('/install');
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($password, $existing->fresh()->password);
        $this->artisan('platform:prepare-installation')->assertFailed();
    }

    public function test_interrupted_post_commit_setup_recovers_from_its_own_receipt_only(): void
    {
        $journal = json_decode(file_get_contents($this->directory.'/state.json'), true);
        $user = app(InitializeInstallation::class)->create('recovery@example.test', 'synthetic-recovery-password', 'Synthetic recovery', 'Synthetic tenant', $journal['id']);
        $result = app(BrowserInstaller::class)->initialize($this->proof, $this->input());
        $this->assertTrue($result['recovered']);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($user->id, User::firstOrFail()->id);
        $this->assertFalse($this->state->available());
    }

    public function test_smtp_secrets_are_encrypted_and_never_echoed_in_forms_or_journal(): void
    {
        $this->post('/install/claim', ['ownership_proof' => $this->proof]);
        $data = [...$this->input(), 'mail_mode' => 'smtp', 'mail_host' => 'mailpit', 'mail_port' => 1025, 'mail_scheme' => 'smtp', 'mail_username' => 'SYNTHETIC-SMTP-LOGIN', 'mail_password' => 'SYNTHETIC-SMTP-PRIVATE', 'mail_from' => 'sender@example.test'];
        $this->post('/install/initialize', $data)->assertRedirect('/install/complete');
        $encrypted = file_get_contents($this->directory.'/configuration.encrypted');
        $this->assertStringNotContainsString($data['mail_password'], $encrypted);
        $this->assertStringNotContainsString($data['mail_password'], file_get_contents($this->directory.'/state.json'));
        $this->assertSame($data['mail_password'], json_decode(Crypt::decryptString($encrypted), true)['mail.mailers.smtp.password']);
        $this->get('/install/complete')->assertDontSee($data['mail_password'])->assertDontSee($data['mail_username']);
    }

    public function test_local_smtp_recovery_preserves_the_seal_key_and_account(): void
    {
        $this->post('/install/claim', ['ownership_proof' => $this->proof]);
        $this->post('/install/initialize', $this->input())->assertRedirect('/install/complete');
        $key = config('app.key');
        $seal = file_get_contents($this->directory.'/sealed');
        $this->state->configureMailFromConsole(['mail.default' => 'smtp', 'mail.mailers.smtp.password' => 'SYNTHETIC-RECOVERED-SMTP']);
        config(['mail.mailers.smtp.password' => null]);
        app(InstallerConfiguration::class)->apply();
        $this->assertSame('SYNTHETIC-RECOVERED-SMTP', config('mail.mailers.smtp.password'));
        $this->assertSame($key, config('app.key'));
        $this->assertSame($seal, file_get_contents($this->directory.'/sealed'));
        $this->assertDatabaseCount('users', 1);
        $this->get('/install')->assertNotFound();
        $this->assertDatabaseHas('management_events', ['type' => 'installation.mail_configured']);
        Notification::assertNothingSent();
    }

    public function test_url_injection_does_not_save_configuration_or_flash_passwords(): void
    {
        $this->post('/install/claim', ['ownership_proof' => $this->proof]);
        foreach (['https://user@example.test', 'https://example.test/?token=private', 'http://example.test', 'https://example.test/path'] as $url) {
            $this->post('/install/initialize', [...$this->input(), 'public_url' => $url])->assertRedirect('/install')->assertSessionMissing('_old_input.password');
            $this->travel(61)->seconds();
        }
        $this->assertFileDoesNotExist($this->directory.'/configuration.encrypted');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_ownership_bruteforce_is_throttled_independently_of_readiness_reads(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/install/claim', ['ownership_proof' => str_repeat('0', 64)])->assertRedirect('/install');
        }
        $this->post('/install/claim', ['ownership_proof' => $this->proof])->assertTooManyRequests();
        $this->get('/install')->assertOk();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_csrf_is_enforced_outside_the_http_test_bypass(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        try {
            $this->post('/install/claim', ['ownership_proof' => $this->proof])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_empty_volume_preparation_and_interrupted_proof_write_reuse_original_key(): void
    {
        $proof = file_get_contents($this->directory.'/ownership.key');
        $path = $this->state->prepare(config('app.key'));
        $this->assertSame($proof, file_get_contents($path));
        unlink($this->directory.'/state.json'); // Only this test's incomplete bootstrap journal.
        $this->state->prepare(config('app.key'));
        $this->assertSame($proof, file_get_contents($path));
        $this->state->owned($proof, config('app.key'), fn () => $this->assertTrue(true));
    }

    public function test_lock_contention_and_changed_application_key_fail_closed(): void
    {
        $this->state->owned($this->proof, config('app.key'), function () {
            try {
                (new InstallerState)->owned($this->proof, config('app.key'), fn () => $this->fail('Duplicate initialization must not enter'));
                $this->fail('Contending lock was accepted');
            } catch (RuntimeException $e) {
                $this->assertSame('installer_busy', $e->getMessage());
            }
        });
        $this->expectException(RuntimeException::class);
        $this->state->owned($this->proof, 'changed-key', fn () => $this->fail('Changed encryption identity was accepted'));
    }
}
