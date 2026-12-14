<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Installation health metadata; contains no tenant data. */
final class WorkerHeartbeat implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'operations-heartbeat';

    public function handle(): void
    {
        Cache::put('operations:worker-heartbeat', time(), 180);
    }
}
