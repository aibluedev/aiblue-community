import { Head, usePage, Link } from '@inertiajs/react';
import { useCallback, useMemo, useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { EmbeddedPayment } from '@/extensions/embedded-payment';
import { ReviewQuote, type Quote } from '@/extensions/purchase-ui';
import PlatformLayout from '@/platform/layout';
import ExtensionsHeader from '@/extensions/header';
import { extensionNavigation } from '@/extensions/navigation';
import { useT } from '@/platform/i18n';

type Order = {
    id: string;
    state: string;
    buyer: boolean;
    embedded_checkout: boolean;
    checkout_delivery_unavailable: boolean;
    checkout_url: string | null;
    fulfillments: { id: string; state: string; payment_status: string }[];
};
type Purchase = {
    order: Order | null;
    quote: Quote;
    offer_id?: string;
    terms_sha256?: string;
};
export default function TenantBillingPurchase({
    purchase: initial,
    tenant,
    workspace,
}: {
    purchase: Purchase;
    tenant: string;
    workspace: string;
}) {
    const t = useT();
    const installationHref = usePage<{
        installationExtensions?: string | null;
    }>().props.installationExtensions;
    const navigation = extensionNavigation(installationHref ?? null, {
        tenant_id: tenant,
        workspace_id: workspace,
    });
    const [purchase, setPurchase] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const [claimed, setClaimed] = useState<string | null>(null);
    const url = `/tenants/${tenant}/workspaces/${workspace}/extensions/billing-purchase`;
    const order = purchase.order;
    const quote = {
        ...purchase.quote,
        renewal: t(
            'Lifetime use of the licensed version. Includes 12 months of updates and support. Each optional USD 10 purchase adds 6 months of updates and support.',
            'Uso vitalício da versão licenciada. Inclui 12 meses de atualizações e suporte. Cada compra opcional de US$ 10 acrescenta 6 meses de atualizações e suporte.',
        ),
    };
    const body = useMemo(
        () => ({
            action: 'token',
            order: order?.id ?? null,
            offer: null,
            terms_sha256: null,
        }),
        [order?.id],
    );
    async function act(action: string) {
        setBusy(true);
        setFailed(false);
        try {
            const result = await api<Purchase & { status?: string }>(url, {
                action,
                order: order?.id ?? null,
                offer: action === 'start' ? purchase.offer_id : null,
                terms_sha256: action === 'start' ? purchase.terms_sha256 : null,
            });
            if (result.status) setClaimed(result.status);
            else setPurchase(result);
        } catch {
            setFailed(true);
        } finally {
            setBusy(false);
        }
    }
    const refresh = useCallback(() => {
        void act('status');
    }, [url, order?.id]); // explicit read, never another Checkout
    const labels: Record<string, string> = {
        queued: t('Order saved', 'Pedido salvo'),
        dispatching: t(
            'Awaiting provider confirmation',
            'Aguardando confirmação do provedor',
        ),
        checkout_open: t('Payment pending', 'Pagamento pendente'),
        paid: t('Verified payment', 'Pagamento verificado'),
        cancelled: t('Checkout expired', 'Checkout expirado'),
        rejected: t('Payment not started', 'Pagamento não iniciado'),
        uncertain: t('Needs audited review', 'Requer revisão auditada'),
    };
    const delivered = order?.fulfillments.some(
        (f) => f.state === 'issued' && f.payment_status === 'clear',
    );
    return (
        <PlatformLayout>
            <Head title={t('Billing purchase', 'Compra do Billing')} />
            <main className="mx-auto w-full max-w-4xl space-y-5 p-6">
                <ExtensionsHeader view="access" links={navigation} />
                <h2 className="text-xl font-semibold">
                    {t(
                        'Billing for this organization',
                        'Billing desta organização',
                    )}
                </h2>
                <p>
                    {t(
                        'Tenant license. Host installation and payment configuration are separate steps.',
                        'Licença da organização. A instalação no servidor e a configuração dos pagamentos são etapas separadas.',
                    )}
                </p>
                <section className="min-w-0">
                    <ReviewQuote quote={quote} destination={tenant} />
                </section>
                {order && (
                    <p role="status">
                        {labels[order.state] ??
                            t('Needs review', 'Requer revisão')}
                        {delivered
                            ? ` · ${t('License available', 'Licença disponível')}`
                            : ''}
                    </p>
                )}
                {failed && (
                    <p role="alert">
                        {t(
                            'Could not confirm. Keep this order and check its status; do not repeat the payment.',
                            'Não foi possível confirmar. Preserve este pedido e consulte o estado; não repita o pagamento.',
                        )}
                    </p>
                )}
                {order?.checkout_delivery_unavailable && (
                    <p>
                        {t(
                            'Compatible delivery is unavailable. The original order is preserved.',
                            'Entrega compatível indisponível. O pedido original foi preservado.',
                        )}
                    </p>
                )}
                {!order && (
                    <Button disabled={busy} onClick={() => void act('start')}>
                        {t('Save this order', 'Salvar este pedido')}
                    </Button>
                )}
                {order?.buyer &&
                    order.state === 'queued' &&
                    !order.checkout_delivery_unavailable && (
                        <Button
                            disabled={busy}
                            onClick={() => void act('checkout')}
                        >
                            {t(
                                'Continue to payment',
                                'Continuar para o pagamento',
                            )}
                        </Button>
                    )}
                {order?.embedded_checkout && (
                    <EmbeddedPayment
                        order={order.id}
                        quote={quote}
                        destination={tenant}
                        refresh={refresh}
                        sessionUrl={url}
                        sessionBody={body}
                    />
                )}
                {order?.checkout_url && (
                    <a href={order.checkout_url} rel="noreferrer">
                        {t('Open original Checkout', 'Abrir Checkout original')}
                    </a>
                )}
                {order && (
                    <Button
                        disabled={busy}
                        variant="outline"
                        onClick={() => void act('status')}
                    >
                        {t('Check status', 'Consultar estado')}
                    </Button>
                )}
                {delivered && (
                    <Button disabled={busy} onClick={() => void act('claim')}>
                        {t(
                            'Receive organization license',
                            'Receber licença da organização',
                        )}
                    </Button>
                )}
                {claimed && (
                    <p role="status">
                        {claimed === 'imported'
                            ? t(
                                  'License received. Assign it to the workspace.',
                                  'Licença recebida. Atribua ao workspace.',
                              )
                            : claimed === 'revoked'
                              ? t('License revoked', 'Licença revogada')
                              : t('License pending', 'Licença pendente')}
                    </p>
                )}
                <p>
                    <Link
                        href={`/tenants/${tenant}/workspaces/${workspace}/extensions/access`}
                    >
                        {t(
                            'Manage extension access',
                            'Gerenciar acesso às extensões',
                        )}
                    </Link>
                </p>
            </main>
        </PlatformLayout>
    );
}
