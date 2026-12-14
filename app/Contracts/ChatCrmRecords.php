<?php

namespace App\Contracts;

/**
 * Optional CRM projection for an already authorized Chat project.
 * The adapter enforces live workspace entitlement and project/record access.
 * No histories, document bodies, credentials or write actions cross this boundary.
 */
interface ChatCrmRecords
{
    public function landing(string $workspace, string $project, string $locale): ?string;

    /** @return list<array{id:string,label:string,kind:string,revision:int,return_url:string}> */
    public function search(string $workspace, string $project, string $query, string $locale): array;

    /** @return array{id:string,label:string,kind:string,revision:int,return_url:string}|null */
    public function resolve(string $workspace, string $project, string $id, string $locale): ?array;

    /** @return list<string> Native document IDs only; no access is conveyed by this list. */
    public function linkedDocuments(string $workspace, string $project, string $id): array;
}
