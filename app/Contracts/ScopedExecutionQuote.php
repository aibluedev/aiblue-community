<?php

namespace App\Contracts;

/** Read-only preview using the same capabilities and pricing as scoped admission. */
interface ScopedExecutionQuote
{
    /** @param array<string,array{provider:string,model:string,reasoning?:string,output_tokens?:int}> $stages
     * @param list<array{document:string,revision:string}> $documents
     * @return array<string,mixed> */
    public function quote(string $workspace, string $project, array $stages, array $documents, ?ScopedExecutionReference $source = null): array;
}
