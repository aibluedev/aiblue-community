<?php

namespace App\Contracts;

/** Trusted, scoped lookup of a confirmed conference receipt. No Calendar mutation or token access. */
interface ConfirmedCalendarMeeting
{
    /** @return array{calendar:string,eventId:string,etag:string,url:string,start:string,end:string,timeZone:string} */
    public function meeting(string $workspace, string $project, string $operation): array;
}
