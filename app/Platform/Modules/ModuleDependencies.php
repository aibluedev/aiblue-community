<?php

namespace App\Platform\Modules;

use App\Platform\AI\CoreEntitlements;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\PrivateRuntimePackage;
use App\Platform\AI\Scope;

final class ModuleDependencies
{
    /** @param array<string,mixed> $module */
    public function assertAllowed(array $module, ?string $workspace, ?string $project): void
    {
        $requiresCore = ModuleMetadata::requiresCore($module);
        if ($workspace !== null && $project !== null) {
            app(Scope::class)->get('ai_projects', $workspace, $project);
        }
        if (! $requiresCore) {
            return;
        }
        abort_unless($workspace !== null && $project !== null, 403, 'module_project_context_required');
        $runtime = app(CoreRuntime::class);
        $core = $runtime->metadata($workspace, $project);
        abort_unless($core && ! $core['revoked_at'], 403, 'module_core_required');
        $loaded = app(PrivateRuntimePackage::class)->load($core['package_id'])['metadata'];
        abort_unless($loaded['version'] === $core['version'] && $loaded['sha256'] === $core['sha256'] && $loaded['bytes'] === $core['bytes'], 403, 'module_core_integrity_failed');
        app(CoreEntitlements::class)->assertBinding($workspace, $core);
        $mode = $module['core_mode'] ?? 'licensed';
        abort_unless(($mode === 'licensed' && $core['activation'] === 'licensed' && $core['production_authorized']) || ($mode === 'evaluation' && $runtime->status($workspace, $project)['state'] === 'core_evaluation_active'), 403, 'module_core_mode_incompatible');
        $key = $core['package_id'].'@'.$core['version'];
        abort_unless(is_array($module['core_packages'] ?? null) && is_string($module['core_packages'][$key] ?? null) && hash_equals($module['core_packages'][$key], $core['sha256']), 403, 'module_core_version_incompatible');
    }
}
