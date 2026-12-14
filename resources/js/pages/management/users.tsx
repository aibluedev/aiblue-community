import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    root,
    Select,
    type Workspace,
} from './shared';
type Entry = {
    id: number;
    name: string;
    email: string;
    email_verified_at: string | null;
    account_status: string;
    role: string;
    assigned_plan: string;
    last_login_at: string | null;
};
type Invitation = {
    id: string;
    email: string;
    expires_at: string;
    accepted_at: string | null;
};
export default function Users({
    directory,
    filters,
    workspace,
    workspaces,
}: {
    directory: {
        items: Entry[];
        total: number;
        page: number;
        pages: number;
        invitations: Invitation[];
    };
    filters: Record<string, string>;
    workspace?: Workspace;
    workspaces: Workspace[];
}) {
    const translateUi = useT();
    const t = useT();
    const path = root(workspace);
    return (
        <ManagementShell title={translateUi('Users')} workspace={workspace}>
            <p className="page-description">
                {t(
                    'Manage access without deleting conversations, files or usage history.',
                )}
            </p>
            <Link
                className="inline-flex rounded-md border px-4 py-2 text-sm focus-visible:outline-2 focus-visible:outline-ring"
                href={`${path}/csv`}
            >
                {t('Import / export CSV')}
            </Link>
            <form
                action={path}
                method="get"
                className="surface grid gap-4 p-4 sm:grid-cols-3"
            >
                <Field
                    name="q"
                    label="Search users"
                    value={filters.q}
                    maxLength={120}
                />
                <Select
                    name="status"
                    label="Account status"
                    value={filters.status ?? ''}
                    choices={[
                        ['', 'All statuses'],
                        ['active', 'Active'],
                        ['pending', 'Awaiting approval'],
                        ['suspended', 'Suspended'],
                    ]}
                />
                <Select
                    name="role"
                    label="Role"
                    value={filters.role ?? ''}
                    choices={[
                        ['', 'All roles'],
                        [
                            workspace ? 'admin' : 'installation_admin',
                            workspace
                                ? 'Workspace administrator'
                                : 'Installation administrator',
                        ],
                        ['member', 'Member'],
                    ]}
                />
                <Button variant="outline">{t('Search')}</Button>
            </form>
            <p className="text-sm text-muted-foreground">
                {directory.total} {t('users')} · {t('Page')} {directory.page}/
                {directory.pages}
            </p>
            <div className="surface divide-y">
                {directory.items.length === 0 && (
                    <p className="p-5">{t('No users found.')}</p>
                )}
                {directory.items.map((u) => (
                    <Link
                        key={u.id}
                        href={`${path}/${u.id}`}
                        className="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                    >
                        <div>
                            <span className="font-medium">{u.name}</span>
                            <p className="text-sm text-muted-foreground">
                                {u.email} ·{' '}
                                {t(
                                    u.email_verified_at
                                        ? 'Verified'
                                        : 'Unverified',
                                )}
                            </p>
                        </div>
                        <div className="text-sm">
                            <p>
                                {t(u.account_status)} · {t(u.role)} ·{' '}
                                {u.assigned_plan}
                            </p>
                            <p className="text-muted-foreground">
                                {t('Last sign-in')}:{' '}
                                {u.last_login_at ?? t('Not recorded')}
                            </p>
                        </div>
                    </Link>
                ))}
            </div>
            <nav aria-label={t('Pagination')} className="flex gap-4">
                {directory.page > 1 && (
                    <Link
                        href={`${path}?${new URLSearchParams({ ...filters, page: String(directory.page - 1) })}`}
                    >
                        {t('Previous')}
                    </Link>
                )}
                {directory.page < directory.pages && (
                    <Link
                        href={`${path}?${new URLSearchParams({ ...filters, page: String(directory.page + 1) })}`}
                    >
                        {t('Next')}
                    </Link>
                )}
            </nav>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">{t('Invite user')}</h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'An invitation grants member access only to the selected workspace.',
                    )}
                </p>
                {workspace || workspaces.length > 0 ? (
                    <ActionForm
                        action={`${path}/invitations`}
                        label="Send invitation"
                        transform={(data) => {
                            if (workspace)
                                return {
                                    email:
                                        typeof data.email === 'string'
                                            ? data.email
                                            : '',
                                };
                            const selected = workspaces.find(
                                (w) => w.id === data.workspace_id,
                            );
                            return { ...data, tenant_id: selected?.tenant_id };
                        }}
                    >
                        <Field
                            name="email"
                            label="Email address"
                            type="email"
                            required
                        />
                        {!workspace && (
                            <Select
                                name="workspace_id"
                                label="Workspace"
                                choices={workspaces.map((w) => [w.id, w.name])}
                            />
                        )}
                    </ActionForm>
                ) : (
                    <p>{t('No authorized workspace available.')}</p>
                )}
                <h3 className="pt-4 text-sm font-medium">
                    {t('Recent invitations')}
                </h3>
                <ul className="space-y-2 text-sm">
                    {directory.invitations.map((i) => (
                        <li
                            key={i.id}
                            className="flex flex-wrap justify-between gap-2"
                        >
                            <span>{i.email}</span>
                            <span className="text-muted-foreground">
                                {t(
                                    i.accepted_at
                                        ? 'Accepted'
                                        : Date.parse(i.expires_at) < Date.now()
                                          ? 'Expired'
                                          : 'Pending invitation',
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            </section>
        </ManagementShell>
    );
}
