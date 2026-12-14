<?php

namespace App\Contracts;

/** Trusted extension boot contract. Translation imports cannot register executable modules. */
interface LanguageCatalogs
{
    public const VERSION = 1;

    /** @param array<string,string> $messages
     * @param array<string,string> $aliases */
    public function register(string $namespace, array $messages, array $aliases = []): void;

    /** @return array<string,array<string,string>> */
    public function sources(): array;
}
