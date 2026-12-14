<?php

namespace App\Contracts;

/** Optional Full integration. Evidence is user data; host instructions contain no source text. */
interface RegulatoryContext
{
    public function managementLink(string $workspace, string $project): ?string;

    /** @return array{manifest:array<string,mixed>,evidence:string,instructions:string}|null */
    public function select(string $workspace, string $project, string $question, int $remaining): ?array;

    /** @param array<string,mixed> $manifest */
    public function assertCurrent(string $workspace, string $project, array $manifest, bool $historical = false): void;
}
