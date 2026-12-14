<?php

namespace App\Contracts;

/** Scoped Calendar scheduling operations. No provider credentials or event listings cross this boundary. */
interface ScheduleMeetingCalendar
{
    /**
     * @return array<string, mixed>
     */
    public function schedulingCalendars(string $workspace, string $project): array;

    /**
     * @return array<string, mixed>
     */
    public function availableSlots(string $workspace, string $project, string $calendar, string $start, string $zone, int $duration): array;

    /**
     * @param  array<string, mixed>  $draft
     * @param  list<string>  $invitees
     * @return array<string, mixed>
     */
    public function prepareMeeting(string $workspace, string $project, string $origin, string $operation, string $calendar, array $draft, array $invitees, bool $meet, ?string $record = null): array;

    /**
     * @return array<string, mixed>
     */
    public function reviewMeeting(string $workspace, string $project, string $origin, string $operation): array;

    /**
     * @return array<string, mixed>
     */
    public function dispatchMeeting(string $workspace, string $project, string $origin, string $operation, bool $reconcile): array;
}
