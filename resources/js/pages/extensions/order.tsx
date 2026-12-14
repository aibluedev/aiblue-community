import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import PlatformLayout from '@/platform/layout';
import { useLocale, useT } from '@/platform/i18n';
import { Button } from '@/components/ui/button';
import {
    CheckoutNote,
    Money,
    ReviewQuote,
    type Quote,
} from '@/extensions/purchase-ui';

type Order = {
    id: string;
    state: string;
    installation_id: string;
    destination: string | null;
    offer: Quote;
    checkout_url: string | null;
    delivery_url?: string | null;
    fulfillments: {
        id: string;
        state: string;
        preview_activation?: 'issue' | 'activate' | 'active';
        receipt: {
            invoice: string;
            amount: number;
            currency: string;
            start: number;
            end: number | null;
        };
    }[];
};

const status: Record<string, [string, string]> = {
    queued: ['Ready for Checkout', 'Pronto para pagamento'],
    checkout_open: ['Payment pending', 'Pagamento pendente'],
    dispatching: ['Preparing Checkout', 'Preparando pagamento'],
    paid: ['Payment verified', 'Pagamento verificado'],
    cancelled: ['Checkout cancelled', 'Pagamento cancelado'],
    rejected: ['Checkout rejected', 'Pagamento recusado'],
    uncertain: ['Needs review', 'Requer revisão'],
};

