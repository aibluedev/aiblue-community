<?php

namespace App\Jobs;

use App\Events\ScopedRunProcessed;
use App\Platform\AI\EvaluationWindow;
use App\Platform\AI\Runtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ExecuteAIRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = EvaluationWindow::QUEUED_JOB_TIMEOUT;

    public bool $scoped = false;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $run, bool $scoped = false)
    {
        $this->scoped = $scoped;
    }

    public function handle(Runtime $runtime): void
    {
        $runtime->execute($this->principal, $this->tenant, $this->workspace, $this->run, $this->timeout);
        if ($this->scoped) {
            event(new ScopedRunProcessed($this->principal, $this->tenant, $this->workspace, $this->run));
        }
    }
}
