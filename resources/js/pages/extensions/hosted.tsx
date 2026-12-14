import { Head } from '@inertiajs/react';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';
import {
    CapacityLine,
    Money,
    OfferCard,
    type Capacity,
} from '@/extensions/purchase-ui';
import HostedSelection, {
    type HostedSelectionState,
} from '@/extensions/hosted-selection';

type Plan = {
    id: string;
    name: string;
    capacity: Capacity;
    monthly_credits?: number;
    currency: string;
    draft_amount?: number;
    proposed_minimum_amount?: number;
};

export default function HostedPlans({
    plans,
    activeTier,
    hostedPro,
    includedProducts,
}: {
    plans: Plan[];
    activeTier: string | null;
    hostedPro?: HostedSelectionState | null;
    includedProducts: { id: string; name: string }[];
}) {
    const t = useT();
    const title = t('aiBlue plans', 'Planos aiBlue');
    return (
        <PlatformLayout>
            <Head title={title} />
            <main className="mx-auto w-full max-w-5xl space-y-5 p-4 sm:p-8">
                <h1 className="text-2xl font-semibold">{title}</h1>
                <p>
                    {t(
                        'Core capabilities and managed AI are part of eligible hosted plans.',
                        'Os planos hospedados elegíveis incluem recursos do Core e IA gerenciada.',
                    )}
                </p>
                <div className="grid gap-4 sm:grid-cols-2">
                    {plans.map((plan) => {
                        const amount =
                            plan.draft_amount ?? plan.proposed_minimum_amount;
                        return (
                            <OfferCard
                                key={plan.id}
                                name={plan.name}
                                badge={
                                    activeTier === plan.id
                                        ? t('Current plan', 'Seu plano')
                                        : t('Preview', 'Prévia')
                                }
                                price={
                                    amount === undefined ? null : (
                                        <>
                                            <Money
                                                amount={amount}
                                                currency={plan.currency}
                                            />{' '}
                                            <small>
                                                {t(
                                                    'proposed per month',
                                                    'proposto por mês',
                                                )}
                                            </small>
                                        </>
                                    )
                                }
                            >
                                <CapacityLine capacity={plan.capacity} />
                                {plan.monthly_credits !== undefined && (
                                    <p>
                                        {t(
                                            '{count} proposed monthly credits',
                                            '{count} créditos mensais propostos',
                                            { count: plan.monthly_credits },
                                        )}
                                    </p>
                                )}
                                <p>
                                    {t(
                                        'Use enabled connectors in the projects you can access.',
                                        'Use os conectores habilitados nos projetos aos quais você tem acesso.',
                                    )}
                                </p>
                            </OfferCard>
                        );
                    })}
                </div>
                {hostedPro && (
                    <HostedSelection
                        state={hostedPro}
                        products={includedProducts}
                        reloadProp="hostedPro"
                    />
                )}
            </main>
        </PlatformLayout>
    );
}
