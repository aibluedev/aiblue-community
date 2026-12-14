import { Link, usePage } from '@inertiajs/react';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    ManagementShell,
    root,
    Select,
    Toggle,
    type Workspace,
} from './shared';

type Operation = {
    id: string;
    kind: 'import' | 'export';
    state: string;
    expires_at: string;
    counts: Record<string, number>;
    unresolved_sends: number;
    page: number;
    pages: number;
    items: {
        number: number;
        email: string;
        name: string;
        state: string;
        error: string | null;
    }[];
};

export default function UserCsv({
    workspace,
    workspaces,
    operation,
}: {
    workspace?: Workspace;
    workspaces: Workspace[];
    operation: Operation | null;
}) {
    const translateUi = useT();
    const t = useT();
    const { locale: currentLocale } = usePage().props;
    const locale = (
        typeof currentLocale === 'string' ? currentLocale : 'en'
    ).replace('_', '-');
    const stateLabel = operation
        ? ({
              preview: 'Preview',
              queued: 'Queued',
              processing: 'Processing',
              completed: 'Completed',
              needs_review: 'Needs review',
          }[operation.state] ?? operation.state)
        : '';
    const path = `${root(workspace)}/csv`;
    const link = (page: number) =>
        `${path}?operation=${operation?.id}&page=${page}`;
    return (
        <ManagementShell
            title={translateUi('Import / export CSV')}
            workspace={workspace}
        >
            <p className="page-description">
                {t(
                    'UTF-8 CSV, comma or semicolon. Maximum 1 MiB and 500 invitation rows. Only email, name and member role are accepted. Accounts and permissions are never overwritten.',
                )}
            </p>
            <a className="underline" href={`${path}/template`}>
                {t('Download CSV template')}
            </a>
            {workspace ? (
                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">{t('Preview invitations')}</h2>
                    <ActionForm
                        action={`${path}/preview`}
                        label="Validate and preview"
                    >
                        <label className="block space-y-2">
                            <span>{t('CSV file')}</span>
                            <input
                                className="block max-w-full text-sm"
                                type="file"
                                name="file"
                                accept=".csv,.txt,text/csv,text/plain"
                                required
                            />
                        </label>
                        <Select
                            name="delimiter"
                            label="Delimiter"
                            choices={[
                                ['comma', 'Comma'],
                                ['semicolon', 'Semicolon'],
                            ]}
                        />
                        <Select
                            name="duplicates"
                            label="Duplicate emails"
                            choices={[
                                ['skip', 'Skip duplicate rows'],
                                ['reject', 'Reject duplicates'],
                            ]}
                        />
                    </ActionForm>
                </section>
            ) : (
                <section className="surface space-y-3 p-5">
                    <h2 className="font-medium">
                        {t('Select the invitation workspace')}
                    </h2>
                    <p>
                        {t(
                            'CSV imports send member invitations only to an authorized workspace. They do not create installation administrators.',
                        )}
                    </p>
                    {workspaces.map((w) => (
                        <Link
                            key={w.id}
                            className="block underline"
                            href={`${root(w)}/csv`}
                        >
                            {w.name}
                        </Link>
                    ))}
                    {workspaces.length === 0 && (
                        <p>{t('No authorized workspace available.')}</p>
                    )}
                </section>
            )}
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">{t('Export authorized users')}</h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Private export, maximum 5,000 users. Available for one hour, only to its creator while permission remains valid. Spreadsheet formula prefixes are treated as text.',
                    )}
                </p>
                <ActionForm
                    action={`${path}/export`}
                    label="Prepare private export"
                >
                    <Select
                        name="delimiter"
                        label="Delimiter"
                        choices={[
                            ['comma', 'Comma'],
                            ['semicolon', 'Semicolon'],
                        ]}
                    />
                </ActionForm>
            </section>
            {operation && (
                <section
                    className="surface space-y-4 p-5"
                    aria-label={t('CSV operation')}
                >
                    <h2 className="font-medium">
                        {t(
                            operation.kind === 'import'
                                ? 'Invitation import'
                                : 'Private export',
                        )}{' '}
                        · {t(stateLabel)}
                    </h2>
                    <p className="text-sm">
                        {t('Private data expires at')}:{' '}
                        {new Intl.DateTimeFormat(locale, {
                            dateStyle: 'short',
                            timeStyle: 'short',
                        }).format(new Date(operation.expires_at))}
                    </p>
                    {operation.kind === 'import' && (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'An accepted email is not proof of delivery or membership. Uncertain sends are not retried automatically. Names in the CSV never overwrite an existing identity.',
                            )}
                        </p>
                    )}
                    {operation.unresolved_sends > 0 && (
                        <p role="alert">
                            {t(
                                'Some email attempts have no final delivery receipt. Review them before any new invitation; nothing is resent automatically.',
                            )}
                        </p>
                    )}
                    {operation.kind === 'export' ? (
                        <a
                            className="underline"
                            href={`${path}/${operation.id}/download`}
                        >
                            {t('Download private CSV')}
                        </a>
                    ) : (
                        <>
                            <dl className="flex flex-wrap gap-4 text-sm">
                                {Object.entries(operation.counts).map(
                                    ([state, count]) => (
                                        <div key={state}>
                                            <dt>{t(`csv_state_${state}`)}</dt>
                                            <dd>{count}</dd>
                                        </div>
                                    ),
                                )}
                            </dl>
                            <div className="overflow-x-auto">
                                <table className="w-full text-start text-sm">
                                    <thead>
                                        <tr>
                                            <th className="p-2 text-start">
                                                {t('Row')}
                                            </th>
                                            <th className="p-2 text-start">
                                                {t('Email address')}
                                            </th>
                                            <th className="p-2 text-start">
                                                {t('Name')}
                                            </th>
                                            <th className="p-2 text-start">
                                                {t('Status')}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {operation.items.map((r) => (
                                            <tr
                                                className="border-t"
                                                key={r.number}
                                            >
                                                <td className="p-2">
                                                    {r.number}
                                                </td>
                                                <td className="p-2 break-all">
                                                    {r.email}
                                                </td>
                                                <td className="p-2 break-words">
                                                    {r.name}
                                                </td>
                                                <td className="p-2">
                                                    {t(
                                                        r.error ??
                                                            `csv_state_${r.state}`,
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <nav
                                aria-label={t('Pagination')}
                                className="flex gap-4"
                            >
                                {operation.page > 1 && (
                                    <Link href={link(operation.page - 1)}>
                                        {t('Previous')}
                                    </Link>
                                )}
                                <span>
                                    {t('Page')} {operation.page}/
                                    {operation.pages}
                                </span>
                                {operation.page < operation.pages && (
                                    <Link href={link(operation.page + 1)}>
                                        {t('Next')}
                                    </Link>
                                )}
                            </nav>
                            {operation.state === 'preview' &&
                                (operation.counts.invalid ? (
                                    <p role="alert">
                                        {t('csv_correct_invalid_rows')}
                                    </p>
                                ) : (
                                    <ActionForm
                                        action={`${path}/${operation.id}/confirm`}
                                        label="Confirm invitation import"
                                    >
                                        <Toggle
                                            name="send_invitations"
                                            label="I authorize sending member invitations for the ready rows shown in this preview."
                                        />
                                    </ActionForm>
                                ))}
                            {operation.state !== 'preview' && (
                                <Link
                                    className="underline"
                                    href={link(operation.page)}
                                    preserveScroll
                                >
                                    {t('Refresh import status')}
                                </Link>
                            )}
                        </>
                    )}
                </section>
            )}
        </ManagementShell>
    );
}
