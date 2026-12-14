import { Head } from '@inertiajs/react';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';
import {
    CommissionTotals,
    ReferralLink,
    type Commission,
    type Totals,
} from './affiliates';

export default function AffiliateResults({
    results,
}: {
    results: {
        id: string;
        name: string;
        program: string;
        status: string;
        commercial_scope: string;
        clicks: number;
        signups: number;
        totals: Totals;
        links: {
            id: string;
            url: string;
            status: string;
            available: boolean;
        }[];
        commissions: Commission[];
    }[];
}) {
    const t = useT();
    return (
        <PlatformLayout>
            <Head title={t('My affiliate activity')} />
            <div className="reading-width space-y-6">
                <h1 className="page-title">{t('My affiliate activity')}</h1>
                <p className="page-description">
                    {t(
                        'Only your authorized affiliate results appear here. Clicks and signups do not confirm purchases. Commission tracking does not transfer funds.',
                    )}
                </p>
                {!results.length && (
                    <p>
                        {t(
                            'No affiliate association is available for your account.',
                        )}
                    </p>
                )}
                {results.map((a) => (
                    <section className="surface space-y-4 p-5" key={a.id}>
                        <h2 className="font-medium">
                            {a.program} · {a.name}
                        </h2>
                        <p className="text-sm">
                            {t(a.status)} ·{' '}
                            {a.commercial_scope === 'aiblue'
                                ? t('Installation sales')
                                : t('Operator sales')}
                        </p>
                        <p className="text-sm">
                            {t('Clicks')}: {a.clicks} · {t('Signups')}:{' '}
                            {a.signups}
                        </p>
                        <CommissionTotals totals={a.totals} />
                        {a.links.map((link) => (
                            <div key={link.id}>
                                <p className="text-xs">{t(link.status)}</p>
                                <ReferralLink link={link} />
                            </div>
                        ))}
                        <ul className="space-y-2 text-sm">
                            {a.commissions.map((c, i) => (
                                <li key={i}>
                                    <bdi>{c.amount_formatted}</bdi> ·{' '}
                                    {t(c.status)} ·{' '}
                                    {c.classification === 'simulated'
                                        ? 'SIMULATED'
                                        : t('Confirmed payment events')}{' '}
                                    · <time>{c.created_at}</time>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </PlatformLayout>
    );
}
