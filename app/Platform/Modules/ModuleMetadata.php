<?php

namespace App\Platform\Modules;

/** Presentation categories never confer rights. Old signed/runtime metadata remains valid. */
final class ModuleMetadata
{
    public const BILLING_VERSION = '0.1.0';

    /** @param array<string,mixed> $module */
    public static function requiresCore(array $module): bool
    {
        $kind = $module['kind'] ?? 'skill';
        abort_unless(in_array($kind, ['skill', 'vertical'], true), 403, 'module_kind_unsupported');
        abort_unless(! isset($module['requires_core']) || is_bool($module['requires_core']), 403, 'module_dependencies_invalid');

        // A category change can never remove the historical vertical dependency.
        return $kind === 'vertical' || ($module['requires_core'] ?? false);
    }

    /** @param array<string,mixed> $module */
    public static function category(array $module): string
    {
        $category = $module['category'] ?? ($module['kind'] ?? 'skill');
        abort_unless(in_array($category, ['connector', 'skill', 'vertical', 'administration', 'core'], true), 403, 'module_category_unsupported');

        return $category;
    }
}
