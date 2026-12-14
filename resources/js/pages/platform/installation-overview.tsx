import OnboardingGuide from '@/components/onboarding-guide';
import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { useLocale, useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

type CurrencyTotal = { currency: string; count: string; amount: string };

type OverviewProps = {
    billing: {
        state: 'unavailable' | 'confirm' | 'select' | 'available';
        workspaces: { id: string; name: string }[];
        selected: string | null;
        totals: {
            livemode: boolean;
            as_of: string;
            invoices: CurrencyTotal[];
            prepaid: CurrencyTotal[];
            pending_grants: string;
            received: {
                currency: string;
                amount: string;
                invoiceShareBasisPoints: number | null;
            }[];
        } | null;
    };
    days: number;
    activity: {
        signedIn: number;
        verified: number;
        pendingInvitations: number;
    };
    system: {
        checkedAt: string;
        ready: boolean;
        workerAt: string | null;
        workerStale: boolean;
        queueDepth: number | null;
        privateVolume: { free: number; total: number } | null;
        releaseIssue: string | null;
        backup: { capturedAt: number; verifiedAt: number } | null;
        installed: string | null;
        edition: string | null;
        candidate: string | null;
        updateBlocker: 'disk' | null;
    };
};

export default function InstallationOverview({
    days,
    billing,
    activity,
    system,
}: OverviewProps) {
    const tr = useT();
    const title = tr('Installation overview', 'Visão geral da instalação');
    const unavailable = tr('Unavailable', 'Indisponível');
    const locale = useLocale();
    const gib = (bytes: number) =>
        (bytes / 2 ** 30).toLocaleString(locale, { maximumFractionDigits: 1 });
    const checkedAt = new Date(system.checkedAt).toLocaleString(locale);
    const metrics = [
        {
            label: tr('Signed-in users', 'Usuários que entraram'),
            value: activity.signedIn,
            detail: tr(
                'People whose last successful sign-in was in this period.',
                'Pessoas cujo último login bem-sucedido ocorreu neste período.',
            ),
        },
        {
            label: tr('Completed verifications', 'Verificações concluídas'),
            value: activity.verified,
            detail: tr(
                'Accounts with email verification recorded in this period.',
                'Contas com verificação de e-mail registrada neste período.',
            ),
        },
    ];

    const totals = billing.totals;
    const activityScale = Math.max(1, ...metrics.map(({ value }) => value));
    const invoiceTitle = tr(
        'Paid subscription invoices',
        'Faturas de assinatura pagas',
    );
    const prepaidTitle = tr(
        'Verified prepaid payments',
        'Pagamentos pré-pagos verificados',
    );

    return (
        <PlatformLayout>
            <Head title={title} />
            <div className="reading-width dashboard-layout space-y-6">
                <header className="dashboard-heading">
                    <h1 className="page-title">{title}</h1>
                    <p className="page-description">
                        {tr(
                            'People, system status and next steps for this installation.',
                            'Pessoas, estado do sistema e próximos passos desta instalação.',
                        )}
                    </p>
                </header>
                <OnboardingGuide audience="operator" />
                <section
                    className="surface space-y-3 p-5 sm:p-6"
                    aria-labelledby="overview-system"
                >
                    <h2 id="overview-system" className="text-lg font-semibold">
                        {tr('Installation health', 'Saúde da instalação')}
                    </h2>
                    <dl className="dashboard-status grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <dt>{tr('Readiness', 'Prontidão')}</dt>
                            <dd>
                                {system.ready
                                    ? tr('Ready', 'Pronto')
                                    : tr(
                                          'Check failed',
                                          'Verificação falhou',
                                      )}{' '}
                                ·{' '}
                                <time dateTime={system.checkedAt}>
                                    {checkedAt}
                                </time>
                            </dd>
                        </div>
                        <div>
                            <dt>
                                {tr(
                                    'Last worker heartbeat',
                                    'Último sinal do worker',
                                )}
                            </dt>
                            <dd>
                                {system.workerAt ? (
                                    <>
                                        <time dateTime={system.workerAt}>
                                            {new Date(
                                                system.workerAt,
                                            ).toLocaleString(locale)}
                                        </time>
                                        {system.workerStale &&
                                            ` · ${tr('Stale', 'Desatualizado')}`}
                                    </>
                                ) : (
                                    unavailable
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt>
                                {tr('Installed release', 'Versão instalada')}
                            </dt>
                            <dd className="break-all">
                                {system.installed ? (
                                    `${system.edition ?? unavailable} · ${system.installed}`
                                ) : (
                                    <Link
                                        className="underline"
                                        href="/settings/updates"
                                    >
                                        {system.releaseIssue ===
                                        'not_configured'
                                            ? tr(
                                                  'Configure the update agent',
                                                  'Configure o agente de atualização',
                                              )
                                            : tr(
                                                  'Check the update agent',
                                                  'Verifique o agente de atualização',
                                              )}
                                    </Link>
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt>
                                {tr(
                                    'Outstanding jobs in monitored queues',
                                    'Trabalhos nas filas monitoradas',
                                )}
                            </dt>
                            <dd>
                                {system.queueDepth ??
                                    tr(
                                        'Queue measurement unavailable',
                                        'Medição da fila indisponível',
                                    )}
                            </dd>
                        </div>
                        <div>
                            <dt>
                                {tr(
                                    'Private storage volume',
                                    'Volume de armazenamento privado',
                                )}
                            </dt>
                            <dd>
                                {system.privateVolume
                                    ? tr(
                                          '{free} GiB free of {total} GiB',
                                          '{free} GiB livres de {total} GiB',
                                          {
                                              free: gib(
                                                  system.privateVolume.free,
                                              ),
                                              total: gib(
                                                  system.privateVolume.total,
                                              ),
                                          },
                                      )
                                    : unavailable}
                            </dd>
                        </div>
                        <div>
                            <dt>
                                {tr(
                                    'Last backup and verified restore',
                                    'Último backup e restauração verificada',
                                )}
                            </dt>
                            <dd>
                                {system.backup ? (
                                    <>
                                        {tr('Backup', 'Backup')} ·{' '}
                                        {new Date(
                                            system.backup.capturedAt * 1000,
                                        ).toLocaleString(locale)}
                                        <br />
                                        {tr(
                                            'Restore verified',
                                            'Restauração verificada',
                                        )}{' '}
                                        ·{' '}
                                        {new Date(
                                            system.backup.verifiedAt * 1000,
                                        ).toLocaleString(locale)}
                                    </>
                                ) : (
                                    tr(
                                        'No verification receipt available',
                                        'Sem recibo de verificação disponível',
                                    )
                                )}
                            </dd>
                        </div>
                    </dl>
                </section>
                <section
                    className="surface dashboard-alert space-y-3 p-5 sm:p-6"
                    aria-labelledby="overview-attention"
                >
                    <h2
                        id="overview-attention"
                        className="text-lg font-semibold"
                    >
                        {tr('Needs attention', 'Precisa de atenção')}
                    </h2>
                    {!system.ready && (
                        <p>
                            {tr(
                                'The latest readiness check failed. Check the database, cache, worker heartbeat and private storage.',
                                'A verificação de prontidão falhou. Confira o banco, cache, sinal do worker e armazenamento privado.',
                            )}
                        </p>
                    )}
                    {system.updateBlocker === 'disk' && (
                        <p>
                            {tr(
                                'The update host reports insufficient staging and recovery space.',
                                'O host de atualização indica espaço insuficiente para preparar e recuperar a atualização.',
                            )}
                        </p>
                    )}
                    {system.candidate && !system.updateBlocker && (
                        <p>
                            {tr(
                                'Compatible release available',
                                'Versão compatível disponível',
                            )}
                            : {system.candidate}
                        </p>
                    )}
                    {(!system.backup ||
                        !system.installed ||
                        system.queueDepth === null ||
                        !system.privateVolume) && (
                        <p>
                            {tr(
                                'Some installation measurements are missing. Check the sources listed above.',
                                'Faltam medições da instalação. Confira as fontes indicadas acima.',
                            )}
                        </p>
                    )}
                    {system.backup &&
                        system.installed &&
                        system.queueDepth !== null &&
                        system.privateVolume &&
                        system.ready &&
                        !system.candidate &&
                        !system.updateBlocker && (
                            <p>
                                {tr(
                                    'No action reported by the available checks.',
                                    'As verificações disponíveis não indicam ações.',
                                )}
                            </p>
                        )}
                    <Button variant="outline" asChild>
                        <Link href="/settings/updates">
                            {tr(
                                'Settings → Updates',
                                'Configurações → Atualizações',
                            )}
                        </Link>
                    </Button>
                </section>
                <section
                    className="surface space-y-4 p-5 sm:p-6"
                    aria-labelledby="overview-activity"
                >
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2
                            id="overview-activity"
                            className="text-lg font-semibold"
                        >
                            {tr('Activity', 'Atividade')}
                        </h2>
                        <nav
                            aria-label={tr(
                                'Activity period',
                                'Período de atividade',
                            )}
                            className="flex gap-2"
                        >
                            {[7, 30, 90].map((value) => (
                                <Button
                                    key={value}
                                    variant={
                                        days === value ? 'default' : 'outline'
                                    }
                                    size="sm"
                                    asChild
                                >
                                    <Link
                                        href={`/operator/overview?days=${value}${billing.selected ? `&billing_workspace=${billing.selected}` : ''}`}
                                        aria-current={
                                            days === value ? 'page' : undefined
                                        }
                                    >
                                        {value} {tr('days', 'dias')}
                                    </Link>
                                </Button>
                            ))}
                        </nav>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {tr('Selected period:', 'Período selecionado:')} {days}{' '}
                        {tr('days', 'dias')}
                    </p>
                    <dl className="grid gap-4 sm:grid-cols-2">
                        {metrics.map(({ label, value, detail }, index) => (
                            <div key={label} className="dashboard-metric">
                                <dt className="font-medium">{label}</dt>
                                <dd className="mt-1 text-2xl tabular-nums">
                                    {value.toLocaleString(locale)}
                                </dd>
                                <dd className="mt-1 text-sm text-muted-foreground">
                                    {detail}
                                </dd>
                                <dd aria-hidden="true">
                                    <svg
                                        viewBox="0 0 96 40"
                                        className="dashboard-activity-chart"
                                    >
                                        <path
                                            d="M0 39.5H96"
                                            className="dashboard-chart-axis"
                                        />
                                        <rect
                                            x="29"
                                            y={
                                                39 -
                                                (value / activityScale) * 35
                                            }
                                            width="38"
                                            height={
                                                (value / activityScale) * 35
                                            }
                                            rx="3"
                                            className={
                                                index === 0
                                                    ? 'dashboard-chart-primary'
                                                    : 'dashboard-chart-secondary'
                                            }
                                        />
                                    </svg>
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <div className="dashboard-metric">
                        <p className="text-sm font-medium">
                            {tr('Pending invitations', 'Convites pendentes')}
                        </p>
                        <p className="mt-1 text-2xl tabular-nums">
                            {activity.pendingInvitations.toLocaleString(locale)}
                        </p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {tr(
                                'Current snapshot of unexpired invitations. The selected period does not apply.',
                                'Retrato atual dos convites vigentes. O período selecionado não se aplica.',
                            )}
                        </p>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {tr('Visits', 'Visitas')}:{' '}
                        {tr(
                            'Not configured. A first-party visit counter is required.',
                            'Não configurado. É necessário um contador próprio de visitas.',
                        )}
                    </p>
                    <Button variant="outline" asChild>
                        <Link href="/operator/users">
                            {tr(
                                'Open user directory',
                                'Abrir diretório de usuários',
                            )}
                        </Link>
                    </Button>
                </section>
                <section
                    className="surface space-y-3 p-5 sm:p-6"
                    aria-labelledby="overview-finance"
                >
                    <h2 id="overview-finance" className="text-lg font-semibold">
                        {tr('Installation billing', 'Cobrança da instalação')}
                    </h2>
                    {billing.workspaces.length > 0 && (
                        <form
                            action="/operator/overview"
                            method="get"
                            className="flex flex-wrap items-center gap-3"
                        >
                            <input type="hidden" name="days" value={days} />
                            <label htmlFor="billing-workspace">
                                {tr('Workspace', 'Workspace')}
                            </label>
                            <select
                                key={billing.selected}
                                className="rounded-md border bg-background p-2"
                                id="billing-workspace"
                                name="billing_workspace"
                                defaultValue={billing.selected ?? ''}
                                required
                            >
                                <option value="" disabled>
                                    {tr(
                                        'Select a workspace',
                                        'Selecione um workspace',
                                    )}
                                </option>
                                {billing.workspaces.map((workspace) => (
                                    <option
                                        key={workspace.id}
                                        value={workspace.id}
                                    >
                                        {workspace.name}
                                    </option>
                                ))}
                            </select>
                            <Button variant="outline" type="submit">
                                {tr('View totals', 'Ver totais')}
                            </Button>
                        </form>
                    )}
                    {totals ? (
                        <>
                            <p className="text-sm text-muted-foreground">
                                {totals.livemode
                                    ? tr('Live', 'Produção')
                                    : tr('Test', 'Teste')}
                                {' · '}
                                {tr(
                                    'All recorded receipts, regardless of the activity period',
                                    'Todos os comprovantes registrados, independentemente do período de atividade',
                                )}
                                {' · '}
                                <time dateTime={totals.as_of}>
                                    {new Date(totals.as_of).toLocaleString(
                                        locale,
                                    )}
                                </time>
                            </p>
                            <div className="grid gap-4 sm:grid-cols-2">
                                {totals.received.map(
                                    ({
                                        currency,
                                        amount,
                                        invoiceShareBasisPoints,
                                    }) => {
                                        const invoice = totals.invoices.find(
                                            (row) => row.currency === currency,
                                        );
                                        const prepaid = totals.prepaid.find(
                                            (row) => row.currency === currency,
                                        );

                                        return (
                                            <div
                                                key={currency}
                                                className="dashboard-metric"
                                            >
                                                <h3 className="font-medium">
                                                    {tr(
                                                        'Received payments',
                                                        'Pagamentos recebidos',
                                                    )}{' '}
                                                    · {currency}
                                                </h3>
                                                <p className="mt-1 text-2xl tabular-nums">
                                                    {amount}
                                                </p>
                                                <div className="mt-3 flex flex-wrap items-center gap-4">
                                                    {invoiceShareBasisPoints !==
                                                        null && (
                                                        <svg
                                                            aria-hidden="true"
                                                            viewBox="0 0 44 44"
                                                            className="size-18 shrink-0"
                                                        >
                                                            <circle
                                                                cx="22"
                                                                cy="22"
                                                                r="17"
                                                                fill="none"
                                                                strokeWidth="7"
                                                                className="dashboard-ring-secondary"
                                                            />
                                                            <circle
                                                                cx="22"
                                                                cy="22"
                                                                r="17"
                                                                fill="none"
                                                                strokeWidth="7"
                                                                pathLength="10000"
                                                                strokeDasharray={`${invoiceShareBasisPoints} 10000`}
                                                                transform="rotate(-90 22 22)"
                                                                className="dashboard-ring-primary"
                                                            />
                                                        </svg>
                                                    )}
                                                    <dl className="space-y-2 text-sm">
                                                        {[
                                                            {
                                                                label: invoiceTitle,
                                                                row: invoice,
                                                            },
                                                            {
                                                                label: prepaidTitle,
                                                                row: prepaid,
                                                            },
                                                        ].map(
                                                            (
                                                                { label, row },
                                                                index,
                                                            ) => (
                                                                <div
                                                                    key={label}
                                                                >
                                                                    <dt
                                                                        className={
                                                                            index ===
                                                                            0
                                                                                ? 'dashboard-key-primary'
                                                                                : 'dashboard-key-secondary'
                                                                        }
                                                                    >
                                                                        {label}
                                                                    </dt>
                                                                    <dd className="tabular-nums">
                                                                        {row
                                                                            ? `${row.amount} · ${row.count} ${tr('receipts', 'comprovantes')}`
                                                                            : tr(
                                                                                  'No recorded receipts',
                                                                                  'Nenhum comprovante registrado',
                                                                              )}
                                                                    </dd>
                                                                </div>
                                                            ),
                                                        )}
                                                    </dl>
                                                </div>
                                            </div>
                                        );
                                    },
                                )}
                                {totals.received.length === 0 && (
                                    <p className="text-sm text-muted-foreground">
                                        {tr(
                                            'No recorded receipts',
                                            'Nenhum comprovante registrado',
                                        )}
                                    </p>
                                )}
                            </div>
                            <p className="text-sm">
                                {tr(
                                    'Verified prepaid payments awaiting credit',
                                    'Pagamentos pré-pagos verificados aguardando crédito',
                                )}
                                {' · '}
                                {totals.pending_grants}
                            </p>
                        </>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            {billing.state === 'confirm'
                                ? tr(
                                      'Open administration and confirm your password to view billing totals.',
                                      'Abra a administração e confirme a senha para ver os totais de cobrança.',
                                  )
                                : billing.state === 'select'
                                  ? tr(
                                        'Select a workspace to view its merchant totals.',
                                        'Selecione um workspace para ver os totais do comerciante.',
                                    )
                                  : tr(
                                        'A merchant summary is unavailable for this workspace.',
                                        'O resumo do comerciante está indisponível neste workspace.',
                                    )}
                        </p>
                    )}
                    <Button variant="outline" asChild>
                        <Link href="/operator">
                            {tr('Open administration', 'Abrir administração')}
                        </Link>
                    </Button>
                </section>
            </div>
        </PlatformLayout>
    );
}
