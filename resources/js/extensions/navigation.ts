/** Presentation links only. Server routes retain all installation and tenant authorization. */
export type ExtensionsView = 'discover' | 'owned' | 'access';
export type ExtensionsScope = {
    tenant_id: string;
    workspace_id: string;
    project_id?: string | null;
};
export type ExtensionsNavigation = {
    discover: string | null;
    owned: string | null;
    access: string;
    updates: string | null;
};

export function extensionNavigation(
    installationHref: string | null,
    scope: ExtensionsScope | null = null,
): ExtensionsNavigation {
    const url =
        installationHref === null
            ? null
            : new URL(installationHref, 'https://navigation.invalid');
    if (
        url &&
        (url.origin !== 'https://navigation.invalid' ||
            url.pathname !== '/extensions')
    ) {
        throw new Error('Unsupported extensions navigation destination.');
    }
    const viewHref = (view: ExtensionsView) => {
        if (!url) return null;
        const query = new URLSearchParams();
        if (scope) {
            query.set('tenant_id', scope.tenant_id);
            query.set('workspace_id', scope.workspace_id);
            if (scope.project_id) query.set('project_id', scope.project_id);
        }
        query.set('view', view);
        return `/extensions?${query.toString()}`;
    };
    if (!scope && !url)
        throw new Error('An authorized extensions destination is required.');
    return {
        discover: viewHref('discover'),
        owned: viewHref('owned'),
        access: scope
            ? `/tenants/${encodeURIComponent(scope.tenant_id)}/workspaces/${encodeURIComponent(scope.workspace_id)}/extensions/access`
            : viewHref('access')!,
        updates: url ? '/settings/updates' : null,
    };
}