export default function OrderPage({ order }: { order: Order }) {
    const t = useT();
    const locale = useLocale();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    const send = (action: 'checkout' | 'refresh') => {
        setBusy(true);
        setError(false);
        router.post(
            `/official-store/orders/${order.id}/${action}`,
            {},
            {
                onError: () => setError(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <PlatformLayout>
            <Head title={t('extensions.order')} />
            <section className="mx-auto w-full max-w-4xl space-y-6 p-4 sm:p-8">
                <Button variant="ghost" asChild>
                    <Link href="/extensions">
                        <ArrowLeft />
                        {t('extensions.my_products')}
                    </Link>
                </Button>
                <h1 className="text-2xl font-semibold">
                    {t('extensions.order')}
                </h1>
                <div className="grid items-start gap-5 md:grid-cols-2">
                    <ReviewQuote
                        quote={order.offer}
                        destination={order.destination ?? order.installation_id}
                    />
                    <section
                        className="surface min-w-0 space-y-4 p-5"
                        aria-labelledby="order-status"
                        aria-busy={busy}
                    >
                        <h2
                            id="order-status"
                            role="status"
                            className="text-lg font-semibold"
                        >
                            {t(...(status[order.state] ?? status.uncertain))}
                        </h2>
                        {order.state !== 'paid' && (
                            <p className="text-sm text-muted-foreground">
                                {t('extensions.redirect_not_payment')}
                            </p>
                        )}
                        {order.state === 'uncertain' && (
                            <p className="text-sm">
                                {t(
                                    'Keep this order for support review.',
                                    'Guarde este pedido para revisão pelo suporte.',
                                )}
                            </p>
                        )}
                        {error && (
                            <p role="alert">
                                {t(
                                    'Could not update this order.',
                                    'Não foi possível atualizar este pedido.',
                                )}
                            </p>
                        )}
                        {(order.state === 'queued' ||
                            order.state === 'checkout_open') && (
                            <CheckoutNote />
                        )}
                        {order.state === 'queued' && (
                            <Button
                                disabled={busy}
                                onClick={() => send('checkout')}
                            >
                                {t('extensions.open_checkout')}
                            </Button>
                        )}
                        {order.state === 'checkout_open' && (
                            <div className="flex flex-wrap gap-2">
                                {order.checkout_url && (
                                    <Button asChild>
                                        <a
                                            href={order.checkout_url}
                                            rel="noreferrer"
                                        >
                                            {t('extensions.open_checkout')}
                                        </a>
                                    </Button>
                                )}
                                <Button
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => send('refresh')}
                                >
                                    {t('Check status', 'Consultar situação')}
                                </Button>
                            </div>
                        )}
                        {order.state === 'paid' && order.delivery_url && (
                            <Button asChild>
                                <a href={order.delivery_url}>
                                    {t(
                                        'Continue on your installation',
                                        'Continuar na sua instalação',
                                    )}
                                </a>
                            </Button>
                        )}
                        {order.state === 'paid' &&
                            !order.delivery_url &&
                            order.offer.test_only &&
                            order.offer.product_id === 'official.billing' &&
                            order.fulfillments.some(
                                ({ state }) => state === 'issued',
                            ) && (
                                <div className="space-y-1 text-sm">
                                    <p>
                                        {t(
                                            'In your Community project, open Extensions → Receive Billing license and enter this order ID.',
                                            'No seu projeto Community, abra Extensões → Receber licença de Billing e informe este ID do pedido.',
                                        )}
                                    </p>
                                    <code className="break-all">
                                        {order.id}
                                    </code>
                                </div>
                            )}
                        {order.fulfillments.map(
                            ({ id, state, receipt, preview_activation }) => (
                                <div
                                    className="space-y-2 border-t pt-3 text-sm"
                                    key={id}
                                >
                                    <h3 className="font-semibold">
                                        {t(
                                            'Verified receipt',
                                            'Recibo verificado',
                                        )}
                                    </h3>
                                    <p>
                                        <Money
                                            amount={receipt.amount}
                                            currency={receipt.currency}
                                        />{' '}
                                        ·{' '}
                                        <span className="break-all">
                                            {receipt.invoice}
                                        </span>
                                    </p>
                                    <p>
                                        {new Date(
                                            receipt.start * 1000,
                                        ).toLocaleDateString(locale)}{' '}
                                        –{' '}
                                        {receipt.end === null
                                            ? t(
                                                  'No expiration',
                                                  'Sem vencimento',
                                              )
                                            : new Date(
                                                  receipt.end * 1000,
                                              ).toLocaleDateString(locale)}
                                    </p>
                                    <p>
                                        {preview_activation === 'active'
                                            ? t(
                                                  'License active',
                                                  'Licença ativa',
                                              )
                                            : state === 'issued'
                                              ? t(
                                                    'Ready to activate on your installation',
                                                    'Pronto para ativar na sua instalação',
                                                )
                                              : t(
                                                    'Activation pending',
                                                    'Ativação pendente',
                                                )}
                                    </p>
                                    {state === 'issued' &&
                                        order.delivery_url && (
                                            <details>
                                                <summary>
                                                    {t(
                                                        'License recovery',
                                                        'Recuperação da licença',
                                                    )}
                                                </summary>
                                                <a
                                                    className="underline"
                                                    href={`/official-store/proofs/${id}`}
                                                >
                                                    {t(
                                                        'extensions.download_right',
                                                    )}
                                                </a>
                                            </details>
                                        )}
                                    {preview_activation &&
                                        preview_activation !== 'active' && (
                                            <Button
                                                disabled={busy}
                                                onClick={() => {
                                                    setBusy(true);
                                                    setError(false);
                                                    router.post(
                                                        '/full-preview/activation',
                                                        {
                                                            id,
                                                            order: order.id,
                                                            return_to_order: true,
                                                        },
                                                        {
                                                            onError: () =>
                                                                setError(true),
                                                            onFinish: () =>
                                                                setBusy(false),
                                                        },
                                                    );
                                                }}
                                            >
                                                {preview_activation === 'issue'
                                                    ? t(
                                                          'Deliver test license',
                                                          'Entregar licença de teste',
                                                      )
                                                    : t(
                                                          'Activate test license',
                                                          'Ativar licença de teste',
                                                      )}
                                            </Button>
                                        )}
                                    {state === 'issued' &&
                                        !order.delivery_url && (
                                            <Button variant="outline" asChild>
                                                <a
                                                    href={`/official-store/proofs/${id}`}
                                                >
                                                    {t(
                                                        'extensions.download_right',
                                                    )}
                                                </a>
                                            </Button>
                                        )}
                                </div>
                            ),
                        )}
                    </section>
                </div>
            </section>
        </PlatformLayout>
    );
}
