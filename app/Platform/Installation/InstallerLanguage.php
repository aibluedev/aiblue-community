<?php

namespace App\Platform\Installation;

use App\Platform\Localization\CatalogRegistry;

/** Shipped JSON only: available before schema initialization and during service outages. */
final class InstallerLanguage
{
    public function __construct(private CatalogRegistry $registry) {}

    public function text(string $source, string $locale): string
    {
        $enabled = $this->registry->shipped();
        $locale = ($enabled[$locale]['enabled'] ?? false) ? $locale : 'en';
        $base = $this->registry->base($locale);
        $key = $this->registry->aliases()['community'][$source] ?? '';

        return $base['messages']['community'][$key] ?? $this->registry->sources()['community'][$key] ?? $source;
    }
}
