<?php

namespace App\Console\Commands;

use App\Platform\Installation\InstallerState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class ConfigureInstallationMail extends Command
{
    protected $signature = 'platform:configure-mail';

    protected $description = 'Privately correct SMTP for a sealed browser installation without resetting setup or sending email';

    public function handle(InstallerState $state): int
    {
        try {
            $data = ['host' => $this->ask('SMTP host'), 'port' => $this->ask('SMTP port', '587'), 'scheme' => $this->choice('SMTP transport', ['smtp', 'smtps']), 'from' => $this->ask('Sender email'), 'name' => $this->ask('Sender name'), 'username' => $this->secret('SMTP username (private; blank for no authentication)'), 'password' => $this->secret('SMTP password (private)')];
            Validator::make($data, ['host' => ['required', 'string', 'max:253', 'regex:/\A[A-Za-z0-9.\-]+\z/'], 'port' => 'required|integer|between:1,65535', 'scheme' => 'required|in:smtp,smtps', 'from' => 'required|email|max:254', 'name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n\x00]/'], 'username' => ['nullable', 'string', 'max:1024', 'not_regex:/[\r\n\x00]/'], 'password' => ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n\x00]/']])->validate();
            $state->configureMailFromConsole(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => $data['host'], 'mail.mailers.smtp.port' => (int) $data['port'], 'mail.mailers.smtp.scheme' => $data['scheme'], 'mail.mailers.smtp.username' => $data['username'], 'mail.mailers.smtp.password' => $data['password'], 'mail.mailers.smtp.timeout' => 15, 'mail.from.address' => $data['from'], 'mail.from.name' => $data['name']]);
            $this->info('Private SMTP configuration saved. Restart this installation runtime/workers, then explicitly request a verification email. No message was sent by this command.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('SMTP configuration was not confirmed. Verify fields and the matching sealed installation state/database; setup and APP_KEY were not reset.');

            return self::FAILURE;
        }
    }
}
