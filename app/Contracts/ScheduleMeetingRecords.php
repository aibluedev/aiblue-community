<?php

namespace App\Contracts;

/** Optional business record projection. An external Calendar result is independent of this adapter. */
interface ScheduleMeetingRecords
{
    /** @return array{id:string,title:string,revision:int} Current explicitly shared record; no provider permission. */
    public function resolve(string $workspace, string $project, string $record, bool $lock = false): array;

    /** Trusted verified Calendar receipt only, inside the current actor's TenantContext.
     * Implementations own an atomic, idempotent projection; this never dispatches Calendar.
     *
     * @param  array<string, mixed>  $receipt
     */
    public function link(string $workspace, string $project, string $record, array $receipt): void;
}
