import { Link, router } from '@inertiajs/react';
import { Copy, Check } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    Select,
    Toggle,
    type Workspace,
} from './shared';

export type Affiliate = {
    id: string;
    name: string;
    user_id: number | null;
    status: string;
    version: number;
};
export type Commission = {
    id?: string;
    affiliate_id?: string;
    created_at: string;
    amount_formatted: string;
    classification: string;
    status: string;
    version?: number;
};
export type Totals = {
    classification: string;
    currency: string;
    statuses: Record<string, string>;
}[];
type Program = {
    id: string;
    name: string;
    status: string;
    payment_account: string | null;
    version: number;
};
type Referral = {
    id: string;
    affiliate_id?: string;
    status: string;
    version?: number;
    url: string;
    affiliate_name?: string;
    available?: boolean;
};
type Data = {
    commercial_scope: string;
    programs: Program[];
    selected: Program | null;
    scope_settings: { enabled: boolean; version: number };
    pagination?: Record<string, { page: number; pages: number; total: number }>;
    conversions?: {
        id: string;
        classification: string;
        amount_formatted: string;
        product: string;
        purchase_id: string;
    }[];
    affiliates?: Affiliate[];
    rules?: {
        id: string;
        digest: string;
        configuration: Record<string, unknown>;
        created_at: string;
    }[];
    links?: Referral[];
    clicks?: number;
    signups?: number;
    commissions?: Commission[];
    commission_count?: number;
    page?: number;
    totals?: Totals;
    events?: {
        id: string;
        type: string;
        created_at: string;
        metadata: string;
    }[];
};
export const affiliateRoot = (w?: Workspace | null) =>
    w
        ? `/tenants/${w.tenant_id}/workspaces/${w.id}/administration/affiliates`
        : '/operator/affiliates';

export function ReferralLink({ link }: { link: Referral }) {
    const t = useT();
    const [notice, setNotice] = useState('');
    const [copied, setCopied] = useState(false);
    return (
        <div className="space-y-2">
            <div className="flex min-w-0 items-center gap-2">
                <code
                    dir="ltr"
                    className="min-w-0 flex-1 truncate rounded bg-muted p-2 text-xs"
                    title={link.url}
                >
                    {link.url}
                </code>
                <Button
                    type="button"
                    size="icon"
                    variant="outline"
                    aria-label={t('Copy referral link')}
                    onClick={() => {
                        void (async () => {
                            try {
                                await navigator.clipboard.writeText(link.url);
                                setCopied(true);
                                setNotice(t('Link copied'));
                            } catch {
                                setCopied(false);
                                setNotice(
                                    t(
                                        'Copy failed. Select and copy the displayed link.',
                                    ),
                                );
                            }
                        })();
                    }}
                >
                    {copied ? <Check /> : <Copy />}
                </Button>
            </div>
            {notice && (
                <p role="status" className="text-xs">
                    {notice}
                </p>
            )}
            {link.available === false && (
                <p className="text-xs text-muted-foreground">
                    {t(
                        'This link is not accepting referrals. Review the program, affiliate and effective rule.',
                    )}
                </p>
            )}
        </div>
    );
}

export function CommissionTotals({ totals = [] }: { totals?: Totals }) {
    const t = useT();
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            {totals.map((group) => (
                <section
                    key={`${group.classification}:${group.currency}`}
                    className="rounded-lg border p-3"
                >
                    <h3 className="font-medium">
                        {group.classification === 'simulated'
                            ? 'SIMULATED'
                            : t('Confirmed payment events')}{' '}
                        · {group.currency}
                    </h3>
                    <dl className="mt-2 space-y-1 text-sm">
                        {Object.entries(group.statuses).map(
                            ([state, amount]) => (
                                <div
                                    key={state}
                                    className="flex flex-wrap justify-between gap-2"
                                >
                                    <dt>{t(state)}</dt>
                                    <dd dir="ltr">{amount}</dd>
                                </div>
                            ),
                        )}
                    </dl>
                </section>
            ))}
        </div>
    );
}

