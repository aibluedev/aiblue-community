<?php

namespace App\Contracts;

/** Trusted optional module. The host owns context assembly, policy, admission and provider dispatch. */
interface ChatSkills
{
    /** @return list<array{id:string,name:string,number:int}> */
    public function choices(string $workspace, string $project): array;

    /** @return array{id:string,name:string,number:int,scope:string,instructions:string,references:string} */
    public function resolve(string $workspace, string $project, string $version): array;

    public function authorizeAuthoring(string $workspace, string $project): void;
}
