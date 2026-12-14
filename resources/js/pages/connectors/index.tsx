import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { api, base, type Workspace } from '@/ai/api';
import CatalogDialog from '@/connectors/catalog-dialog';
import CustomerToolPlans, {
    type CustomerToolPlanSettings,
} from '@/connectors/customer-tool-plans';
import ProviderMark from '@/connectors/provider-mark';
import {
    connectionState,
    connectionAction,
    browseRequest,
    type Account,
    type CatalogEntry,
} from '@/connectors/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';

type Choice = {
    id?: string;
    name?: string;
    path?: string;
    directory?: boolean;
};
type Choices = { items: Choice[]; next_page: number | null };
export default function Connectors({
    workspace,
    project,
    catalog,
    accounts,
    canManage,
    marketplaceAvailable = false,
    operatorSetup,
    connectorNotice,
    customerToolPlans,
}: {
    workspace: Workspace;
    project: { id: string; name: string };
    catalog: CatalogEntry[];
    accounts: Account[];
    canManage: boolean;
    marketplaceAvailable?: boolean;
    operatorSetup?: {
        provider: string;
        configured: boolean;
        callback: string | null;
    }[];
    connectorNotice?: string | null;
    customerToolPlans?: CustomerToolPlanSettings | null;
}) {
    const t = useT();
    const canAdminister = usePage().props.canAdminister === true;
    const path = `${base(workspace)}/projects/${project.id}`;
    const [selected, setSelected] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [publish, setPublish] = useState(false);
    const [choices, setChoices] = useState<Choices>({
        items: [],
        next_page: null,
    });
    const [installation, setInstallation] = useState('');
    const [repository, setRepository] = useState('');
    const [directory, setDirectory] = useState('');
    const [kind, setKind] = useState('installations');
    const [page, setPage] = useState(1);
    const account = accounts.find((a) => a.provider === selected);
    const entry = catalog.find((e) => e.id === selected);
    const act = async (action: string, data: Record<string, unknown> = {}) => {
        if (!account) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            const result = await api<Choices>(
                `${path}/connectors/accounts/${account.id}`,
                { action, ...data },
            );
            if (action === 'browse') setChoices(result);
            else {
                setNotice(t('connectors.saved'));
                router.reload({ only: ['accounts'] });
            }
        } catch (e) {
            if (
                e instanceof Error &&
                [
                    'connector_expired',
                    'connector_authorization_required',
                ].includes(e.message)
            )
                router.reload({ only: ['accounts'] });
            setError(
                e instanceof Error && e.message.startsWith('connector_')
                    ? t(`connectors.error_${e.message}`)
                    : t('connectors.action_failed'),
            );
        } finally {
            setBusy(false);
        }
    };
    const connect = async (e: CatalogEntry) => {
        if (e.can_open === false) return;
        if (e.href) {
            router.visit(e.href);
            return;
        }
        setSelected(e.id);
        setChoices({ items: [], next_page: null });
        setError('');
        setNotice('');
        setInstallation('');
        setRepository('');
        setDirectory('');
        setPublish(false);
        const existing = accounts.find((a) => a.provider === e.id);
        if (
            !e.configured ||
            (existing &&
                connectionAction(e, existing) !== 'connectors.reconnect')
        )
            return;
        await authorize(e);
    };
    const authorize = async (e: CatalogEntry) => {
        setBusy(true);
        setError('');
        try {
            const r = await api<{ url: string }>(
                `${path}/connectors/oauth/${e.id}`,
                {},
            );
            window.location.assign(r.url);
        } catch {
            setError(t('connectors.action_failed'));
            setBusy(false);
        }
    };
    const browse = (nextKind: string, data: Record<string, unknown> = {}) => {
        setKind(nextKind);
        setPage(Number(data.page ?? 1));
        void act(
            'browse',
            browseRequest(
                nextKind,
                { installation, repository, directory },
                data,
            ),
        );
    };
    return (
        <PlatformLayout>
            <Head title={t('connectors.title')} />
            <div className="mx-auto max-w-6xl space-y-6 p-4 sm:p-8">
                <Link
                    className="text-sm text-muted-foreground underline"
                    href={`${path}/knowledge`}
                >
                    {t('connectors.back')}
                </Link>
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold">
                            {t('connectors.title')}
                        </h1>
                        <p className="text-muted-foreground" dir="auto">
                            {project.name}
                        </p>
                    </div>
                    <CatalogDialog
                        entries={catalog}
                        accounts={accounts}
                        canManage={canManage}
                        skillsHref={
                            canAdminister
                                ? `${path}/advanced#skill-name`
                                : undefined
                        }
                        onSelect={(e) => void connect(e)}
                    />
                </div>
                <p className="max-w-3xl text-sm text-muted-foreground">
                    {t('connectors.project_notice')}
                </p>
                {customerToolPlans && (
                    <CustomerToolPlans
                        settings={customerToolPlans}
                        endpoint={`${path}/connectors/customer-tool-plans`}
                    />
                )}
                {connectorNotice && (
                    <p
                        role={
                            connectorNotice ===
                            'connectors.authorization_failed'
                                ? 'alert'
                                : 'status'
                        }
                    >
                        {t(connectorNotice)}
                    </p>
                )}
                {!canManage && <p>{t('connectors.manager_required')}</p>}
                <div className="grid gap-3 md:grid-cols-2">
                    {catalog
                        .filter((e) => !e.planned)
                        .map((e) => {
                            const a = accounts.find((v) => v.provider === e.id);
                            return (
                                <article
                                    className="space-y-3 rounded-xl border bg-card p-5"
                                    key={e.id}
                                >
                                    <div className="flex flex-wrap justify-between gap-2">
                                        <h2 className="flex items-center gap-2 font-semibold">
                                            <ProviderMark provider={e.id} />
                                            <bdi>
                                                {e.nameKey
                                                    ? t(e.nameKey)
                                                    : e.name}
                                            </bdi>
                                        </h2>
                                        <span className="text-xs">
                                            {t(`connectors.${e.license}`)}
                                        </span>
                                    </div>
                                    <p className="text-sm" dir="auto">
                                        {t(e.description)}
                                    </p>
                                    {e.plan_allowed === false && (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'Your current plan does not include this connector.',
                                                'Seu plano atual não inclui este conector.',
                                            )}
                                        </p>
                                    )}
                                    <p
                                        className="text-xs text-muted-foreground"
                                        dir="auto"
                                    >
                                        {t(
                                            e.permission ??
                                                (e.id === 'google_drive'
                                                    ? 'connectors.drive_permission'
                                                    : 'connectors.github_permission'),
                                        )}
                                    </p>
                                    <p className="text-sm">
                                        {t('connectors.account_state')}:{' '}
                                        {t(
                                            `connectors.state_${connectionState(e, a)}`,
                                        )}
                                    </p>
                                    {e.entitlement && (
                                        <p className="text-xs">
                                            {t(
                                                e.entitlement === 'active'
                                                    ? 'connectors.entitlement_active'
                                                    : 'connectors.entitlement_required',
                                            )}
                                        </p>
                                    )}
                                    {marketplaceAvailable &&
                                        e.license === 'commercial' &&
                                        e.show_purchase !== false && (
                                            <Button asChild>
                                                <Link
                                                    href={`/extensions#extension-official.connector.${e.id}`}
                                                >
                                                    {t(
                                                        'See purchase options',
                                                        'Ver opções de compra',
                                                    )}
                                                </Link>
                                            </Button>
                                        )}
                                    {!canManage &&
                                        e.available_to_customer &&
                                        e.href && (
                                            <Button asChild>
                                                <Link href={e.href}>
                                                    {t(
                                                        'Check availability',
                                                        'Consultar disponibilidade',
                                                    )}
                                                </Link>
                                            </Button>
                                        )}
                                    {canManage && e.can_open !== false && (
                                        <Button
                                            variant="outline"
                                            disabled={busy}
                                            onClick={() => void connect(e)}
                                        >
                                            {t(connectionAction(e, a))}
                                        </Button>
                                    )}
                                </article>
                            );
                        })}
                </div>
                {error && (
                    <p
                        role="alert"
                        className="rounded-lg border p-4 text-destructive"
                    >
                        {error}
                    </p>
                )}
                {notice && <p role="status">{notice}</p>}
                {entry && canManage && (
                    <section
                        aria-label={entry.name}
                        className="space-y-5 rounded-xl border p-5"
                        aria-busy={busy}
                    >
                        <h2 className="text-lg font-semibold">{entry.name}</h2>
                        {!entry.configured && (
                            <p>{t('connectors.operator_setup')}</p>
                        )}
                        {entry.configured && (
                            <Button
                                disabled={busy}
                                variant="outline"
                                onClick={() => void authorize(entry)}
                            >
                                {t(
                                    account
                                        ? 'connectors.reconnect'
                                        : 'connectors.connect',
                                )}
                            </Button>
                        )}
                        <p className="text-sm text-muted-foreground" dir="auto">
                            {t(
                                entry.id === 'google_drive'
                                    ? 'connectors.drive_expiration'
                                    : 'connectors.github_expiration',
                            )}
                        </p>
                        {account && (
                            <p
                                className="text-sm text-muted-foreground"
                                dir="auto"
                            >
                                {t('connectors.reauthorize_notice')}
                            </p>
                        )}
                        {account && (
                            <>
                                <Button
                                    variant="outline"
                                    disabled={
                                        busy ||
                                        account.status === 'disconnected'
                                    }
                                    onClick={() => void act('disconnect')}
                                >
                                    {t('connectors.disconnect')}
                                </Button>
                                {account.status === 'connected' && (
                                    <>
                                        <label className="flex items-start gap-3">
                                            <input
                                                type="checkbox"
                                                checked={publish}
                                                onChange={(e) =>
                                                    setPublish(e.target.checked)
                                                }
                                            />
                                            <span className="text-sm">
                                                {t(
                                                    'connectors.publish_consent',
                                                )}
                                            </span>
                                        </label>
                                        {entry.id === 'google_drive' ? (
                                            <div className="space-y-2">
                                                {account.selection.map((s) => (
                                                    <div
                                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3"
                                                        key={s.id}
                                                    >
                                                        <span
                                                            dir="auto"
                                                            className="min-w-0 break-words"
                                                        >
                                                            {s.name}
                                                        </span>
                                                        <Button
                                                            disabled={
                                                                !publish || busy
                                                            }
                                                            onClick={() =>
                                                                void act(
                                                                    'import',
                                                                    {
                                                                        id: s.id,
                                                                        publish,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            {t(
                                                                'connectors.import',
                                                            )}
                                                        </Button>
                                                    </div>
                                                ))}
                                            </div>
                                        ) : (
                                            <div className="space-y-4">
                                                <Button
                                                    disabled={busy}
                                                    variant="outline"
                                                    onClick={() => {
                                                        setInstallation('');
                                                        setRepository('');
                                                        browse('installations');
                                                    }}
                                                >
                                                    {t(
                                                        'connectors.choose_installation',
                                                    )}
                                                </Button>
                                                {account.selection.map((s) => (
                                                    <Button
                                                        key={s.repository}
                                                        variant="outline"
                                                        disabled={busy}
                                                        onClick={() => {
                                                            setRepository(
                                                                s.repository ??
                                                                    '',
                                                            );
                                                            setInstallation(
                                                                s.installation ??
                                                                    '',
                                                            );
                                                            setDirectory('');
                                                            browse('files', {
                                                                repository:
                                                                    s.repository,
                                                                path: '',
                                                            });
                                                        }}
                                                    >
                                                        {s.name}
                                                    </Button>
                                                ))}
                                                {repository && (
                                                    <div className="flex flex-wrap gap-2">
                                                        <label
                                                            className="sr-only"
                                                            htmlFor="connector-directory"
                                                        >
                                                            {t(
                                                                'connectors.directory',
                                                            )}
                                                        </label>
                                                        <Input
                                                            id="connector-directory"
                                                            value={directory}
                                                            onChange={(e) =>
                                                                setDirectory(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder={t(
                                                                'connectors.directory',
                                                            )}
                                                        />
                                                        <Button
                                                            disabled={busy}
                                                            onClick={() =>
                                                                browse('files')
                                                            }
                                                        >
                                                            {t(
                                                                'connectors.browse',
                                                            )}
                                                        </Button>
                                                    </div>
                                                )}
                                                <div className="space-y-2">
                                                    {choices.items.map((c) => (
                                                        <div
                                                            key={c.id ?? c.path}
                                                            className="flex min-w-0 flex-wrap items-center justify-between gap-3 rounded-lg border p-3"
                                                        >
                                                            <span
                                                                className="min-w-0 break-all"
                                                                dir="auto"
                                                            >
                                                                {c.name ??
                                                                    c.path}
                                                            </span>
                                                            <Button
                                                                variant="outline"
                                                                disabled={
                                                                    busy ||
                                                                    (kind ===
                                                                        'files' &&
                                                                        !c.directory &&
                                                                        !publish)
                                                                }
                                                                onClick={() => {
                                                                    if (
                                                                        kind ===
                                                                        'installations'
                                                                    ) {
                                                                        setInstallation(
                                                                            c.id ??
                                                                                '',
                                                                        );
                                                                        browse(
                                                                            'repositories',
                                                                            {
                                                                                installation:
                                                                                    c.id,
                                                                            },
                                                                        );
                                                                    } else if (
                                                                        kind ===
                                                                        'repositories'
                                                                    ) {
                                                                        void act(
                                                                            'select_repository',
                                                                            {
                                                                                installation,
                                                                                repository:
                                                                                    c.id,
                                                                            },
                                                                        );
                                                                        setRepository(
                                                                            c.id ??
                                                                                '',
                                                                        );
                                                                        setChoices(
                                                                            {
                                                                                items: [],
                                                                                next_page:
                                                                                    null,
                                                                            },
                                                                        );
                                                                    } else if (
                                                                        c.directory
                                                                    ) {
                                                                        setDirectory(
                                                                            c.path ??
                                                                                '',
                                                                        );
                                                                        browse(
                                                                            'files',
                                                                            {
                                                                                path: c.path,
                                                                            },
                                                                        );
                                                                    } else
                                                                        void act(
                                                                            'import',
                                                                            {
                                                                                repository,
                                                                                path: c.path,
                                                                                publish,
                                                                            },
                                                                        );
                                                                }}
                                                            >
                                                                {t(
                                                                    kind ===
                                                                        'files' &&
                                                                        !c.directory
                                                                        ? 'connectors.import'
                                                                        : 'connectors.select',
                                                                )}
                                                            </Button>
                                                        </div>
                                                    ))}
                                                </div>
                                                {choices.next_page && (
                                                    <Button
                                                        disabled={busy}
                                                        onClick={() =>
                                                            browse(kind, {
                                                                page: choices.next_page,
                                                            })
                                                        }
                                                    >
                                                        {t(
                                                            'connectors.next_page',
                                                        )}
                                                    </Button>
                                                )}
                                                {page >= 10 && (
                                                    <p>
                                                        {t(
                                                            'connectors.pagination_limit',
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </>
                                )}
                                <h3 className="font-semibold">
                                    {t('connectors.imported_sources')}
                                </h3>
                                {account.items.map((i) => (
                                    <article
                                        className="space-y-2 rounded-lg border p-3"
                                        key={i.id}
                                    >
                                        <p className="break-words" dir="auto">
                                            {i.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                i.enabled
                                                    ? 'connectors.source_enabled'
                                                    : 'connectors.source_blocked',
                                            )}{' '}
                                            ·{' '}
                                            {t(
                                                `connectors.processing_${i.status ?? 'pending'}`,
                                            )}
                                        </p>
                                        {!!i.unread_pages && (
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'connectors.unread_pages',
                                                    undefined,
                                                    { count: i.unread_pages },
                                                )}
                                            </p>
                                        )}
                                        {i.provenance && (
                                            <p className="text-xs break-all">
                                                <a
                                                    className="underline"
                                                    href={i.provenance.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                >
                                                    {t(
                                                        'connectors.source_attribution',
                                                    )}
                                                </a>{' '}
                                                ·{' '}
                                                <bdi>
                                                    {i.provenance.revision}
                                                </bdi>{' '}
                                                ·{' '}
                                                <time>
                                                    {i.provenance.imported_at}
                                                </time>
                                            </p>
                                        )}
                                        <Button
                                            variant="outline"
                                            disabled={
                                                busy ||
                                                !publish ||
                                                account.status !== 'connected'
                                            }
                                            onClick={() =>
                                                void act('refresh', {
                                                    item: i.id,
                                                    publish,
                                                })
                                            }
                                        >
                                            {t('connectors.refresh')}
                                        </Button>
                                    </article>
                                ))}
                            </>
                        )}
                    </section>
                )}
                <p className="text-xs text-muted-foreground">
                    {t('connectors.service_notice')}
                </p>
                {canManage && operatorSetup && (
                    <details className="rounded-xl border p-5">
                        <summary className="cursor-pointer font-semibold">
                            {t('connectors.setup_details')}
                        </summary>
                        <div className="mt-4 space-y-4">
                            <p className="text-sm" dir="auto">
                                {t('connectors.operator_setup')}
                            </p>
                            {operatorSetup.map((s) => (
                                <div key={s.provider} className="space-y-2">
                                    <h3 className="font-medium">
                                        {s.provider === 'google_drive'
                                            ? 'Google Drive'
                                            : 'GitHub'}
                                    </h3>
                                    <p className="text-xs">
                                        {t(
                                            s.configured
                                                ? 'connectors.client_configured'
                                                : 'connectors.client_missing',
                                        )}
                                    </p>

                                    <>
                                        {s.callback ? (
                                            <>
                                                <label
                                                    className="block text-sm"
                                                    htmlFor={`callback-${s.provider}`}
                                                >
                                                    {t(
                                                        'connectors.exact_callback',
                                                    )}
                                                </label>
                                                <Input
                                                    id={`callback-${s.provider}`}
                                                    readOnly
                                                    value={s.callback}
                                                    dir="ltr"
                                                    onFocus={(e) =>
                                                        e.target.select()
                                                    }
                                                />
                                            </>
                                        ) : (
                                            <p role="status">
                                                {t(
                                                    'connectors.callback_origin_required',
                                                )}
                                            </p>
                                        )}
                                    </>
                                </div>
                            ))}
                        </div>
                    </details>
                )}
            </div>
        </PlatformLayout>
    );
}
