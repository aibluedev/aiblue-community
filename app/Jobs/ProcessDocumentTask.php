<?php

namespace App\Jobs;

use App\Platform\Processing\Processor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessDocumentTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $principal, public string $tenant, public string $workspace, public string $operation)
    {
        $this->onQueue('documents');
    }

    public function handle(Processor $p): void
    {
        $p->run($this->principal, $this->tenant, $this->workspace, $this->operation);
    }
}
