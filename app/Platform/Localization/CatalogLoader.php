<?php

namespace App\Platform\Localization;

use Illuminate\Contracts\Translation\Loader;
use Illuminate\Support\Arr;

/** Decorates Laravel's licensed loader; imported JSON is never a PHP/template path. */
final class CatalogLoader implements Loader
{
    public function __construct(private Loader $base) {}

    /** @return array<string,mixed> */
    public function load($locale, $group, $namespace = null): array
    {
        $lines = $this->base->load($locale, $group, $namespace);
        // Resolve a request/job-scoped service on each load, never capture a prior user's locale.
        $data = app(LanguagePacks::class)->projection($locale);
        $ns = $namespace && $namespace !== '*' ? $namespace : 'community';
        $values = $data['messages'][$ns] ?? [];
        $aliases = [...array_combine(array_keys($values), array_keys($values)), ...($data['aliases'][$ns] ?? [])];
        foreach ($aliases as $alias => $key) {
            if (str_contains($alias, "\0") || ! isset($values[$key])) {
                continue;
            }
            if ($group === '*') {
                $lines[$alias] = $values[$key];
            } elseif (str_starts_with($alias, $group.'.')) {
                Arr::set($lines, substr($alias, strlen($group) + 1), $values[$key]);
            }
        }

        return $lines;
    }

    public function addNamespace($namespace, $hint): void
    {
        $this->base->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path): void
    {
        $this->base->addJsonPath($path);
    }

    /** @return array<string,string> */
    public function namespaces(): array
    {
        return $this->base->namespaces();
    }
}
