<?php

namespace App\Jobs;

use App\Platform\Processing\Recordings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class PrepareRecording implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 210;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $recording)
    {
        $this->onQueue('transcription');
        $this->afterCommit();
    }

    public function handle(Recordings $recordings): void
    {
        $recordings->prepare($this->principal, $this->tenant, $this->workspace, $this->recording);
    }
}
