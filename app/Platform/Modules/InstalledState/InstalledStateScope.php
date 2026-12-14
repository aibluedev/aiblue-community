<?php

namespace App\Platform\Modules\InstalledState;

use InvalidArgumentException;

/** A value identifies a scope; its construction alone does not grant observation authority. */
final readonly class InstalledStateScope
{
    public function __construct(
        public string $installationId,
        public ?string $tenantId = null,
        public ?string $workspaceId = null,
        public ?string $projectId = null,
    ) {
        foreach ([$installationId, $tenantId, $workspaceId, $projectId] as $id) {
            if ($id !== null && ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id)) {
                throw new InvalidArgumentException('installed_state_scope_invalid');
            }
        }
        if (($workspaceId !== null && $tenantId === null) || ($projectId !== null && $workspaceId === null)) {
            throw new InvalidArgumentException('installed_state_scope_invalid');
        }
    }

    /** @return array{installation_id:string,tenant_id:?string,workspace_id:?string,project_id:?string} */
    public function toArray(): array
    {
        return ['installation_id' => $this->installationId, 'tenant_id' => $this->tenantId, 'workspace_id' => $this->workspaceId, 'project_id' => $this->projectId];
    }

    public function key(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
