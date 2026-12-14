<?php

namespace App\Contracts;

use Illuminate\Http\Request;

/** Trusted extensions declare actual optional tracking; declaration never grants consent. */
interface TrackingConsent
{
    public const VERSION = 1;

    /** @param list<string> $identifiers */
    public function register(string $purpose, string $provider, string $description, array $identifiers, string $duration): void;

    public function allows(Request $request, string $purpose): bool;
}
