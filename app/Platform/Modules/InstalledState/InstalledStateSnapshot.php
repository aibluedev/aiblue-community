<?php

namespace App\Platform\Modules\InstalledState;

use InvalidArgumentException;

/** Data envelope supplied ONLY by InstalledStateScopeAuthority inside its active snapshot. */
final readonly class InstalledStateSnapshot
{
    /** @var list<string> */
    public array $moduleIds;

    /** @var list<InstalledStateScope> */
    public array $scopes;

    /**
     * @param  array<array-key, mixed>  $moduleIds
     * @param  array<array-key, mixed>  $scopes
     */
    public function __construct(public string $installationId, array $moduleIds, array $scopes)
    {
        $installation = new InstalledStateScope($installationId);
        if (! array_is_list($moduleIds) || ! array_is_list($scopes)) {
            throw new InvalidArgumentException('installed_state_inventory_invalid');
        }
        $modules = [];
        foreach ($moduleIds as $module) {
            if (! is_string($module) || ! preg_match('/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)+\z/', $module) || strlen($module) > 128 || isset($modules[$module])) {
                throw new InvalidArgumentException('installed_state_inventory_invalid');
            }
            $modules[$module] = true;
        }
        $keys = [];
        $validatedScopes = [];
        foreach ($scopes as $scope) {
            if (! $scope instanceof InstalledStateScope || $scope->installationId !== $installationId || isset($keys[$scope->key()])) {
                throw new InvalidArgumentException('installed_state_inventory_invalid');
            }
            $keys[$scope->key()] = true;
            $validatedScopes[] = $scope;
        }
        if (! isset($keys[$installation->key()])) {
            throw new InvalidArgumentException('installed_state_inventory_invalid');
        }
        $this->moduleIds = array_keys($modules);
        $this->scopes = $validatedScopes;
        foreach ($this->scopes as $scope) {
            if ($scope->tenantId !== null && ! isset($keys[(new InstalledStateScope($installationId, $scope->tenantId))->key()])) {
                throw new InvalidArgumentException('installed_state_scope_parent_missing');
            }
            if ($scope->projectId !== null && ! isset($keys[(new InstalledStateScope($installationId, $scope->tenantId, $scope->workspaceId))->key()])) {
                throw new InvalidArgumentException('installed_state_scope_parent_missing');
            }
        }
    }
}
