<?php

namespace App\Platform\Installation;

use App\Platform\Commerce\CommunityDeliveryIdentity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class BrowserInstaller
{
    public function __construct(private InstallerState $state) {}

    public function prepare(): string
    {
        // Connection errors propagate as refusal, never as evidence of an empty installation.
        if (Schema::connection('migrator')->getTableListing() !== [] || Storage::disk('local')->exists('.readiness')) {
            throw new RuntimeException('installer_existing_data');
        }

        return $this->state->prepare((string) config('app.key'));
    }

    /** Metadata only, after ownership verification. No server addresses or secrets.
     * @return array<string,bool> */
    public function checks(): array
    {
        $checks = ['php' => PHP_VERSION_ID >= 80400, 'dependencies' => is_file(base_path('vendor/autoload.php')), 'assets' => is_file(public_path('build/manifest.json')), 'encryption_key' => (string) config('app.key') !== '', 'private_storage' => false, 'database' => false, 'cache_queue' => false];
        try {
            DB::connection('migrator')->select('select 1');
            // Schema creation alone cannot prove that the restricted operational role can sign in.
            DB::connection('pgsql')->select('select 1');
            $checks['database'] = true;
        } catch (Throwable) {
            // Safe, actionable check name only.
        }
        try {
            Redis::ping();
            $checks['cache_queue'] = config('queue.default') === 'redis';
        } catch (Throwable) {
        }
        try {
            $checks['private_storage'] = is_dir(storage_path('app/private')) && is_writable(storage_path('app/private')) && is_writable(storage_path('framework/sessions'));
        } catch (Throwable) {
        }
        foreach (['document_processor' => 'app/parser/document-heartbeat', 'word_processor' => 'app/parser-word/word-heartbeat', 'audio_processor' => 'app/parser/audio-heartbeat', 'website_processor' => 'app/website-exchange/website-heartbeat'] as $name => $relative) {
            $path = storage_path($relative);
            $checks[$name] = is_file($path) && (time() - (int) filemtime($path)) < 300;
        }
        foreach (['pdo_pgsql', 'sodium', 'mbstring', 'intl', 'zip'] as $extension) {
            $checks['extension_'.$extension] = extension_loaded($extension);
        }

        return $checks;
    }

    /** The supplied data is already validated; receipt and Admin creation commit atomically.
     * @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function initialize(string $proof, array $data): array
    {
        return $this->state->owned($proof, (string) config('app.key'), function ($journal, InstallerState $state) use ($data) {
            // After a crash, the durable receipt proves this bootstrap created the account.
            if (Schema::connection('migrator')->hasTable('installation_initializations')) {
                $receipt = DB::table('installation_initializations')->where('id', $journal['id'])->first();
                if ($receipt) {
                    if (! Storage::disk('local')->put('.readiness', 'initialized')) {
                        throw new RuntimeException('installer_storage_unavailable');
                    }
                    $state->seal($journal);

                    return ['completed' => true, 'recovered' => true, 'email' => 'not_sent_by_installer'];
                }
            }
            if (Schema::connection('migrator')->hasTable('users') && DB::table('users')->exists()) {
                throw new RuntimeException('installer_existing_data');
            }
            if (in_array(false, $this->checks(), true)) {
                throw new RuntimeException('installer_prerequisites_failed');
            }
            app(CommunityDeliveryIdentity::class)->prepare();
            // Configuration is written once before migrations. A retry may resume, never replace it.
            if ($journal['stage'] === 'prepared') {
                $settings = ['app.url' => $data['public_url'], 'app.timezone' => $data['timezone'], 'app.locale' => $data['locale'], 'localization.default_locale' => $data['locale']];
                if ($data['mail_mode'] === 'smtp') {
                    $settings += ['mail.default' => 'smtp', 'mail.mailers.smtp.host' => $data['mail_host'], 'mail.mailers.smtp.port' => (int) $data['mail_port'], 'mail.mailers.smtp.scheme' => $data['mail_scheme'], 'mail.mailers.smtp.username' => $data['mail_username'] ?? null, 'mail.mailers.smtp.password' => $data['mail_password'] ?? null, 'mail.mailers.smtp.timeout' => 15, 'mail.from.address' => $data['mail_from'], 'mail.from.name' => $data['name']];
                }
                $state->configure($settings);
                app(InstallerConfiguration::class)->apply();
                $journal = $state->checkpoint($journal, 'migrating');
            }
            if (Artisan::call('migrate', ['--database' => 'migrator', '--force' => true]) !== 0) {
                throw new RuntimeException('installer_schema_incomplete');
            }
            $journal = $state->checkpoint($journal, 'migrated');
            $user = app(InitializeInstallation::class)->create($data['email'], $data['password'], $data['name'], $data['installation_name'], $journal['id']);
            // Email verification and MFA remain incomplete.
            if (! Storage::disk('local')->put('.readiness', 'initialized')) {
                throw new RuntimeException('installer_storage_unavailable');
            }
            $state->seal($journal);

            return ['completed' => true, 'recovered' => false, 'email' => 'not_sent_by_installer'];
        });
    }
}
