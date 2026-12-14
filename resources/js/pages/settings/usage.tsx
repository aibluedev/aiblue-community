import { operatingModeLabel, creditStatusLabel } from '@/credits/presentation';
import { Head } from '@inertiajs/react';
import { useT } from '@/platform/i18n';
type Wallet = {
    scope?: string;
    plan: string;
    balance: number;
    reserved: number;
    available: number;
};
export type Activity = {
    id: string;
    date: string;
    provider: string;
    model: string;
    credits: number;
    reserved: number;
    status: string;
    debit_enabled: boolean;
    kind: string;
    synthetic: boolean;
};
export function ActivityList({ items }: { items: Activity[] }) {
    const t = useT();
    return (
        <ul className="divide-y">
            {items.map((a) => (
                <li className="space-y-1 py-3 text-sm" key={a.id}>
                    <p>
                        {a.provider} · {a.model}
                        {a.synthetic && (
                            <span className="text-warning ml-2">
                                {t('Synthetic')}
                            </span>
                        )}
                    </p>
                    <p className="text-muted-foreground">
                        {a.date} · {t(creditStatusLabel(a.status))} ·{' '}
                        {t('Credits used')}: {a.credits} · {t('Held')}:{' '}
                        {a.reserved}
                    </p>
                </li>
            ))}
        </ul>
    );
}
function WalletCard({ wallet }: { wallet: Wallet }) {
    const t = useT();
    return (
        <div className="rounded-md border p-4">
            <p className="font-medium">
                {wallet.plan}{' '}
                {wallet.scope && `· ${t(wallet.scope.split(':')[0])}`}
            </p>
            <dl className="mt-3 grid grid-cols-3 gap-3 text-sm">
                <div>
                    <dt className="text-muted-foreground">
                        {t('Available credits')}
                    </dt>
                    <dd className="mt-1 text-xl">{wallet.available}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">{t('Held')}</dt>
                    <dd>{wallet.reserved}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">{t('Balance')}</dt>
                    <dd>{wallet.balance}</dd>
                </div>
            </dl>
        </div>
    );
}
export default function Usage({
    usage,
}: {
    usage: {
        period: { start: string; end: string; timezone: string };
        installation_wallets: Wallet[];
        workspaces: {
            id: string;
            name: string;
            plans: Wallet[];
            default_plan: string;
            mode: string;
            debit_enabled: boolean;
            policy_effective_until: string | null;
            activity: Activity[];
        }[];
    };
}) {
    const t = useT();
    return (
        <>
            <Head title={t('Usage and credits')} />
            <div className="space-y-6">
                <header>
                    <h1 className="text-xl font-semibold">
                        {t('Usage and credits')}
                    </h1>
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t(
                            'Credits are internal units, not money or proof of payment. Your provider token limits still apply.',
                        )}
                    </p>
                </header>
                <div className="status-message space-y-2 text-sm">
                    <p>
                        {t('Activity reporting period')}:{' '}
                        {usage.period.start.slice(0, 10)} →{' '}
                        {usage.period.end.slice(0, 10)} ({usage.period.timezone}
                        )
                    </p>
                    <p>
                        {t(
                            'Credits do not reset automatically. Manual plans have no subscription renewal unless explicitly configured later.',
                        )}
                    </p>
                </div>
                {usage.installation_wallets.map((w, i) => (
                    <WalletCard key={i} wallet={w} />
                ))}
                {usage.workspaces.map((w) => (
                    <section className="surface space-y-4 p-5" key={w.id}>
                        <h2 className="font-medium">{w.name}</h2>
                        <p className="text-sm">
                            {t(operatingModeLabel(w.mode))} ·{' '}
                            {t(
                                w.debit_enabled
                                    ? 'Automatic credit debit explicitly enabled'
                                    : 'No automatic credit debit',
                            )}
                        </p>
                        {w.policy_effective_until && (
                            <p className="text-sm text-muted-foreground">
                                {t('Pricing policy effective until')}:{' '}
                                {w.policy_effective_until}
                            </p>
                        )}
                        {w.plans
                            .filter((p) => p.scope !== 'installation')
                            .map((p) => (
                                <WalletCard key={p.scope} wallet={p} />
                            ))}
                        {w.plans.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Free · No credit wallet assigned. BYOK customers pay their provider directly.',
                                )}
                            </p>
                        )}
                        <h3 className="text-sm font-medium">
                            {t('Recent activity')}
                        </h3>
                        {w.activity.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'No credit-engine activity in this period. Historical token accounting remains available to authorized administrators.',
                                )}
                            </p>
                        ) : (
                            <ActivityList items={w.activity} />
                        )}
                    </section>
                ))}
            </div>
        </>
    );
}
