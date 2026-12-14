<?php

namespace App\Jobs;

use App\Platform\Processing\Voice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class TranscribeVoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $operation)
    {
        $this->onQueue('voice');
    }

    public function handle(Voice $voice): void
    {
        Cache::put('voice-worker-heartbeat', time(), 100);
        if ($this->operation !== 'heartbeat') {
            $voice->execute($this->principal, $this->tenant, $this->workspace, $this->operation);
        }
    }
}
