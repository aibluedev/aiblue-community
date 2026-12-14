import type { Workspace } from '../ai/api';

/** Navigation never selects an account or invents a default project. */
export function connectorHref(
    workspace?: Workspace,
    project?: { id: string },
): string {
    if (!workspace) return '/dashboard?entry=connectors';
    const root = `/tenants/${workspace.tenant_id}/workspaces/${workspace.id}`;
    return project
        ? `${root}/projects/${project.id}/connectors`
        : `${root}/projects?entry=connectors`;
}

export function choosingConnectorProject(url: string): boolean {
    return (
        new URL(url, 'https://navigation.invalid').searchParams.get('entry') ===
        'connectors'
    );
}
