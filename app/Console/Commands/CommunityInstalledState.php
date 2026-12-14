<?php

namespace App\Console\Commands;

use App\Platform\Modules\InstalledState\InstalledStateAggregator;
use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;
use Illuminate\Console\Command;

/** Fixed, local, read-only updater hook. No HTTP route, user-supplied scope or authority fallback. */
final class CommunityInstalledState extends Command
{
    protected $signature = 'community:installed-state';

    protected $description = 'Observe installed extension state through authenticated complete-scope authority';

    public function handle(): int
    {
        try {
            if (! app()->bound(PostgresInstalledStateScopeAuthority::class)) {
                throw new \RuntimeException('installed_state_authority_unavailable');
            }
            $aggregator = new InstalledStateAggregator(app()->tagged('installed-extension-state-readers'));
            $result = $aggregator->observeRuntime(app(PostgresInstalledStateScopeAuthority::class));
            $line = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable) {
            // Never export exception messages, private rows, paths, SQL or partial state.
            $this->line('{"schema":"aiblue.community-installed-state.v2","error":"installed_state_unavailable"}');

            return self::FAILURE;
        }
        $this->line($line);

        return self::SUCCESS;
    }
}