function RuleEditor({
    action,
    version,
    currencies,
}: {
    action: string;
    version: number;
    currencies: string[];
}) {
    const t = useT();
    const choose: [string, string] = ['', 'Choose explicitly'];
    const options: [string, string, [string, string][]][] = [
        [
            'type',
            'Commission calculation',
            [
                ['percentage', 'Percentage'],
                ['fixed', 'Fixed amount'],
            ],
        ],
        [
            'basis',
            'Calculation basis',
            [
                ['purchase_amount', 'Confirmed purchase amount'],
                ['eligible_amount', 'Verified eligible amount'],
            ],
        ],
        [
            'eligibility',
            'Purchase eligibility',
            [
                ['one_time', 'First eligible purchase per customer/product'],
                [
                    'recurring',
                    'Recurring, with verified subscription and period',
                ],
            ],
        ],
        [
            'rounding',
            'Rounding',
            [
                ['floor', 'Round down'],
                ['half_up', 'Round half up'],
            ],
        ],
        [
            'conflict_policy',
            'Attribution priority',
            [
                ['first_touch', 'First eligible referral'],
                ['last_touch', 'Last eligible referral'],
            ],
        ],
        [
            'refund_policy',
            'Refund handling',
            [
                ['reverse', 'Append proportional commission adjustment'],
                ['manual_review', 'Record refund for manual review'],
            ],
        ],
        [
            'deactivation_policy',
            'Previously registered referrals after deactivation',
            [
                ['stop_unconverted', 'Stop unconverted referrals'],
                [
                    'honor_registered',
                    'Honor already registered referrals until expiry',
                ],
            ],
        ],
    ];
    return (
        <ActionForm
            action={action}
            label="Save new rule version"
            resetOnSuccess
            transform={(data) => {
                const c = data.configuration as Record<string, string>;
                return {
                    version,
                    configuration: {
                        ...c,
                        products: c.products
                            .split(/\r?\n/)
                            .map((v) => v.trim())
                            .filter(Boolean),
                        window_days: Number(c.window_days),
                        effective_from: c.effective_from
                            ? new Date(c.effective_from).toISOString()
                            : '',
                        effective_until: c.effective_until
                            ? new Date(c.effective_until).toISOString()
                            : null,
                    },
                };
            }}
        >
            <p className="text-sm text-muted-foreground">
                {t(
                    'Choose every policy explicitly. A draft has no commission or attribution defaults. Changes create a new immutable version and never reprice historical purchases.',
                )}
            </p>
            <div className="grid gap-4 sm:grid-cols-2">
                {options.map(([name, label, choices]) => (
                    <Select
                        key={name}
                        name={`configuration[${name}]`}
                        label={label}
                        value=""
                        choices={[choose, ...choices]}
                    />
                ))}
                <Field
                    name="configuration[rate]"
                    label="Percentage or amount in currency units"
                    required
                    maxLength={18}
                />
                <Select
                    name="configuration[currency]"
                    label="Currency"
                    value=""
                    choices={[
                        choose,
                        ...currencies.map((c): [string, string] => [c, c]),
                    ]}
                />
                <Field
                    name="configuration[window_days]"
                    label="Attribution window (days, 1–365)"
                    type="number"
                    required
                />
                <Field
                    name="configuration[effective_from]"
                    label="Effective from (your local time)"
                    type="datetime-local"
                    required
                />
                <Field
                    name="configuration[effective_until]"
                    label="Effective until (optional)"
                    type="datetime-local"
                />
            </div>
            <label className="block space-y-2 text-sm">
                <span>
                    {t('Eligible plan/product references, one per line')}
                </span>
                <textarea
                    name="configuration[products]"
                    required
                    maxLength={12000}
                    rows={4}
                    dir="ltr"
                    className="w-full rounded-lg border bg-background p-3"
                />
            </label>
        </ActionForm>
    );
}

function CommissionAction({ c, action }: { c: Commission; action: string }) {
    const [key] = useState(() => crypto.randomUUID());
    if (!['pending', 'approved'].includes(c.status)) return null;
    return (
        <ActionForm
            action={action}
            label="Record commission status"
            transform={(d) => ({
                ...d,
                version: c.version ?? 1,
                idempotency_key: key,
            })}
        >
            <Select
                name="status"
                label="New status"
                value=""
                choices={
                    c.status === 'pending'
                        ? [
                              ['', 'Choose explicitly'],
                              ['approved', 'approved'],
                              ['cancelled', 'cancelled'],
                          ]
                        : [
                              ['', 'Choose explicitly'],
                              ['paid', 'paid'],
                              ['cancelled', 'cancelled'],
                          ]
                }
            />
            <Field
                name="reference"
                label="Review or payment evidence reference"
                required
                maxLength={240}
            />
        </ActionForm>
    );
}

