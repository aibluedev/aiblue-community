<?php

namespace App\Contracts;

/** Optional managed-work adapter for a native conversation. */
interface NativeChatWorkspace
{
    /** @return array{url:string} */
    public function panel(string $w, string $project, string $conversation): array;

    public function authorize(string $w, string $project, string $conversation): void;
}
