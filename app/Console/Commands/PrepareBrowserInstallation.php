<?php

namespace App\Console\Commands;

use App\Platform\Installation\BrowserInstaller;
use Illuminate\Console\Command;
use Throwable;

final class PrepareBrowserInstallation extends Command
{
    protected $signature = 'platform:prepare-installation';

    protected $description = 'Prepare one-time private ownership proof only for a genuinely empty installation';

    public function handle(BrowserInstaller $installer): int
    {
        try {
            $path = $installer->prepare();
            $this->info('Private bootstrap proof saved at: '.$path);
            $this->info('Read it privately on this server and enter it at /install. Do not put it in a URL, log, or chat.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Bootstrap refused. Verify the supplied database, private storage and fresh environment. Existing data or installation state is never overwritten.');

            return self::FAILURE;
        }
    }
}
