import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import { Money } from './purchase-ui';
import { discoverActions, type DiscoverProduct } from './offer-actions';

export default function DiscoverActions({
    product,
    canManage,
    operator,
    now,
    busy = false,
    unavailableReason,
    onMutate,
}: {
    product: DiscoverProduct;
    canManage: boolean;
    operator: boolean;
    now: number;
    busy?: boolean;
    unavailableReason?: string;
    onMutate: (operation: 'register' | 'activate') => void;
}) {
    const t = useT();
    const labels = {
        manage: t('Manage', 'Gerenciar'),
        install: t('Install', 'Instalar'),
        activate: t('Activate', 'Ativar'),
        buy: t('Buy', 'Comprar'),
        subscribe: t('Subscribe', 'Assinar'),
        free_trial: t('Free trial', 'Teste gratuito'),
        contact_sales: t('Contact sales', 'Falar com vendas'),
        review_test: t('Review test offer', 'Revisar oferta de teste'),
    };
    const reasons = {
        permission: t(
            'Confirm your identity and management access to review available actions.',
            'Confirme sua identidade e o acesso de gerenciamento para conferir as ações disponíveis.',
        ),
        planned: t(
            'This extension is not available yet.',
            'Esta extensão ainda não está disponível.',
        ),
        rights_or_offer_required:
            unavailableReason ??
            t(
                'No qualified purchase action is available for this offer.',
                'Nenhuma ação de compra qualificada está disponível para esta oferta.',
            ),
        dependency: t(
            'Required dependencies must be available before activation.',
            'As dependências necessárias precisam estar disponíveis antes da ativação.',
        ),
        state_unknown: t(
            'Refresh the verified installation state before continuing.',
            'Atualize o estado verificado da instalação antes de continuar.',
        ),
        package_required: t(
            'The licensed extension requires a supported package installation.',
            'A extensão licenciada exige a instalação de um pacote compatível.',
        ),
        update_plan_required: t(
            'An extension update requires a verified supported plan.',
            'A atualização da extensão exige um plano compatível verificado.',
        ),
        configuration_required: t(
            'Select the authorized workspace or project to manage this extension.',
            'Selecione o workspace ou projeto autorizado para gerenciar esta extensão.',
        ),
    };
    const actions = discoverActions(product, { canManage, operator, now });
    return (
        <div
            className="flex min-w-0 flex-wrap items-start gap-2"
            data-discover-actions
        >
            {actions.map((action, index) => {
                if (action.kind === 'none')
                    return (
                        <p
                            key={index}
                            role="status"
                            className="text-sm text-muted-foreground"
                        >
                            {reasons[action.reason]}
                        </p>
                    );
                if (action.kind === 'install' || action.kind === 'activate')
                    return (
                        <Button
                            key={index}
                            type="button"
                            variant="outline"
                            disabled={busy}
                            className="h-auto min-h-11 whitespace-normal"
                            onClick={() => onMutate(action.operation)}
                        >
                            {labels[action.kind]}
                        </Button>
                    );
                const offers = [
                    ...product.offers,
                    ...(product.external_offer ? [product.external_offer] : []),
                ];
                const offer = action.offer_id
                    ? offers.find(
                          (value) =>
                              (value.id ?? value.offer_id) === action.offer_id,
                      )
                    : undefined;
                const label = (
                    <>
                        {labels[action.kind]}
                        {actions.length > 1 &&
                            offer &&
                            action.kind !== 'contact_sales' && (
                                <>
                                    {' '}
                                    ·{' '}
                                    <Money
                                        amount={offer.amount}
                                        currency={offer.currency}
                                    />
                                </>
                            )}
                    </>
                );
                return (
                    <Button
                        key={`${action.kind}-${action.href}-${index}`}
                        asChild
                        variant={
                            action.kind === 'manage' ? 'outline' : 'default'
                        }
                        className="h-auto min-h-11 max-w-full break-words whitespace-normal"
                    >
                        {action.href.startsWith('/') &&
                        !(
                            action.kind === 'manage' &&
                            product.id === 'official.vertical-crm'
                        ) ? (
                            <Link href={action.href}>{label}</Link>
                        ) : (
                            <a href={action.href}>{label}</a>
                        )}
                    </Button>
                );
            })}
        </div>
    );
}
