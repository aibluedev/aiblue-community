<?php

namespace App\Jobs;

use App\Platform\Processing\Recordings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class TranscribeRecording implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 210;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $operation)
    {
        $this->onQueue('transcription');
        $this->afterCommit();
    }

    public function handle(Recordings $recordings): void
    {
        Cache::put('transcription-worker-heartbeat', time(), 240);
        if ($this->operation !== 'heartbeat') {
            $recordings->execute($this->principal, $this->tenant, $this->workspace, $this->operation);
        }
    }
}
