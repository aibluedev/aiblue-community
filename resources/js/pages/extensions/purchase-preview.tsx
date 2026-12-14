import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import ConsumptionNotice from '@/ai/consumption-notice';
import { Button } from '@/components/ui/button';
import { Money, OfferCard } from '@/extensions/purchase-ui';
import { useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

const options = [
    { id: 'pack-small', credits: 100, cents: 500 },
    { id: 'pack-large', credits: 500, cents: 2000 },
    { id: 'plan-plus', credits: 1000, cents: 2900 },
] as const;

type Option = (typeof options)[number];

export default function PurchasePreview({ planUrl }: { planUrl: string }) {
    const t = useT();
    const [selected, setSelected] = useState<Option | null>(null);
    const [completed, setCompleted] = useState(false);
    const [balance, setBalance] = useState(4);
    const [upgraded, setUpgraded] = useState(false);
    const title = t('Plans and credits preview', 'Prévia de planos e créditos');
    const optionName = (option: Option) =>
        option.id === 'plan-plus'
            ? t('Plus demo plan', 'Plano Plus de demonstração')
            : t('{count} credit pack', 'Pacote de {count} créditos', {
                  count: option.credits,
              });

    return (
        <PlatformLayout>
            <Head title={title} />
            <main className="mx-auto w-full max-w-5xl space-y-5 p-4 sm:p-8">
                <header className="space-y-2">
                    <p className="text-sm font-semibold text-brand">
                        {t('Simulation', 'Simulação')}
                    </p>
                    <h1 className="text-2xl font-semibold">{title}</h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Example prices and balance. This preview does not charge or change your account.',
                            'Preços e saldo ilustrativos. Esta prévia não cobra nem altera sua conta.',
                        )}
                    </p>
                    <div className="flex flex-wrap gap-3">
                        <Button variant="outline" asChild>
                            <Link href="/settings/usage">
                                {t('View actual usage', 'Ver uso da conta')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <a href={planUrl}>
                                {t(
                                    'View operator plans',
                                    'Ver planos do operador',
                                )}
                            </a>
                        </Button>
                    </div>
                </header>
                <section className="surface space-y-3 p-5">
                    <h2 className="font-semibold">
                        {t('Demo balance', 'Saldo de demonstração')}
                        {' · '}
                        {t('{count} credits', '{count} créditos', {
                            count: balance,
                        })}
                    </h2>
                    {upgraded && (
                        <p>
                            {t(
                                'Plus demo plan active',
                                'Plano Plus de demonstração ativo',
                            )}
                        </p>
                    )}
                    {balance <= 10 && (
                        <ConsumptionNotice
                            status={{
                                alerts: ['credits_low'],
                                available_credits: balance,
                                basis: 'local-purchase-preview',
                                blocked: false,
                                action: 'view_usage',
                                usage_url: '/settings/usage',
                                billing_url: planUrl,
                            }}
                        />
                    )}
                </section>
                <section
                    aria-label={t(
                        'Demo purchase options',
                        'Opções de compra de demonstração',
                    )}
                    className="grid gap-3 md:grid-cols-3"
                >
                    {options.map((option) => (
                        <OfferCard
                            key={option.id}
                            name={optionName(option)}
                            badge={t('Example offer', 'Oferta ilustrativa')}
                            price={
                                <Money amount={option.cents} currency="USD" />
                            }
                            action={
                                <Button
                                    onClick={() => {
                                        setSelected(option);
                                        setCompleted(false);
                                    }}
                                >
                                    {option.id === 'plan-plus'
                                        ? t('Review upgrade', 'Revisar upgrade')
                                        : t('Buy credits', 'Comprar créditos')}
                                </Button>
                            }
                        >
                            {option.id === 'plan-plus'
                                ? t(
                                      'Monthly plan with 1,000 credits.',
                                      'Plano mensal com 1.000 créditos.',
                                  )
                                : t('One-time payment.', 'Pagamento único.')}
                        </OfferCard>
                    ))}
                </section>
                {selected && (
                    <section
                        aria-label={t(
                            'Review demo purchase',
                            'Revisar compra simulada',
                        )}
                        className="surface space-y-3 p-5"
                    >
                        <h2 className="font-semibold">
                            {optionName(selected)}
                        </h2>
                        <p>
                            <Money amount={selected.cents} currency="USD" />
                        </p>
                        {completed ? (
                            <p role="status">
                                {t(
                                    'Simulation complete.',
                                    'Simulação concluída.',
                                )}
                            </p>
                        ) : (
                            <Button
                                onClick={() => {
                                    setBalance(balance + selected.credits);
                                    if (selected.id === 'plan-plus')
                                        setUpgraded(true);
                                    setCompleted(true);
                                }}
                            >
                                {t('Simulate payment', 'Simular pagamento')}
                            </Button>
                        )}
                    </section>
                )}
            </main>
        </PlatformLayout>
    );
}
