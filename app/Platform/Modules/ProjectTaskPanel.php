<?php

namespace App\Platform\Modules;

/** v1. Trusted compiled modules only. Called inside the authenticated project Chat context. */
interface ProjectTaskPanel
{
    /** @return array{title:string,url:string}|null A localized title and a same-project, same-origin panel path. */
    public function forChat(string $workspace, string $project): ?array;
}
