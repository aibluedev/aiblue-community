import { Head, Link, usePage } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import PlatformLayout, { useWords } from '@/platform/layout';

type PaymentSetup =
    | 'setup_activate'
    | 'setup_transport_disabled'
    | 'setup_merchant_required'
    | 'setup_price_required'
    | 'setup_checkout_configured';

export default function BillingPayments({
    workspace,
    paymentSetup,
    webhookVerified,
    testMode,
    extensionsUrl,
}: {
    workspace: { id: string; tenant_id: string };
    paymentSetup: PaymentSetup;
    webhookVerified: boolean;
    testMode: boolean;
    extensionsUrl: string | null;
}) {
    const t = useT();
    const words = useWords();
    const { administrationWorkspaceName } = usePage<{
        administrationWorkspaceName: string | null;
    }>().props;
    const base = `/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/billing`;
    const title = t('Payments', 'Pagamentos');
    const accountUrl = base + '?setup=account#payment-setup';
    const setupAction = {
        setup_activate: extensionsUrl && {
            label: t('Open Extensions', 'Abrir Extensões'),
            href: extensionsUrl,
        },
        setup_transport_disabled: null,
        setup_merchant_required: {
            label: t('Connect Stripe', 'Conectar Stripe'),
            href: accountUrl,
        },
        setup_price_required: {
            label: t('Publish a plan', 'Publicar um plano'),
            href: base + '?setup=plan#plan-builder',
        },
        setup_checkout_configured: {
            label: t('Payment settings', 'Configurar pagamentos'),
            href: accountUrl,
        },
    }[paymentSetup];
    const status = {
        setup_activate: t('Billing inactive', 'Billing inativo'),
        setup_transport_disabled: t('Stripe disabled', 'Stripe desabilitada'),
        setup_merchant_required: t(
            'Connect your Stripe account',
            'Conecte sua conta Stripe',
        ),
        setup_price_required: t(
            'Publish a plan to accept payments',
            'Publique um plano para receber pagamentos',
        ),
        setup_checkout_configured: webhookVerified
            ? t(
                  'Payment confirmation verified',
                  'Confirmação de pagamento verificada',
              )
            : t(
                  'Payment confirmation pending',
                  'Confirmação de pagamento pendente',
              ),
    }[paymentSetup];

    return (
        <PlatformLayout>
            <Head title={title} />
            <div className="reading-width space-y-5 pb-6">
                <header className="space-y-2">
                    <Link
                        className="text-sm text-muted-foreground hover:underline"
                        href="/operator"
                    >
                        {words.administration}
                    </Link>
                    <h1 className="page-title">{title}</h1>
                    {administrationWorkspaceName && (
                        <p className="page-description">
                            {administrationWorkspaceName}
                        </p>
                    )}
                </header>
                <section
                    className="surface space-y-3 p-4 sm:p-6"
                    aria-labelledby="payment-status"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        <h2
                            id="payment-status"
                            className="text-base font-semibold"
                        >
                            {status}
                        </h2>
                        {testMode && (
                            <Badge variant="secondary">
                                {t('Test mode', 'Modo de teste')}
                            </Badge>
                        )}
                    </div>
                    {paymentSetup === 'setup_transport_disabled' && (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Billing is active. Payments are paused.',
                                'Billing ativo. O recebimento de pagamentos está pausado.',
                            )}
                        </p>
                    )}
                    {paymentSetup === 'setup_checkout_configured' &&
                        !webhookVerified && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Make a test payment to verify that the installation receives confirmation.',
                                    'Faça um pagamento de teste para verificar se a instalação recebe a confirmação.',
                                )}
                            </p>
                        )}
                    {setupAction && (
                        <Button asChild>
                            <a href={setupAction.href}>{setupAction.label}</a>
                        </Button>
                    )}
                </section>
                <nav
                    className="flex flex-wrap gap-2"
                    aria-label={t('Billing', 'Cobrança')}
                >
                    <Button variant="outline" asChild>
                        <a href={base + '/plan'}>{t('Plan', 'Plano')}</a>
                    </Button>
                    <Button variant="outline" asChild>
                        <a href={base + '/usage'}>{t('Usage', 'Uso')}</a>
                    </Button>
                    <Button variant="outline" asChild>
                        <a href={base + '/history'}>
                            {t('Billing history', 'Histórico de cobrança')}
                        </a>
                    </Button>
                    <Button variant="ghost" asChild>
                        <a href={accountUrl}>
                            {t('Technical details', 'Detalhes técnicos')}
                        </a>
                    </Button>
                </nav>
            </div>
        </PlatformLayout>
    );
}
