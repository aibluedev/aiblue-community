<?php

namespace App\Contracts;

/** Host custody for project members consulting only selected Calendar availability. */
interface CustomerCalendarConnection
{
    /** @return array{selection:list<array{id:string,name:string,timeZone:string}>,lease:?ConnectorLease} */
    public function customerCalendar(string $workspace, string $project, ?string $calendar = null): array;
}
