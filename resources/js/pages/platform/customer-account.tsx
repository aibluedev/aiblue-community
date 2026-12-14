import { Head, Link } from '@inertiajs/react';
import { Check, CreditCard, Layers3, Wallet } from 'lucide-react';
import { useEffect, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { useLocale, useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

type Account = {
    base: string;
    test: boolean;
    workspace: string | null;
    currentPlan: string | null;
    status: string;
    access: string | null;
    cancelScheduled: boolean;
    manage: boolean;
    purchasePending: boolean;
    hasPacks: boolean;
    plans: {
        id: string;
        name: string;
        price: string;
        interval: string;
        features: string[];
        canReview: boolean;
    }[];
    wallets: { scope: string; available: number; reserved: number }[];
    allowance: {
        limit: number;
        used: number | null;
        held: number | null;
        remaining: number | null;
    } | null;
    period: string;
    activity: {
        id: string;
        date: string;
        kind: string;
        credits: number;
        reserved: number;
        status: string;
    }[];
    payments: { id: string; reference: string; amount: string }[];
    creditPayments: {
        id: string;
        name: string;
        date: string;
        amount: string;
        status: string;
    }[];
    next: string | null;
};

function Panel({
    id,
    title,
    icon,
    children,
}: {
    id: string;
    title: string;
    icon: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            id={id}
            aria-labelledby={id + '-title'}
            className="surface min-w-0 space-y-3 p-4"
        >
            <h2
                id={id + '-title'}
                className="flex items-center gap-2 text-sm font-semibold"
            >
                {icon}
                {title}
            </h2>
            {children}
        </section>
    );
}

export default function CustomerAccount({
    account,
    section,
}: {
    account: Account;
    section: 'plan' | 'usage' | 'history';
}) {
    const t = useT();
    const number = new Intl.NumberFormat(useLocale().replace('_', '-'));
    const title = t('Plans and credits', 'Planos e créditos');
    const { base, allowance } = account;
    const tools = base + '/plan?purchase_tools=1';
    const sections = [
        ['plan', t('Plan', 'Plano')],
        ['usage', t('Usage', 'Uso')],
        ['history', t('Billing history', 'Histórico de cobrança')],
    ];
    useEffect(() => {
        if (section !== 'plan' && !location.hash) {
            document
                .getElementById(section)
                ?.scrollIntoView({ block: 'nearest' });
        }
    }, [section]);

    return (
        <PlatformLayout>
            <Head title={title} />
            <div className="mx-auto w-full max-w-5xl space-y-3 px-4 pb-6 sm:px-6">
                <header className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h1 className="text-2xl font-semibold">{title}</h1>
                        {account.workspace && (
                            <p className="text-sm text-muted-foreground">
                                {account.workspace}
                            </p>
                        )}
                    </div>
                    {account.test && (
                        <span className="rounded-full bg-brand-subtle px-2.5 py-1 text-xs font-medium text-brand">
                            {t('Test mode', 'Modo de teste')}
                        </span>
                    )}
                </header>
                <nav
                    aria-label={title}
                    className="flex flex-wrap gap-1 border-b pb-2"
                >
                    {sections.map(([id, label]) => (
                        <Button key={id} asChild variant="ghost" size="sm">
                            <a href={'#' + id}>{label}</a>
                        </Button>
                    ))}
                </nav>
                {account.purchasePending && (
                    <p className="surface p-3 text-sm">
                        {t(
                            'A purchase is awaiting confirmation.',
                            'Uma compra aguarda confirmação.',
                        )}{' '}
                        <Link className="underline" href={tools}>
                            {t('Check purchase', 'Consultar compra')}
                        </Link>
                    </p>
                )}
                <div className="grid items-start gap-3 md:grid-cols-2">
                    <Panel
                        id="plan"
                        title={t('Plan', 'Plano')}
                        icon={
                            <Layers3
                                className="size-4 text-brand"
                                aria-hidden
                            />
                        }
                    >
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p className="text-sm font-medium">
                                    {account.currentPlan ?? account.status}
                                </p>
                                {account.currentPlan && (
                                    <p className="text-xs text-muted-foreground">
                                        {account.status}
                                    </p>
                                )}
                                {account.access && (
                                    <p className="text-xs text-muted-foreground">
                                        {account.access}
                                    </p>
                                )}
                                {account.cancelScheduled && (
                                    <p className="text-xs">
                                        {t(
                                            'Cancellation scheduled',
                                            'Cancelamento agendado',
                                        )}
                                    </p>
                                )}
                            </div>
                            {account.manage && (
                                <Button asChild variant="outline" size="sm">
                                    <a href={tools + '#subscription-heading'}>
                                        {t('Manage', 'Gerenciar')}
                                    </a>
                                </Button>
                            )}
                        </div>
                        {account.plans.length > 0 && (
                            <details
                                className="border-t pt-2"
                                open={!account.currentPlan}
                            >
                                <summary className="cursor-pointer text-sm font-medium">
                                    {t('Available plans', 'Planos disponíveis')}
                                </summary>
                                <ul className="mt-2 divide-y">
                                    {account.plans.map((plan) => (
                                        <li
                                            key={plan.id}
                                            className="flex flex-wrap items-start justify-between gap-2 py-2 text-sm"
                                        >
                                            <div className="min-w-0 space-y-0.5">
                                                <p className="font-medium">
                                                    {plan.name}
                                                </p>
                                                <p>
                                                    {plan.price}{' '}
                                                    <span className="text-xs text-muted-foreground">
                                                        {plan.interval}
                                                    </span>
                                                </p>
                                                {plan.features.length > 0 && (
                                                    <p className="flex items-start gap-1 text-xs text-muted-foreground">
                                                        <Check
                                                            aria-hidden
                                                            className="mt-0.5 size-3 shrink-0"
                                                        />
                                                        {plan.features.join(
                                                            ' · ',
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                            <Button
                                                asChild
                                                variant="outline"
                                                size="sm"
                                            >
                                                <a
                                                    href={
                                                        base +
                                                        '/plan?price=' +
                                                        plan.id +
                                                        '#order-review'
                                                    }
                                                    aria-label={t(
                                                        'View {name}',
                                                        'Ver {name}',
                                                        { name: plan.name },
                                                    )}
                                                >
                                                    {plan.canReview
                                                        ? t('Review', 'Revisar')
                                                        : t(
                                                              'Details',
                                                              'Detalhes',
                                                          )}
                                                </a>
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        )}
                    </Panel>
                    <Panel
                        id="usage"
                        title={t('Usage', 'Uso')}
                        icon={
                            <Wallet className="size-4 text-brand" aria-hidden />
                        }
                    >
                        {account.wallets.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'No credit wallet is set up.',
                                    'Ainda não há carteira de créditos.',
                                )}
                            </p>
                        )}
                        {account.wallets.map((wallet) => (
                            <div key={wallet.scope} className="text-sm">
                                <p className="font-medium">
                                    {number.format(wallet.available)}{' '}
                                    {t(
                                        'credits available',
                                        'créditos disponíveis',
                                    )}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {number.format(wallet.reserved)}{' '}
                                    {t('reserved', 'reservados')} ·{' '}
                                    {t('Wallet scope', 'Escopo da carteira')}{' '}
                                    {
                                        {
                                            workspace: t(
                                                'Workspace',
                                                'Workspace',
                                            ),
                                            tenant: t('Tenant', 'Organização'),
                                            installation: t(
                                                'Installation',
                                                'Instalação',
                                            ),
                                        }[wallet.scope]
                                    }
                                </p>
                            </div>
                        ))}
                        {allowance && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Attempts available in the paid period',
                                    'Tentativas disponíveis no período pago',
                                )}
                                {' · '}
                                {allowance.remaining === null
                                    ? t('Unavailable', 'Indisponível')
                                    : number.format(allowance.remaining)}
                            </p>
                        )}
                        {account.hasPacks && (
                            <Button asChild variant="outline" size="sm">
                                <a href={tools + '#credit-packs'}>
                                    {t('Buy credits', 'Comprar créditos')}
                                </a>
                            </Button>
                        )}
                        <details
                            className="border-t pt-2 text-sm"
                            open={section === 'usage'}
                        >
                            <summary className="cursor-pointer font-medium">
                                {t('Recent activity', 'Atividade recente')}
                            </summary>
                            <p className="mt-1 text-xs text-muted-foreground">
                                {account.period}
                            </p>
                            {account.activity.length ? (
                                <ul className="mt-2 divide-y">
                                    {account.activity.map((row) => (
                                        <li key={row.id} className="py-1.5">
                                            <p>
                                                {row.kind} · {row.status}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {row.date} · {row.credits}{' '}
                                                {t('charged', 'debitados')} ·{' '}
                                                {row.reserved}{' '}
                                                {t('reserved', 'reservados')}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {t(
                                        'No activity in this period.',
                                        'Sem atividade neste período.',
                                    )}
                                </p>
                            )}
                        </details>
                    </Panel>
                </div>
                <Panel
                    id="history"
                    title={t('Billing history', 'Histórico de cobrança')}
                    icon={
                        <CreditCard className="size-4 text-brand" aria-hidden />
                    }
                >
                    <div className="grid gap-3 text-sm sm:grid-cols-2">
                        <div className="min-w-0">
                            <h3 className="font-medium">
                                {t(
                                    'Subscription payments',
                                    'Pagamentos da assinatura',
                                )}
                            </h3>
                            {account.payments.length ? (
                                <ul className="mt-1 divide-y">
                                    {account.payments.map((payment) => (
                                        <li
                                            className="flex flex-wrap justify-between gap-1 py-1.5"
                                            key={payment.id}
                                        >
                                            <span className="min-w-0 text-xs break-all text-muted-foreground">
                                                {payment.reference}
                                            </span>
                                            <span>{payment.amount}</span>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'No verified payments yet.',
                                        'Nenhum pagamento verificado.',
                                    )}
                                </p>
                            )}
                            {account.next && (
                                <Link
                                    className="underline"
                                    href={
                                        base +
                                        '/history?after=' +
                                        account.next +
                                        '#history'
                                    }
                                >
                                    {t('More payments', 'Mais pagamentos')}
                                </Link>
                            )}
                        </div>
                        <div className="min-w-0">
                            <h3 className="font-medium">
                                {t('Credit purchases', 'Compras de créditos')}
                            </h3>
                            {account.creditPayments.length ? (
                                <ul className="mt-1 divide-y">
                                    {account.creditPayments.map((payment) => (
                                        <li className="py-1.5" key={payment.id}>
                                            <p>
                                                {payment.name} ·{' '}
                                                {payment.amount}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {payment.date} ·{' '}
                                                {payment.status}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'No credit purchases yet.',
                                        'Nenhuma compra de créditos.',
                                    )}
                                </p>
                            )}
                        </div>
                    </div>
                </Panel>
            </div>
        </PlatformLayout>
    );
}