export default function AffiliatesPage({
    affiliateData: d,
    workspace,
    currencies,
    filters,
}: {
    affiliateData: Data;
    workspace?: Workspace | null;
    currencies: string[];
    filters: { program?: string; q?: string; status?: string; page?: number };
}) {
    const translateUi = useT();
    const t = useT();
    const root = affiliateRoot(workspace),
        p = d.selected;
    const programRoot = p ? `${root}/programs/${p.id}` : '';
    const pages = (name: string, label: string) => {
        const meta = d.pagination?.[name];
        if (!meta || meta.pages <= 1) return null;
        return (
            <nav
                className="flex items-center justify-between gap-3"
                aria-label={t(label)}
            >
                <Button
                    variant="outline"
                    disabled={meta.page <= 1}
                    aria-label={`${t('Previous')} · ${t(label)}`}
                    onClick={() =>
                        router.get(root, {
                            ...filters,
                            program: p?.id,
                            [`${name}_page`]: meta.page - 1,
                        })
                    }
                >
                    {t('Previous')}
                </Button>
                <span className="text-xs">
                    {meta.page} / {meta.pages} · {meta.total}
                </span>
                <Button
                    variant="outline"
                    disabled={meta.page >= meta.pages}
                    aria-label={`${t('Next')} · ${t(label)}`}
                    onClick={() =>
                        router.get(root, {
                            ...filters,
                            program: p?.id,
                            [`${name}_page`]: meta.page + 1,
                        })
                    }
                >
                    {t('Next')}
                </Button>
            </nav>
        );
    };
    return (
        <ManagementShell
            title={translateUi('Affiliates')}
            workspace={workspace}
        >
            <section
                className="surface space-y-3 p-5"
                key={`scope:${d.scope_settings.version}`}
            >
                <h2 className="font-medium">
                    {t('Affiliation availability')} ·{' '}
                    {t(d.scope_settings.enabled ? 'Enabled' : 'Disabled')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'This setting affects only this authorized sales scope. Disabling stops new referrals and purchase attribution; existing history and refund review remain available.',
                    )}
                </p>
                <ActionForm
                    action={`${root}/settings`}
                    method="put"
                    label="Save affiliation availability"
                    transform={(data) => ({
                        version: d.scope_settings.version,
                        enabled: data.enabled === '1',
                    })}
                >
                    <Toggle
                        name="enabled"
                        label="Enable affiliation in this scope"
                        checked={d.scope_settings.enabled}
                    />
                </ActionForm>
            </section>
            <p className="page-description">
                {d.commercial_scope === 'operator'
                    ? t(
                          'Operator sales only. Your customer payments go to your own payment account; aiBlue sales remain separate.',
                      )
                    : t(
                          'Local installation sales only. Workspace sales and attribution remain separate.',
                      )}
            </p>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Clicks and signups are not purchases. Confirmed sales require authenticated payment events from a configured billing bridge. No payment collection or automatic payouts are enabled.',
                )}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    const data = new FormData(e.currentTarget);
                    const query = data.get('q');
                    router.get(root, {
                        q: typeof query === 'string' ? query : '',
                    });
                }}
            >
                <Field
                    name="q"
                    label="Search programs"
                    value={filters.q}
                    maxLength={120}
                />
                <Button variant="outline">{t('Search')}</Button>
            </form>
            <nav
                className="flex flex-wrap gap-3"
                aria-label={t('Affiliate programs')}
            >
                {d.programs.map((program) => (
                    <Link
                        key={program.id}
                        href={`${root}?program=${program.id}`}
                        aria-current={p?.id === program.id ? 'page' : undefined}
                        className="rounded-lg border px-3 py-2 text-sm aria-[current=page]:bg-accent"
                    >
                        {program.name} · {t(program.status)}
                    </Link>
                ))}
            </nav>
            {pages('programs', 'Affiliate programs')}
            <details className="surface p-4">
                <summary className="cursor-pointer font-medium">
                    {t('New affiliate program')}
                </summary>
                <div className="mt-4">
                    <ActionForm
                        action={`${root}/programs`}
                        label="Create draft program"
                        resetOnSuccess
                    >
                        <Field
                            name="name"
                            label="Program name"
                            required
                            maxLength={120}
                        />
                        <Field
                            name="payment_account"
                            label="Payment account reference (not a credential)"
                            maxLength={120}
                        />
                    </ActionForm>
                </div>
            </details>
            {p && (
                <>
                    <section
                        className="surface space-y-4 p-5"
                        key={`${p.id}:${p.version}`}
                    >
                        <h2 className="font-medium">{p.name}</h2>
                        <ActionForm
                            action={programRoot}
                            method="put"
                            label="Save program"
                        >
                            <input
                                type="hidden"
                                name="version"
                                value={p.version}
                            />
                            <Field
                                name="name"
                                label="Program name"
                                required
                                value={p.name}
                                maxLength={120}
                            />
                            <Field
                                name="payment_account"
                                label="Payment account reference (not a credential)"
                                value={p.payment_account}
                                maxLength={120}
                            />
                            <Select
                                name="status"
                                label="Program status"
                                value={p.status}
                                choices={['draft', 'active', 'inactive'].map(
                                    (v) => [v, v],
                                )}
                            />
                        </ActionForm>
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Activation requires an effective complete rule and a payment account reference. The account is frozen after the first recorded purchase.',
                            )}
                        </p>
                    </section>
                    <details className="surface p-5">
                        <summary className="cursor-pointer font-medium">
                            {t('Versioned commission and attribution rules')}
                        </summary>
                        <div className="mt-5 space-y-5">
                            <RuleEditor
                                action={`${programRoot}/rules`}
                                version={p.version}
                                currencies={currencies}
                            />
                            {d.rules?.map((r) => (
                                <details
                                    key={r.id}
                                    className="rounded-lg border p-3"
                                >
                                    <summary className="cursor-pointer text-sm">
                                        {r.created_at} · {r.digest.slice(0, 12)}
                                    </summary>
                                    <pre
                                        dir="ltr"
                                        className="mt-3 overflow-x-auto text-xs whitespace-pre-wrap"
                                    >
                                        {JSON.stringify(
                                            r.configuration,
                                            null,
                                            2,
                                        )}
                                    </pre>
                                </details>
                            ))}
                            {pages('rules', 'Commission rule history')}
                        </div>
                    </details>
                    <section className="surface space-y-4 p-5">
                        <h2 className="font-medium">
                            {t('Attribution activity')}
                        </h2>
                        <p className="text-sm">
                            {t('Clicks')}: {d.clicks} · {t('Signups')}:{' '}
                            {d.signups}
                        </p>
                        <CommissionTotals totals={d.totals} />
                    </section>
                    <details className="surface p-5">
                        <summary className="cursor-pointer font-medium">
                            {t('Register affiliate')}
                        </summary>
                        <div className="mt-4">
                            <ActionForm
                                action={`${programRoot}/affiliates`}
                                label="Save affiliate"
                                resetOnSuccess
                            >
                                <Field
                                    name="name"
                                    label="Affiliate name"
                                    required
                                    maxLength={120}
                                />
                                <Field
                                    name="user_id"
                                    label="Existing authorized user ID (optional)"
                                    type="number"
                                />
                                <Select
                                    name="status"
                                    label="Affiliate status"
                                    value="active"
                                    choices={['active', 'inactive'].map((v) => [
                                        v,
                                        v,
                                    ])}
                                />
                            </ActionForm>
                        </div>
                    </details>
                    {pages('affiliates', 'Affiliates')}
                    {d.affiliates?.map((a) => (
                        <section
                            className="surface space-y-4 p-5"
                            key={`${a.id}:${a.version}`}
                        >
                            <h2 className="font-medium">
                                {a.name} · {t(a.status)}
                            </h2>
                            <details>
                                <summary className="cursor-pointer text-sm">
                                    {t('Edit affiliate')}
                                </summary>
                                <div className="mt-4">
                                    <ActionForm
                                        action={`${programRoot}/affiliates/${a.id}`}
                                        method="put"
                                        label="Save affiliate"
                                    >
                                        <input
                                            type="hidden"
                                            name="version"
                                            value={a.version}
                                        />
                                        <Field
                                            name="name"
                                            label="Affiliate name"
                                            value={a.name}
                                            required
                                            maxLength={120}
                                        />
                                        <Field
                                            name="user_id"
                                            label="Existing authorized user ID (optional)"
                                            type="number"
                                            value={a.user_id}
                                        />
                                        <Select
                                            name="status"
                                            label="Affiliate status"
                                            value={a.status}
                                            choices={['active', 'inactive'].map(
                                                (v) => [v, v],
                                            )}
                                        />
                                    </ActionForm>
                                </div>
                            </details>
                            <ActionForm
                                action={`${programRoot}/links`}
                                label="Generate referral link"
                            >
                                <input
                                    type="hidden"
                                    name="affiliate_id"
                                    value={a.id}
                                />
                            </ActionForm>
                        </section>
                    ))}
                    <section className="surface space-y-4 p-5">
                        <h2 className="font-medium">{t('Referral links')}</h2>
                        {d.links?.map((link) => (
                            <div
                                key={`${link.id}:${link.version}`}
                                className="space-y-3 rounded-lg border p-3"
                            >
                                <p className="text-sm">
                                    {link.affiliate_name} · {t(link.status)}
                                </p>
                                <ReferralLink link={link} />
                                <ActionForm
                                    action={`${programRoot}/links/${link.id}`}
                                    method="put"
                                    label={
                                        link.status === 'active'
                                            ? 'Deactivate link'
                                            : 'Activate link'
                                    }
                                    transform={() => ({
                                        version: link.version ?? 1,
                                        active: link.status !== 'active',
                                    })}
                                >
                                    <></>
                                </ActionForm>
                            </div>
                        ))}
                        {pages('links', 'Referral links')}
                    </section>
                    <details className="surface p-5">
                        <summary className="cursor-pointer font-medium">
                            {t('Recorded purchases')}
                        </summary>
                        <ul className="my-4 space-y-2 text-sm">
                            {d.conversions?.map((c) => (
                                <li key={c.id}>
                                    <bdi>{c.amount_formatted}</bdi> ·{' '}
                                    {c.product} ·{' '}
                                    {c.classification === 'simulated'
                                        ? 'SIMULATED'
                                        : t('Confirmed payment events')}
                                </li>
                            ))}
                        </ul>
                        {pages('conversions', 'Recorded purchases')}
                    </details>
                    <section className="surface space-y-4 p-5">
                        <h2 className="font-medium">{t('Commissions')}</h2>
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Recording paid requires a real evidence reference. This records a reviewed status only and never transfers funds. SIMULATED results remain excluded from real totals. Refund adjustments are separate records requiring review.',
                            )}
                        </p>
                        <form
                            className="flex flex-wrap items-end gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                const status = new FormData(
                                    e.currentTarget,
                                ).get('status');
                                router.get(root, {
                                    program: p.id,
                                    status:
                                        typeof status === 'string'
                                            ? status
                                            : '',
                                });
                            }}
                        >
                            <Select
                                name="status"
                                label="Commission status"
                                value={filters.status ?? ''}
                                choices={[
                                    ['', 'All statuses'],
                                    ...[
                                        'pending',
                                        'approved',
                                        'cancelled',
                                        'paid',
                                    ].map((v): [string, string] => [v, v]),
                                ]}
                            />
                            <Button variant="outline">{t('Filter')}</Button>
                        </form>
                        {!d.commissions?.length && (
                            <p className="text-sm text-muted-foreground">
                                {t('No commissions in this view.')}
                            </p>
                        )}
                        {d.commissions?.map((c) => (
                            <details
                                className="rounded-lg border p-3"
                                key={`${c.id}:${c.version}`}
                            >
                                <summary className="cursor-pointer text-sm">
                                    <bdi>{c.amount_formatted}</bdi> ·{' '}
                                    {t(c.status)} ·{' '}
                                    {c.classification === 'simulated'
                                        ? 'SIMULATED'
                                        : t('Confirmed payment events')}{' '}
                                    ·{' '}
                                    {d.affiliates?.find(
                                        (a) => a.id === c.affiliate_id,
                                    )?.name ?? t('Affiliate')}
                                </summary>
                                <div className="mt-4">
                                    <CommissionAction
                                        c={c}
                                        action={`${programRoot}/commissions/${c.id}`}
                                    />
                                </div>
                            </details>
                        ))}
                        <div className="flex justify-between gap-3">
                            <Button
                                variant="outline"
                                disabled={(d.page ?? 1) <= 1}
                                onClick={() =>
                                    router.get(root, {
                                        ...filters,
                                        program: p.id,
                                        page: (d.page ?? 1) - 1,
                                    })
                                }
                            >
                                {t('Previous')}
                            </Button>
                            <span className="text-sm">
                                {d.page} /{' '}
                                {Math.max(
                                    1,
                                    Math.ceil((d.commission_count ?? 0) / 25),
                                )}
                            </span>
                            <Button
                                variant="outline"
                                disabled={
                                    (d.page ?? 1) * 25 >=
                                    (d.commission_count ?? 0)
                                }
                                onClick={() =>
                                    router.get(root, {
                                        ...filters,
                                        program: p.id,
                                        page: (d.page ?? 1) + 1,
                                    })
                                }
                            >
                                {t('Next')}
                            </Button>
                        </div>
                    </section>
                    <details className="surface p-5">
                        <summary className="cursor-pointer font-medium">
                            {t('Recent audit events')}
                        </summary>
                        <ul className="mt-4 space-y-2 text-xs">
                            {d.events?.map((event) => (
                                <li key={event.id}>
                                    <time>{event.created_at}</time> ·{' '}
                                    <bdi>{event.type}</bdi>
                                </li>
                            ))}
                        </ul>
                        {pages('events', 'Audit history')}
                    </details>
                </>
            )}
        </ManagementShell>
    );
}
