<?php

namespace App\Jobs;

use App\Platform\Identity\UserCsv;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Identifiers only; email, invitation bearer token and name stay encrypted at rest. */
final class SendCsvInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $actor, public string $tenant, public string $workspace, public string $operation, public string $row)
    {
        $this->afterCommit();
    }

    public function handle(UserCsv $csv): void
    {
        $csv->send($this->actor, $this->tenant, $this->workspace, $this->operation, $this->row);
    }
}
