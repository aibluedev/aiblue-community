<?php

namespace App\Console\Commands;

use App\Platform\Installation\InitializeInstallation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

final class InitializePlatform extends Command
{
    protected $signature = 'platform:initialize {email} {--name=Administrator} {--tenant=aiBlue}';

    protected $description = 'Create the first operator and workspace; refuses an initialized installation';

    public function handle(): int
    {
        if (DB::table('users')->exists()) {
            $this->error('Installation already initialized.');

            return self::FAILURE;
        }
        $password = $this->secret('Operator password (at least 12 characters)');
        Validator::make(['email' => $this->argument('email'), 'password' => $password], ['email' => 'required|email', 'password' => 'required|string|min:12'])->validate();
        app(InitializeInstallation::class)->create($this->argument('email'), $password, $this->option('name'), $this->option('tenant'));
        Storage::disk('local')->put('.readiness', 'initialized');
        $this->info('Operator created. Sign in, verify email and enroll MFA in Settings > Security.');

        return self::SUCCESS;
    }
}
