<?php

namespace App\Platform\AI;

use Closure;

interface Provider
{
    /** Provider protocol is private to adapters. Request uses model, instructions, messages, output_limit, allowed_tools, web_search and opaque turns. Emits normalized events only.
     * @param  array<string, mixed>  $request
     * @param  Closure(string, array<string, mixed>): void  $emit
     * @param  Closure(): bool  $cancelled
     * @return array<string, mixed>
     */
    public function execute(string $key, array $request, Closure $emit, Closure $cancelled): array;
}
