import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowUpRight, Moon, Sun } from 'lucide-react';
import { useState } from 'react';
import { useAppearance } from '@/hooks/use-appearance';
import { useT } from '@/platform/i18n';
import {
    AnalyticsBars,
    AnalyticsFilter,
    AnalyticsKpi,
    AnalyticsPagination,
    AnalyticsPanel,
    AnalyticsTable,
    MetricSource,
} from './components';
import type { Outcome, PersonalOverviewV1, Series, Wallet } from './contracts';
import { TemporalChart } from './temporal-chart';

type Focus = 'requests' | 'attempts' | 'credits';
const outcomes: { id: Outcome; color: Series['color'] }[] = [
    { id: 'completed', color: 1 },
    { id: 'in_progress', color: 2 },
    { id: 'cancelled', color: 3 },
    { id: 'failed', color: 5 },
    { id: 'other', color: 4 },
];
const seriesColors = [1, 2, 3, 4, 5] as const;

export function PersonalOverview({ view }: { view: PersonalOverviewV1 }) {
    const t = useT();
    const { locale, installationExtensions } = usePage<{
        locale: string;
        installationExtensions?: string | null;
    }>().props;
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const [focus, setFocus] = useState<Focus>('requests');
    const [compare, setCompare] = useState(true);
    const [loading, setLoading] = useState(false);
    const { activity, filters, funding, resources, wallets } = view;
    const language = locale.replaceAll('_', '-');
    const numbers = new Intl.NumberFormat(language);
    const number = (value: number) => numbers.format(value);
    const date = new Intl.DateTimeFormat(language, {
        month: 'short',
        day: 'numeric',
        timeZone: 'UTC',
    });
    const timestamp = new Intl.DateTimeFormat(language, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'UTC',
    });
    const period = (value: number) =>
        t('Last :days days', 'Últimos :days dias').replace(
            ':days',
            String(value),
        );
    const formatDate = (value: string) => date.format(new Date(value));
    const formatTime = (value: string) =>
        timestamp.format(new Date(value)) + ' UTC';
    const shown = (value: number | null | undefined) =>
        value == null ? '—' : number(value);
    const change = (next: Partial<typeof filters> & { page?: number }) => {
        const query = { ...filters, ...next };
        router.get(
            '/dashboard',
            {
                days: query.days,
                group: query.group,
                ...(query.workspace && { workspace: query.workspace }),
                ...(query.page && { page: query.page }),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    };
    const labels = {
        requests: t('AI requests', 'Solicitações de IA'),
        attempts: t('Attempt records', 'Registros de tentativa'),
        credits: t('Credits charged', 'Créditos debitados'),
    };
    const states: Record<Outcome, string> = {
        completed: t('Completed', 'Concluída'),
        in_progress: t('In progress', 'Em andamento'),
        cancelled: t('Cancelled', 'Cancelada'),
        failed: t('Failed', 'Falhou'),
        other: t('Other', 'Outro'),
    };
    const coverage = {
        observed: t('Observed', 'Observado'),
        partial: t('Partial coverage', 'Cobertura parcial'),
        unavailable: t('Unavailable', 'Indisponível'),
        stale: t('Stale', 'Desatualizado'),
        suppressed: t('Suppressed', 'Omitido'),
    };
    const walletLabels: Record<Wallet['scope'], string> = {
        workspace: t('Workspace wallet', 'Carteira do workspace'),
        tenant: t('Organization wallet', 'Carteira da organização'),
        installation: t('Installation wallet', 'Carteira da instalação'),
    };
    const selectedWallet =
        wallets.find((wallet) => wallet.scope === funding?.scope) ??
        wallets.find((wallet) => wallet.scope === 'workspace') ??
        wallets.find((wallet) => wallet.scope === 'tenant') ??
        wallets.find((wallet) => wallet.scope === 'installation');
    const walletCaption = selectedWallet
        ? walletLabels[selectedWallet.scope]
        : t('No wallet recorded', 'Nenhuma carteira registrada');
    const chartKeys: Focus[] =
        focus === 'credits' || !compare
            ? [focus]
            : [focus, focus === 'requests' ? 'attempts' : 'requests'];
    const timeUnit =
        filters.group === 'day'
            ? t('per day', 'por dia')
            : t('per week', 'por semana');
    const unit =
        focus === 'credits' ? t('Credits', 'Créditos') : t('Count', 'Contagem');
    const series: Series[] = activity
        ? chartKeys.map((key) => ({
              id: key,
              label: labels[key],
              unit,
              color: key === 'requests' ? 1 : key === 'attempts' ? 2 : 3,
              values: activity.trend.map((item) => item[key]),
          }))
        : [];
    const noScope = t('No accessible workspace', 'Nenhum workspace disponível');
    const title = t('Personal overview', 'Visão geral pessoal');
    const unknownProvider = t(
        'Unattributed provider',
        'Provedor não atribuído',
    );
    const unknownModel = t('Model unavailable', 'Modelo indisponível');
    const details = activity?.details;
    const scopeName = view.scopes.find(
        (scope) => scope.id === filters.workspace,
    )?.name;
    const ranked =
        activity?.providers.map((row, index) => ({
            id: `${row.provider ?? ''}:${row.model ?? ''}`,
            label: row.provider ?? unknownProvider,
            description: row.model ?? unknownModel,
            value: row.count,
            color: seriesColors[index % seriesColors.length],
        })) ?? [];
    const source =
        focus === 'credits'
            ? t('Settled credit ledger', 'Registro de créditos liquidados')
            : t(
                  'Local AI run and attempt records',
                  'Registros locais de execuções e tentativas',
              );
    const expenseNote = t(
        'Credits are internal units. Verified token totals and provider costs are unavailable here.',
        'Créditos são unidades internas. Totais de tokens verificados e custos de provedores estão indisponíveis aqui.',
    );

    return (
        <div className="analytics-view" aria-busy={loading}>
            <Head title={title} />
            <header className="analytics-heading">
                <div>
                    <h1>{title}</h1>
                    <p>
                        {t(
                            'Review your AI activity, credits and available resources for this workspace.',
                            'Acompanhe sua atividade de IA, seus créditos e os recursos disponíveis neste workspace.',
                        )}
                    </p>
                </div>
                <div className="analytics-heading-actions">
                    <span className="analytics-badge">
                        {scopeName ?? noScope}
                    </span>
                    <button
                        type="button"
                        className="analytics-icon-button"
                        aria-label={
                            resolvedAppearance === 'dark'
                                ? t('Use light theme', 'Usar tema claro')
                                : t('Use dark theme', 'Usar tema escuro')
                        }
                        onClick={() =>
                            updateAppearance(
                                resolvedAppearance === 'dark'
                                    ? 'light'
                                    : 'dark',
                            )
                        }
                    >
                        {resolvedAppearance === 'dark' ? (
                            <Sun size={16} />
                        ) : (
                            <Moon size={16} />
                        )}
                    </button>
                </div>
            </header>
            <div className="analytics-toolbar">
                <AnalyticsFilter
                    label={t('Period', 'Período')}
                    value={String(filters.days)}
                    options={[7, 30, 90].map((days) => ({
                        value: String(days),
                        label: period(days),
                    }))}
                    disabled={!activity}
                    onChange={(days) =>
                        change({ days: Number(days) as typeof filters.days })
                    }
                />
                <AnalyticsFilter
                    label={t('Filter by workspace', 'Filtrar por workspace')}
                    value={filters.workspace ?? ''}
                    options={
                        view.scopes.length
                            ? view.scopes.map((scope) => ({
                                  value: scope.id,
                                  label: scope.name,
                              }))
                            : [{ value: '', label: noScope }]
                    }
                    disabled={!view.scopes.length}
                    onChange={(workspace) => change({ workspace })}
                />
                <AnalyticsFilter
                    label={t('Group by', 'Agrupar por')}
                    value={filters.group}
                    options={[
                        { value: 'day', label: t('Day', 'Dia') },
                        { value: 'week', label: t('Week', 'Semana') },
                    ]}
                    disabled={!activity}
                    onChange={(group) =>
                        change({ group: group === 'week' ? 'week' : 'day' })
                    }
                />
                <label className="analytics-control">
                    <input
                        type="checkbox"
                        checked={compare && focus !== 'credits'}
                        disabled={!activity || focus === 'credits'}
                        onChange={(event) => setCompare(event.target.checked)}
                    />
                    <span>{t('Compare series', 'Comparar séries')}</span>
                </label>
                <Link
                    className="analytics-action analytics-toolbar-link"
                    href="/settings/usage"
                >
                    {t('Usage and limits', 'Uso e limites')}{' '}
                    <ArrowUpRight size={14} />
                </Link>
            </div>

            <section
                className="analytics-kpis"
                aria-label={t('Key metrics', 'Indicadores principais')}
            >
                <AnalyticsKpi
                    label={labels.requests}
                    value={shown(activity?.requests)}
                    caption={t(
                        'Personal requests recorded',
                        'Solicitações pessoais registradas',
                    )}
                    selected={focus === 'requests'}
                    onSelect={activity ? () => setFocus('requests') : undefined}
                />
                <AnalyticsKpi
                    label={labels.attempts}
                    value={shown(activity?.attempts)}
                    caption={t(
                        'Recorded per attempt',
                        'Contagem por tentativa',
                    )}
                    selected={focus === 'attempts'}
                    onSelect={activity ? () => setFocus('attempts') : undefined}
                />
                <AnalyticsKpi
                    label={labels.credits}
                    value={shown(activity?.credits)}
                    caption={t(
                        'Settled in this period',
                        'Liquidados neste período',
                    )}
                    selected={focus === 'credits'}
                    onSelect={activity ? () => setFocus('credits') : undefined}
                />
                <AnalyticsKpi
                    label={t('Available credits', 'Créditos disponíveis')}
                    value={shown(selectedWallet?.available)}
                    caption={walletCaption}
                />
                <AnalyticsKpi
                    label={t('Reserved credits', 'Créditos reservados')}
                    value={shown(selectedWallet?.reserved)}
                    caption={walletCaption}
                />
            </section>

            <div className="analytics-grid analytics-grid-primary">
                <AnalyticsPanel
                    title={t('Activity trend', 'Tendência de atividade')}
                    description={t(
                        'Select a metric to explore the records over time.',
                        'Selecione um indicador para consultar os registros ao longo do tempo.',
                    )}
                    action={
                        <span className="analytics-tag">
                            {unit} {timeUnit}
                        </span>
                    }
                    footer={
                        <MetricSource
                            metric={{
                                source,
                                asOf: view.asOf,
                                coverage: activity ? 'observed' : 'unavailable',
                            }}
                            labels={coverage}
                            formatDate={formatTime}
                        />
                    }
                >
                    {activity && (
                        <div
                            className="analytics-chart-total"
                            aria-live="polite"
                        >
                            <strong>{number(activity[focus])}</strong>
                            <span>
                                {labels[focus]} · {period(filters.days)} · UTC
                            </span>
                        </div>
                    )}
                    <TemporalChart
                        dates={activity?.trend.map((item) => item.date) ?? []}
                        series={series}
                        formatNumber={number}
                        formatDate={formatDate}
                        dateLabel={t('Date', 'Data')}
                        label={t(
                            'Time series for the selected activity',
                            'Séries temporais da atividade selecionada',
                        )}
                        showData={t('View chart data', 'Ver dados do gráfico')}
                        empty={noScope}
                    />
                </AnalyticsPanel>

                <AnalyticsPanel
                    title={t('Request outcomes', 'Situação das solicitações')}
                    description={t(
                        'Current state of requests created in the period.',
                        'Situação atual das solicitações criadas no período.',
                    )}
                    footer={
                        activity
                            ? t(
                                  'Attempts are separate records, including retries and attempts stopped before dispatch.',
                                  'Tentativas são registros separados, incluindo repetições e tentativas interrompidas antes do envio.',
                              )
                            : noScope
                    }
                >
                    <AnalyticsBars
                        denominator={activity?.requests ?? 0}
                        formatNumber={number}
                        empty={noScope}
                        rows={
                            activity
                                ? outcomes
                                      .filter(
                                          ({ id }) =>
                                              id !== 'other' ||
                                              activity.outcomes.other > 0,
                                      )
                                      .map(({ id, color }) => ({
                                          id,
                                          color,
                                          label: states[id],
                                          value: activity.outcomes[id],
                                          description: activity.requests
                                              ? (
                                                    activity.outcomes[id] /
                                                    activity.requests
                                                ).toLocaleString(language, {
                                                    style: 'percent',
                                                    maximumFractionDigits: 1,
                                                })
                                              : undefined,
                                      }))
                                : []
                        }
                    />
                </AnalyticsPanel>
            </div>

            <div className="analytics-grid analytics-grid-secondary">
                <AnalyticsPanel
                    title={t('Recent requests', 'Solicitações recentes')}
                    description={t(
                        'Attempts count all records linked to each listed request.',
                        'As tentativas incluem todos os registros vinculados a cada solicitação listada.',
                    )}
                    action={
                        details && (
                            <AnalyticsPagination
                                page={details.page}
                                label={t(
                                    'Request pages',
                                    'Páginas de solicitações',
                                )}
                                previous={t('Previous page', 'Página anterior')}
                                next={t('Next page', 'Próxima página')}
                                onPrevious={
                                    details.page > 1 && !loading
                                        ? () =>
                                              change({ page: details.page - 1 })
                                        : undefined
                                }
                                onNext={
                                    details.more &&
                                    details.page < 1000 &&
                                    !loading
                                        ? () =>
                                              change({ page: details.page + 1 })
                                        : undefined
                                }
                            />
                        )
                    }
                >
                    <AnalyticsTable
                        label={t(
                            'Recent request details',
                            'Detalhes das solicitações recentes',
                        )}
                        empty={
                            activity
                                ? t(
                                      'No requests in this selection.',
                                      'Nenhuma solicitação nesta seleção.',
                                  )
                                : noScope
                        }
                        rows={details?.rows ?? []}
                        getKey={(row) => row.id}
                        columns={[
                            {
                                id: 'provider',
                                label: t(
                                    'Provider / model',
                                    'Provedor / modelo',
                                ),
                                cell: (row) => (
                                    <>
                                        {row.provider ?? unknownProvider}
                                        <small>
                                            {row.model ?? unknownModel}
                                        </small>
                                    </>
                                ),
                            },
                            {
                                id: 'date',
                                label: t('Recorded', 'Registro'),
                                cell: (row) => (
                                    <time dateTime={row.at}>
                                        {formatTime(row.at)}
                                    </time>
                                ),
                            },
                            {
                                id: 'attempts',
                                label: t('Attempts', 'Tentativas'),
                                cell: (row) => number(row.attempts),
                            },
                            {
                                id: 'state',
                                label: t('State', 'Situação'),
                                cell: (row) => (
                                    <span
                                        className="analytics-status"
                                        data-state={row.outcome}
                                    >
                                        {states[row.outcome]}
                                    </span>
                                ),
                            },
                        ]}
                    />
                </AnalyticsPanel>

                <AnalyticsPanel
                    title={t('Providers and models', 'Provedores e modelos')}
                    description={t(
                        'Top recorded combinations by request count.',
                        'Principais combinações registradas por número de solicitações.',
                    )}
                    footer={
                        <MetricSource
                            metric={{
                                source: t(
                                    'Recorded provider and frozen model',
                                    'Provedor registrado e modelo fixado',
                                ),
                                asOf: view.asOf,
                                coverage: activity?.requests
                                    ? ranked.some(
                                          (row) =>
                                              row.description ===
                                                  unknownModel ||
                                              row.label === unknownProvider,
                                      ) ||
                                      ranked.reduce(
                                          (sum, row) => sum + row.value,
                                          0,
                                      ) < activity.requests
                                        ? 'partial'
                                        : 'observed'
                                    : 'unavailable',
                                note: t(
                                    'Attribution describes the request. It does not establish billed provider usage.',
                                    'A atribuição descreve a solicitação. O faturamento do provedor não é verificado aqui.',
                                ),
                            }}
                            labels={coverage}
                            formatDate={formatTime}
                        />
                    }
                >
                    <AnalyticsBars
                        rows={ranked}
                        denominator={ranked[0]?.value ?? 0}
                        formatNumber={number}
                        empty={
                            activity
                                ? t(
                                      'No request records to rank.',
                                      'Nenhum registro de solicitação para classificar.',
                                  )
                                : noScope
                        }
                    />
                </AnalyticsPanel>
            </div>

            <div className="analytics-grid analytics-grid-secondary">
                <AnalyticsPanel
                    title={t(
                        'Resources and extensions',
                        'Recursos e extensões',
                    )}
                    footer={
                        resources &&
                        t(
                            'Connector shortcuts reflect locally recorded connections.',
                            'Os atalhos de conectores refletem conexões registradas localmente.',
                        )
                    }
                >
                    {resources ? (
                        <ul className="analytics-resource-list">
                            <li>
                                <Link href={resources.workspace}>
                                    {t('Open workspace', 'Abrir workspace')}{' '}
                                    <ArrowUpRight size={14} />
                                </Link>
                            </li>
                            <li>
                                <Link href={resources.projects}>
                                    {t(
                                        'Accessible projects',
                                        'Projetos acessíveis',
                                    )}{' '}
                                    <span>
                                        {number(resources.projectCount)}
                                    </span>
                                </Link>
                            </li>
                            {resources.connectors.map((connector) => (
                                <li key={connector.provider + connector.href}>
                                    <Link href={connector.href}>
                                        {connector.provider === 'github'
                                            ? 'GitHub'
                                            : 'Google Drive'}{' '}
                                        · {connector.project}
                                        <ArrowUpRight size={14} />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="analytics-empty">{noScope}</p>
                    )}
                    {installationExtensions && (
                        <Link
                            className="analytics-action"
                            href={installationExtensions}
                        >
                            {t(
                                'Installation extensions',
                                'Extensões da instalação',
                            )}{' '}
                            <ArrowUpRight size={14} />
                        </Link>
                    )}
                </AnalyticsPanel>

                <AnalyticsPanel
                    title={t(
                        'Credit balances and limits',
                        'Saldos e limites de créditos',
                    )}
                    description={t(
                        'Current wallets across your authorized scopes.',
                        'Carteiras atuais nos seus escopos autorizados.',
                    )}
                    footer={expenseNote}
                >
                    <AnalyticsTable
                        rows={wallets}
                        getKey={(wallet) => wallet.scope}
                        label={t(
                            'Credit wallet balances',
                            'Saldos das carteiras de crédito',
                        )}
                        empty={t(
                            'No credit wallet is recorded for this selection.',
                            'Nenhuma carteira de crédito registrada nesta seleção.',
                        )}
                        columns={[
                            {
                                id: 'scope',
                                label: t('Scope', 'Escopo'),
                                cell: (wallet) => walletLabels[wallet.scope],
                            },
                            {
                                id: 'balance',
                                label: t('Balance', 'Saldo'),
                                cell: (wallet) => number(wallet.balance),
                            },
                            {
                                id: 'available',
                                label: t('Available', 'Disponível'),
                                cell: (wallet) => number(wallet.available),
                            },
                            {
                                id: 'reserved',
                                label: t('Reserved', 'Reservado'),
                                cell: (wallet) => number(wallet.reserved),
                            },
                        ]}
                    />
                    {funding && (
                        <p className="analytics-empty">
                            {funding.effective &&
                            funding.debit_enabled &&
                            !funding.free_waiver_effective
                                ? t(
                                      'Credit debiting is enabled for the current workspace policy.',
                                      'O débito de créditos está ativo na política atual do workspace.',
                                  )
                                : t(
                                      'The current workspace policy does not require credit debiting.',
                                      'A política atual do workspace não exige débito de créditos.',
                                  )}
                        </p>
                    )}
                </AnalyticsPanel>
            </div>
        </div>
    );
}
