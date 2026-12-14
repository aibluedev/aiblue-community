export type CatalogEntry = {
    plan_allowed?: boolean;
    nameKey?: string;
    permission?: string;
    href?: string;
    available_to_customer?: boolean;
    can_open?: boolean;
    show_purchase?: boolean;
    entitlement?: string;
    connection_status?: string;
    id: string;
    name: string;
    category: string;
    description: string;
    license: 'included' | 'commercial';
    planned: boolean;
    configured: boolean;
};
export type ConnectorItem = {
    id: string;
    name: string | null;
    source_id: string | null;
    enabled: boolean;
    status: string | null;
    unread_pages?: number;
    provenance: { url: string; revision: string; imported_at: string } | null;
};
export type Account = {
    id: string;
    provider: string;
    status: string;
    selection: {
        id?: string;
        name: string;
        repository?: string;
        installation?: string;
    }[];
    items: ConnectorItem[];
};
export function filterCatalog(
    entries: CatalogEntry[],
    query: string,
    category: string,
    describe: (key: string) => string,
) {
    const search = query.trim().normalize('NFKC').toLocaleLowerCase();
    return entries.filter(
        (e) =>
            (category === 'all' || e.category === category) &&
            `${e.name} ${e.nameKey ? describe(e.nameKey) : ''} ${describe(e.description)}`
                .normalize('NFKC')
                .toLocaleLowerCase()
                .includes(search),
    );
}
export function connectionState(
    entry: CatalogEntry,
    account?: Account,
): string {
    if (entry.planned) return 'coming_soon';
    if (entry.connection_status) return entry.connection_status;
    if (account && account.status !== 'disconnected') return account.status;
    return entry.configured ? 'not_connected' : 'setup_required';
}

export function connectionAction(
    entry: CatalogEntry,
    account?: Account,
): string {
    if (entry.href) return 'connectors.open_official';
    if (!entry.configured) return 'connectors.setup';
    if (
        account &&
        ['expired', 'authorization_required', 'disconnected'].includes(
            account.status,
        )
    )
        return 'connectors.reconnect';
    return account ? 'connectors.manage' : 'connectors.connect';
}

/** Send only selectors used by this step; empty unrelated IDs are not valid IDs. */
export function browseRequest(
    kind: string,
    current: { installation: string; repository: string; directory: string },
    changes: Record<string, unknown> = {},
): Record<string, unknown> {
    const request: Record<string, unknown> = { ...changes, kind };
    if (kind === 'repositories')
        request.installation = changes.installation ?? current.installation;
    if (kind === 'files') {
        request.repository = changes.repository ?? current.repository;
        request.path = changes.path ?? current.directory;
    }
    return request;
}
