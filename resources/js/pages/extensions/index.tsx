import { Head, Link, router } from '@inertiajs/react';
import {
    AudioLines,
    Cloud,
    CloudUpload,
    Package,
    ReceiptText,
    Search,
    Shield,
    ShieldCheck,
    X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import PlatformLayout from '@/platform/layout';
import ExtensionsHeader from '@/extensions/header';
import {
    extensionNavigation,
    type ExtensionsView,
} from '@/extensions/navigation';
import { useT } from '@/platform/i18n';
import {
    selectProducts,
    connectorConnectionLabel,
    canOpenConfiguration,
    type Product,
} from '@/extensions/catalog';
import { Button } from '@/components/ui/button';
import { api } from '@/ai/api';
import {
    CapacityLine,
    ReferencePrice,
    Money,
    OfferCard,
    type Capacity,
} from '@/extensions/purchase-ui';
import ProviderMark from '@/connectors/provider-mark';
import DiscoverActions from '@/extensions/discover-actions';
import { nextOfferExpiry } from '@/extensions/offer-actions';
import HostedSelection, {
    type HostedSelectionState,
} from '@/extensions/hosted-selection';

const productIcons = {
    'core.basic': Shield,
    'core.plus': ShieldCheck,
    'hosted.standard': Cloud,
    'hosted.pro': CloudUpload,
    'official.billing': ReceiptText,
    'official.meeting-intelligence': AudioLines,
};

function ProductMark({ id, provider }: { id: string; provider?: string }) {
    if (provider) {
        return <ProviderMark provider={provider} />;
    }

    const Icon = productIcons[id as keyof typeof productIcons] ?? Package;
    return (
        <span
            aria-hidden="true"
            className="flex size-12 shrink-0 items-center justify-center"
        >
            <Icon className="size-6 text-brand" />
        </span>
    );
}

function ExtensionTerms({ product }: { product: Product }) {
    const t = useT();
    const offer =
        product.external_offer ??
        (product.offers.length === 1 ? product.offers[0] : null);
    const preview =
        !offer && product.offers.length === 0 ? product.preview_price : null;
    const price = offer ?? preview;
    const perpetual =
        preview !== null &&
        price?.months === null &&
        ['official.skills', 'official.connector.google_calendar'].includes(
            product.id,
        );
    const conditions = {
        'official.connector.google_calendar': t(
            'Requires an extension license, an authorized project and Google account consent. Reads selected calendars. No Core required.',
            'Requer licença da extensão, projeto autorizado e consentimento da conta Google. Permite leitura de agendas selecionadas. Funciona sem Core.',
        ),
        'official.meeting-intelligence': t(
            'Annual license per installation. Transcript import requires an authorized project and permission to access the Google Meet transcript. The import does not require Core.',
            'Licença anual por instalação. A importação exige um projeto autorizado e permissão para acessar a transcrição do Google Meet. A importação funciona sem Core.',
        ),
        'official.billing': t(
            'No Core required. Connect your own Stripe account only when you are ready to sell.',
            'Funciona sem Core. Conecte sua própria conta Stripe quando estiver pronto para vender.',
        ),
    };
    const condition = conditions[product.id as keyof typeof conditions];
    if (!price && !condition) return null;

    return (
        <div className="space-y-1 text-sm">
            {price && (
                <p className="font-semibold tabular-nums">
                    <Money amount={price.amount} currency={price.currency} />
                    {' · '}
                    {price.months === null
                        ? perpetual
                            ? t(
                                  'One-time payment · No expiry for this version',
                                  'Pagamento único · Sem vencimento para esta versão',
                              )
                            : t('One-time payment', 'Pagamento único')
                        : price.months === 12
                          ? t('per year', 'por ano')
                          : t('{months} months', '{months} meses', {
                                months: price.months,
                            })}
                    {preview && (
                        <span className="font-normal text-muted-foreground">
                            {' · '}
                            {t('Unpublished price', 'Preço não publicado')}
                        </span>
                    )}
                </p>
            )}
            <ReferencePrice reference={offer?.price_reference} />
            {condition && <p className="text-muted-foreground">{condition}</p>}
        </div>
    );
}

type Center = {
    view?: ExtensionsView;
    catalogIssue?:
        | 'confirm_identity'
        | 'project_access'
        | 'verify_installation'
        | 'catalog_unavailable'
        | null;
    products: Product[];
    planPreviews?: {
        id: string;
        name: string;
        domain: string;
        capacity: Capacity;
        monthly_credits?: number;
        period_months: number;
        inference: string;
        currency: string;
        amount?: number;
        draft_amount?: number;
        proposed_minimum_amount?: number;
    }[];
    moduleClaim?: string | null;
    billingClaim?: string | null;
    coreClaim?: string | null;
    coreRightsUrl?: string | null;
    canManage: boolean;
    operator: boolean;
    centralPurchasingAvailable: boolean;
    commerceEnrollmentUrl?: string | null;
    billingOrderClaimBase?: string | null;
    manualGrantsUrl?: string | null;
    beneficiaryGrantsUrl?: string | null;
    hostedPro?: HostedSelectionState | null;
    scope: {
        tenant_id: string;
        workspace_id: string;
        project_id: string;
    } | null;
};

export default function Extensions({
    extensionCenter: center,
}: {
    extensionCenter: Center;
}) {
    const t = useT();
    const [offerNow, setOfferNow] = useState(() =>
        Math.floor(Date.now() / 1000),
    );
    useEffect(() => {
        const expiry = nextOfferExpiry(center.products, offerNow);
        if (expiry === null) return;
        const timer = window.setTimeout(
            () => setOfferNow(Math.floor(Date.now() / 1000)),
            Math.max(1, Math.min(2147483647, (expiry - offerNow) * 1000 + 25)),
        );
        return () => window.clearTimeout(timer);
    }, [center.products, offerNow]);
    const utcDate = (timestamp: number) =>
        new Date(timestamp * 1000).toISOString().slice(0, 10) + ' UTC';
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('');
    const view = center.view ?? 'discover';
    const owned = view === 'owned';
    const navigation = extensionNavigation('/extensions', center.scope);
    const [detail, setDetail] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    const [proof, setProof] = useState('');
    const [proofProduct, setProofProduct] = useState('');
    const [proofVersion, setProofVersion] = useState('');
    const [imported, setImported] = useState(false);
    const [revocation, setRevocation] = useState(false);
    const [enrollment, setEnrollment] = useState<
        'connecting' | 'pending' | 'verified' | 'unavailable' | null
    >(null);
    const [pairingUrl, setPairingUrl] = useState<string | null>(null);
    const [billingOrder, setBillingOrder] = useState('');
    const billingOrderClaimBase = center.billingOrderClaimBase;
    const enrollmentUrl = center.commerceEnrollmentUrl;
    const [delivery, setDelivery] = useState<
        'checking' | 'pending' | 'available' | 'unavailable' | null
    >(null);
    const attemptedClaim = useRef<string | null>(null);
    const claim = center.coreClaim ?? center.billingClaim ?? center.moduleClaim;
    useEffect(() => {
        if (!claim || attemptedClaim.current === claim) return;
        attemptedClaim.current = claim;
        void api<{ imported: boolean }>(claim, {})
            .then(({ imported }) => {
                setDelivery(imported ? 'available' : 'pending');
                if (imported) router.reload({ only: ['extensionCenter'] });
            })
            .catch(() => setDelivery('unavailable'));
    }, [claim]);
    const deliveryText = {
        checking: t(
            'Checking license delivery…',
            'Verificando a entrega da licença…',
        ),
        pending: t(
            'License delivery is pending. Reload to check again.',
            'A entrega da licença está pendente. Recarregue a página para consultar.',
        ),
        available: center.coreClaim
            ? t('Core license available', 'Licença do Core disponível')
            : center.moduleClaim
              ? t(
                    'Extension license available',
                    'Licença da extensão disponível',
                )
              : t('Billing license available', 'Licença do Billing disponível'),
        unavailable: t(
            'License delivery is unavailable. Check this order or contact support.',
            'A entrega da licença está indisponível. Consulte o pedido ou fale com o suporte.',
        ),
    };
    const availabilityReasons = {
        confirm_identity: t(
            'Confirm your password to check purchase availability.',
            'Confirme sua senha para consultar as ofertas.',
        ),
        project_access: t(
            'A project manager can review purchases here.',
            'Um gestor do projeto pode revisar as compras aqui.',
        ),
        verify_installation: t(
            'Verify this installation with the official store.',
            'Verifique esta instalação na loja oficial.',
        ),
        catalog_unavailable: t(
            'The official catalog could not be verified. Check the store connection.',
            'Não foi possível verificar o catálogo oficial. Confira a conexão com a loja.',
        ),
    };
    const unavailableReason = center.catalogIssue
        ? availabilityReasons[center.catalogIssue]
        : t(
              'The store returned no eligible offer for this installation.',
              'A loja não retornou uma oferta compatível com esta instalação.',
          );
    const visibleProducts = selectProducts(
        center.products,
        query,
        category,
        owned,
        (p) => (p.nameKey ? t(p.nameKey) : p.name),
    );
    const mutate = (p: Product, action: string) => {
        setBusy(true);
        setError(false);
        api(`/operator/modules/${encodeURIComponent(p.id)}`, {
            action,
            revision: p.revision,
            ...center.scope,
        })
            .then(() => router.reload({ only: ['extensionCenter'] }))
            .catch(() => setError(true))
            .finally(() => setBusy(false));
    };
    const connectCommerce = (url: string) => {
        setEnrollment('connecting');
        void api<
            { status: 'pending'; pairing_url?: string } | { status: 'verified' }
        >(url, {})
            .then((result) => {
                const { status } = result;
                setPairingUrl(
                    status === 'pending' ? (result.pairing_url ?? null) : null,
                );
                setEnrollment(status);
                if (status === 'verified')
                    router.reload({ only: ['extensionCenter'] });
            })
            .catch(() => setEnrollment('unavailable'));
    };
    if (view === 'access') {
        return (
            <PlatformLayout>
                <Head title={t('extensions.title')} />
                <section className="mx-auto w-full max-w-6xl space-y-5 p-4 sm:p-7">
                    <ExtensionsHeader view={view} links={navigation} />
                    <section
                        className="surface space-y-4 rounded-xl border p-5"
                        aria-labelledby="extension-access-heading"
                    >
                        <h2
                            id="extension-access-heading"
                            className="text-lg font-semibold"
                        >
                            {t('Licenses and access', 'Licenças e acesso')}
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Choose a workspace to review its licenses and authorized project access. License access is separate from installation management.',
                                'Escolha um workspace para consultar suas licenças e o acesso autorizado aos projetos. O acesso por licença é separado da administração da instalação.',
                            )}
                        </p>
                        <Button asChild variant="outline">
                            <Link
                                href={
                                    center.scope
                                        ? navigation.access
                                        : '/operator'
                                }
                            >
                                {center.scope
                                    ? t(
                                          'Manage workspace access',
                                          'Gerenciar acesso do workspace',
                                      )
                                    : t(
                                          'Select a workspace',
                                          'Selecionar um workspace',
                                      )}
                            </Link>
                        </Button>
                    </section>
                </section>
            </PlatformLayout>
        );
    }
    return (
        <PlatformLayout>
            <Head title={t('extensions.title')} />
            <section className="mx-auto w-full max-w-6xl space-y-5 p-4 sm:p-7">
                <ExtensionsHeader view={view} links={navigation} />
                <p className="text-sm text-muted-foreground">
                    {owned
                        ? t(
                              'Included extensions, registered modules and existing rights. Code availability alone does not mean an extension is installed.',
                              'Extensões incluídas, módulos registrados e direitos existentes. A disponibilidade de código, por si só, não significa que uma extensão esteja instalada.',
                          )
                        : t(
                              'Discover extensions. Availability, installation, licenses and connection are separate states.',
                              'Descubra extensões. Disponibilidade, instalação, licenças e conexão são estados separados.',
                          )}
                </p>
                {!owned && enrollmentUrl && (
                    <div className="surface flex flex-wrap items-center gap-3 rounded-xl p-3 text-sm">
                        <Button
                            variant="outline"
                            disabled={
                                enrollment === 'connecting' ||
                                enrollment === 'verified'
                            }
                            onClick={() => connectCommerce(enrollmentUrl)}
                        >
                            {enrollment === 'pending'
                                ? t(
                                      'Check store registration',
                                      'Consultar cadastro na loja',
                                  )
                                : t(
                                      'Connect to the official store',
                                      'Conectar à loja oficial',
                                  )}
                        </Button>
                        {enrollment === 'pending' && pairingUrl && (
                            <Button asChild>
                                <a
                                    href={pairingUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {t(
                                        'Verify in the official store',
                                        'Verificar na loja oficial',
                                    )}
                                </a>
                            </Button>
                        )}
                        <p role="status">
                            {enrollment === 'connecting' &&
                                t('Connecting…', 'Conectando…')}
                            {enrollment === 'pending' &&
                                (pairingUrl
                                    ? t(
                                          'Finish verification in the official store, then check the registration here.',
                                          'Conclua a verificação na loja oficial e depois consulte o cadastro aqui.',
                                      )
                                    : t(
                                          'The store is verifying this installation.',
                                          'A loja está verificando esta instalação.',
                                      ))}
                            {enrollment === 'verified' &&
                                t(
                                    'Installation linked to the official store.',
                                    'Instalação vinculada à loja oficial.',
                                )}
                            {enrollment === 'unavailable' &&
                                t(
                                    'The official store is unavailable. Try again.',
                                    'A loja oficial está indisponível. Tente novamente.',
                                )}
                        </p>
                    </div>
                )}
                {claim && (
                    <div className="surface flex flex-wrap items-center gap-3 p-3 text-sm">
                        <p role="status">
                            {deliveryText[delivery ?? 'checking']}
                        </p>
                        {delivery === 'available' && center.coreRightsUrl && (
                            <Button variant="outline" asChild>
                                <Link href={center.coreRightsUrl}>
                                    {t(
                                        'Open Core rights',
                                        'Abrir direitos do Core',
                                    )}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
                {center.manualGrantsUrl && (
                    <Button variant="outline" asChild>
                        <Link href="/official-store/administration/core-premium-requests">
                            {t(
                                'Core Premium requests',
                                'Solicitações de Core Premium',
                            )}
                        </Link>
                    </Button>
                )}
                {center.manualGrantsUrl && (
                    <Button variant="outline" asChild>
                        <Link href={center.manualGrantsUrl}>
                            {t('Grant license', 'Conceder licença')}
                        </Link>
                    </Button>
                )}
                {center.beneficiaryGrantsUrl && (
                    <Button variant="outline" asChild>
                        <Link href={center.beneficiaryGrantsUrl}>
                            {t(
                                'My license grants',
                                'Minhas licenças concedidas',
                            )}
                        </Link>
                    </Button>
                )}
                {!owned && center.planPreviews && (
                    <details open className="surface p-4">
                        <summary className="cursor-pointer font-medium">
                            {t(
                                'Official aiBlue Core licenses',
                                'Licenças oficiais do aiBlue Core',
                            )}
                        </summary>
                        <p className="mt-2 text-sm text-muted-foreground">
                            {t(
                                "Official aiBlue product offers are separate from your workspace's customer plans and credits.",
                                'As ofertas oficiais da aiBlue são separadas dos planos e créditos dos clientes do seu workspace.',
                            )}
                        </p>
                        <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            {center.planPreviews.map((plan) => {
                                const product = center.products.find(
                                    (item) => item.id === plan.id,
                                );
                                const centralOffer = center.operator
                                    ? product?.external_offer
                                    : undefined;
                                const singleOffer =
                                    centralOffer ??
                                    (product?.offers.length === 1
                                        ? product.offers[0]
                                        : undefined);
                                const amount =
                                    singleOffer?.amount ??
                                    plan.amount ??
                                    plan.draft_amount ??
                                    plan.proposed_minimum_amount;
                                return (
                                    <OfferCard
                                        key={plan.id}
                                        name={plan.name}
                                        mark={<ProductMark id={plan.id} />}
                                        action={
                                            product ? (
                                                <DiscoverActions
                                                    product={product}
                                                    canManage={center.canManage}
                                                    operator={center.operator}
                                                    now={offerNow}
                                                    busy={busy}
                                                    unavailableReason={
                                                        unavailableReason
                                                    }
                                                    onMutate={(operation) =>
                                                        mutate(
                                                            product,
                                                            operation,
                                                        )
                                                    }
                                                />
                                            ) : (
                                                <p className="text-sm text-muted-foreground">
                                                    {unavailableReason}
                                                </p>
                                            )
                                        }
                                        badge={
                                            singleOffer
                                                ? t(
                                                      'Annual offer',
                                                      'Oferta anual',
                                                  )
                                                : plan.proposed_minimum_amount !==
                                                    undefined
                                                  ? t(
                                                        'Proposed minimum',
                                                        'Preço mínimo proposto',
                                                    )
                                                  : plan.draft_amount !==
                                                      undefined
                                                    ? t(
                                                          'Draft price',
                                                          'Preço em rascunho',
                                                      )
                                                    : t('Preview', 'Prévia')
                                        }
                                        price={
                                            amount !== undefined && (
                                                <>
                                                    <Money
                                                        amount={amount}
                                                        currency={
                                                            singleOffer?.currency ??
                                                            plan.currency
                                                        }
                                                    />{' '}
                                                    <span className="text-sm font-normal text-muted-foreground">
                                                        {plan.period_months ===
                                                        12
                                                            ? t(
                                                                  'per year',
                                                                  'por ano',
                                                              )
                                                            : t(
                                                                  'per month',
                                                                  'por mês',
                                                              )}
                                                    </span>
                                                </>
                                            )
                                        }
                                    >
                                        <CapacityLine
                                            capacity={plan.capacity}
                                        />
                                        <p>
                                            {plan.inference ===
                                            'operator_credentials'
                                                ? t(
                                                      'Operator-owned provider credentials',
                                                      'Credenciais de provedores do operador',
                                                  )
                                                : t(
                                                      'aiBlue-funded inference',
                                                      'Inferência financiada pela aiBlue',
                                                  )}
                                        </p>
                                        {plan.monthly_credits !== undefined && (
                                            <p>
                                                {plan.monthly_credits}{' '}
                                                {t(
                                                    'monthly credits proposed',
                                                    'créditos mensais propostos',
                                                )}
                                            </p>
                                        )}
                                    </OfferCard>
                                );
                            })}
                        </div>
                    </details>
                )}
                {center.hostedPro && (
                    <HostedSelection
                        state={center.hostedPro}
                        products={center.products}
                    />
                )}
                <div className="flex flex-wrap gap-3">
                    <div className="relative min-w-0 flex-1">
                        <Search
                            className="absolute start-3 top-3 size-4"
                            aria-hidden="true"
                        />
                        <input
                            className="min-h-11 w-full rounded-lg border bg-background py-2 ps-9 pe-12"
                            aria-label={t('extensions.search')}
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                        />
                        {query && (
                            <button
                                className="absolute end-0 top-0 inline-flex min-h-11 min-w-11 items-center justify-center rounded focus-visible:ring-2"
                                aria-label={t('extensions.clear')}
                                onClick={() => setQuery('')}
                            >
                                <X className="size-4" />
                            </button>
                        )}
                    </div>
                    <select
                        className="min-h-11 rounded-lg border bg-background p-2"
                        aria-label={t('extensions.category')}
                        value={category}
                        onChange={(e) => setCategory(e.target.value)}
                    >
                        <option value="">{t('extensions.all')}</option>
                        {[
                            'connector',
                            'skill',
                            'vertical',
                            'administration',
                            'learning',
                            'core',
                        ].map((c) => (
                            <option key={c} value={c}>
                                {c === 'learning'
                                    ? t('Learning', 'Aprendizagem')
                                    : t(`extensions.category_${c}`)}
                            </option>
                        ))}
                    </select>
                </div>
                {error && <p role="alert">{t('extensions.change_failed')}</p>}
                {center.operator && !center.canManage && (
                    <Link className="underline" href="/user/confirm-password">
                        {t('extensions.recent_auth')}
                    </Link>
                )}
                {!claim && billingOrderClaimBase && (
                    <details className="surface rounded-xl border p-4">
                        <summary className="cursor-pointer focus-visible:ring-2">
                            {t(
                                'Receive Billing license',
                                'Receber licença de Billing',
                            )}
                        </summary>
                        <form
                            className="mt-4 space-y-3"
                            onSubmit={(event) => {
                                event.preventDefault();
                                setDelivery('checking');
                                void api<{ imported: boolean }>(
                                    billingOrderClaimBase +
                                        encodeURIComponent(
                                            billingOrder.trim().toLowerCase(),
                                        ),
                                    {},
                                )
                                    .then(({ imported }) => {
                                        setDelivery(
                                            imported ? 'available' : 'pending',
                                        );
                                        if (imported)
                                            router.reload({
                                                only: ['extensionCenter'],
                                            });
                                    })
                                    .catch(() => setDelivery('unavailable'));
                            }}
                        >
                            <label className="block">
                                {t(
                                    'Official store order ID',
                                    'ID do pedido da loja oficial',
                                )}
                                <input
                                    className="mt-1 block w-full rounded-md border bg-background p-2"
                                    autoComplete="off"
                                    spellCheck={false}
                                    value={billingOrder}
                                    onChange={(event) =>
                                        setBillingOrder(event.target.value)
                                    }
                                    maxLength={36}
                                    pattern="[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}"
                                    required
                                />
                            </label>
                            <Button disabled={delivery === 'checking'}>
                                {t('Check order', 'Consultar pedido')}
                            </Button>
                            {delivery && (
                                <p role="status">
                                    {delivery === 'pending'
                                        ? t(
                                              'License delivery is pending. Check the order again.',
                                              'A entrega da licença está pendente. Consulte o pedido novamente.',
                                          )
                                        : deliveryText[delivery]}
                                </p>
                            )}
                        </form>
                    </details>
                )}
                {owned && center.canManage && center.scope && (
                    <details className="surface rounded-xl border p-4">
                        <summary className="cursor-pointer focus-visible:ring-2">
                            {t('extensions.import_right')}
                        </summary>
                        <form
                            className="mt-4 space-y-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                setBusy(true);
                                setError(false);
                                setImported(false);
                                const s = center.scope!;
                                api(
                                    `/tenants/${s.tenant_id}/workspaces/${s.workspace_id}/projects/${s.project_id}/extensions/rights`,
                                    {
                                        envelope: proof,
                                        product: proofProduct,
                                        version: proofVersion,
                                        revocation,
                                    },
                                )
                                    .then(() => {
                                        setImported(true);
                                        setProof('');
                                        router.reload({
                                            only: ['extensionCenter'],
                                        });
                                    })
                                    .catch(() => setError(true))
                                    .finally(() => setBusy(false));
                            }}
                        >
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={revocation}
                                    onChange={(event) =>
                                        setRevocation(event.target.checked)
                                    }
                                />
                                {t(
                                    'Apply a signed revocation',
                                    'Aplicar uma revogação assinada',
                                )}
                            </label>
                            <p className="text-sm text-muted-foreground">
                                {t('extensions.import_scope')}
                            </p>
                            <label className="block">
                                {t('extensions.product_id')}
                                <input
                                    required
                                    className="block w-full rounded border bg-background p-2"
                                    value={proofProduct}
                                    onChange={(e) =>
                                        setProofProduct(e.target.value)
                                    }
                                />
                            </label>
                            <label className="block">
                                {t('extensions.code_version')}
                                <input
                                    required
                                    className="block w-full rounded border bg-background p-2"
                                    value={proofVersion}
                                    onChange={(e) =>
                                        setProofVersion(e.target.value)
                                    }
                                />
                            </label>
                            <label className="block">
                                {t('extensions.signed_json')}
                                <input
                                    required
                                    type="file"
                                    accept="application/json,.json"
                                    className="block max-w-full"
                                    onChange={async (e) => {
                                        const file = e.target.files?.[0];
                                        setImported(false);
                                        setProof('');
                                        if (!file || file.size > 65536) {
                                            setError(true);
                                            return;
                                        }
                                        try {
                                            setProof(await file.text());
                                        } catch {
                                            setError(true);
                                        }
                                    }}
                                />
                            </label>
                            <Button disabled={busy || !proof}>
                                {t('extensions.import_right')}
                            </Button>
                        </form>
                    </details>
                )}
                {imported && <p role="status">{t('extensions.imported')}</p>}
                <div className="grid min-w-0 gap-4 md:grid-cols-2">
                    {visibleProducts.map((p) => (
                        <article
                            key={p.id}
                            id={`extension-${p.id}`}
                            className="surface min-w-0 space-y-3 rounded-xl border p-5"
                        >
                            <div className="flex items-center gap-3">
                                <ProductMark id={p.id} provider={p.provider} />
                                <h2 className="font-semibold break-words">
                                    {p.nameKey ? t(p.nameKey) : p.name}
                                </h2>
                            </div>
                            <p className="text-sm">
                                {t(
                                    p.included
                                        ? 'extensions.included'
                                        : 'extensions.commercial',
                                )}{' '}
                                ·{' '}
                                {p.category === 'learning'
                                    ? t('Learning', 'Aprendizagem')
                                    : t(`extensions.category_${p.category}`)}
                            </p>
                            {p.entitled === true && p.code_available && (
                                <p className="text-sm font-medium">
                                    {p.active
                                        ? t(
                                              'Licensed and active',
                                              'Licença válida e extensão ativa',
                                          )
                                        : t(
                                              'Already licensed',
                                              'Licença já concedida',
                                          )}
                                </p>
                            )}
                            {p.entitled === true && !p.code_available && (
                                <p className="text-sm font-medium">
                                    {t('License valid', 'Licença válida')}
                                    {' · '}
                                    {t('extensions.update_required')}
                                </p>
                            )}
                            <ExtensionTerms product={p} />
                            {p.official_catalog_listed &&
                                !p.external_offer &&
                                !p.offers.length &&
                                !p.sandbox_offer_links?.length && (
                                    <p className="text-sm">
                                        {t(
                                            'The store returned no eligible offer for this installation.',
                                            'A loja não retornou uma oferta compatível com esta instalação.',
                                        )}
                                    </p>
                                )}
                            {p.requires_core && (
                                <p className="text-sm">
                                    {t('extensions.core_required')}
                                </p>
                            )}
                            <button
                                className="inline-flex min-h-11 items-center text-sm underline focus-visible:ring-2"
                                aria-expanded={detail === p.id}
                                onClick={() =>
                                    setDetail(detail === p.id ? null : p.id)
                                }
                            >
                                {t('extensions.details')}
                            </button>
                            {detail === p.id && (
                                <div className="space-y-2 text-sm">
                                    {p.description && <p>{t(p.description)}</p>}
                                    <p>
                                        {t(
                                            p.code_available
                                                ? 'extensions.code_available'
                                                : 'extensions.update_required',
                                        )}
                                    </p>
                                    <dl className="space-y-1 break-words">
                                        <div>
                                            <dt className="inline font-medium">
                                                {t(
                                                    'Registered version',
                                                    'Versão registrada',
                                                )}
                                                :{' '}
                                            </dt>
                                            <dd className="inline">
                                                {!p.activation_known
                                                    ? t(
                                                          'Not checked',
                                                          'Não verificada',
                                                      )
                                                    : (p.installed_version ??
                                                      t(
                                                          'Not registered',
                                                          'Não registrada',
                                                      ))}
                                            </dd>
                                        </div>
                                        {p.version && (
                                            <div>
                                                <dt className="inline font-medium">
                                                    {t(
                                                        'Code version',
                                                        'Versão do código',
                                                    )}
                                                    :{' '}
                                                </dt>
                                                <dd className="inline">
                                                    {p.version}
                                                </dd>
                                            </div>
                                        )}
                                        {p.catalog_version && (
                                            <div>
                                                <dt className="inline font-medium">
                                                    {t(
                                                        'Catalog reference version',
                                                        'Versão de referência do catálogo',
                                                    )}
                                                    :{' '}
                                                </dt>
                                                <dd className="inline">
                                                    {p.catalog_version}
                                                </dd>
                                            </div>
                                        )}
                                    </dl>
                                    <p>
                                        {t(
                                            !p.activation_known
                                                ? 'extensions.administration_restricted'
                                                : p.active
                                                  ? 'extensions.active'
                                                  : 'extensions.inactive',
                                        )}
                                    </p>
                                    <p>
                                        {t(
                                            p.entitled === true
                                                ? 'extensions.right_valid'
                                                : 'extensions.right_scope',
                                        )}
                                    </p>
                                    <p>{t('extensions.connection_separate')}</p>
                                    {p.project_entitlement && (
                                        <p>
                                            {t(
                                                p.project_entitlement ===
                                                    'active'
                                                    ? 'extensions.project_authorized'
                                                    : 'extensions.project_right_required',
                                            )}
                                        </p>
                                    )}
                                    {p.provider && (
                                        <p>
                                            {t(
                                                connectorConnectionLabel(
                                                    p.connection_status,
                                                ),
                                            )}
                                        </p>
                                    )}
                                    {p.purchases?.map((o) => (
                                        <Link
                                            className="block underline"
                                            key={o.order_id}
                                            href={`/official-store/orders/${o.order_id}`}
                                        >
                                            {t(
                                                o.payment_recorded
                                                    ? 'extensions.purchase_paid'
                                                    : 'extensions.purchase_pending',
                                            )}
                                        </Link>
                                    ))}
                                    {p.right && (
                                        <div className="space-y-1 break-all">
                                            <p>
                                                {t('extensions.installation')}:{' '}
                                                {p.right.installation_id}
                                            </p>
                                            {p.id === 'official.ai-counsel' &&
                                            p.right.expires_at === null ? (
                                                <p>
                                                    {t(
                                                        'Lifetime license',
                                                        'Licença vitalícia',
                                                    )}
                                                </p>
                                            ) : (
                                                <p>
                                                    {t('extensions.expires')}:{' '}
                                                    {p.right.expires_at === null
                                                        ? t(
                                                              'No expiration',
                                                              'Sem vencimento',
                                                          )
                                                        : new Date(
                                                              p.right
                                                                  .expires_at *
                                                                  1000,
                                                          ).toLocaleString()}
                                                </p>
                                            )}
                                            <p>
                                                {t('extensions.code_version')}:{' '}
                                                {p.right.versions.join(', ')}
                                            </p>
                                        </div>
                                    )}
                                    {p.counsel_coverage && (
                                        <div className="space-y-1">
                                            <p>
                                                {t(
                                                    'Support until',
                                                    'Suporte até',
                                                )}{' '}
                                                {utcDate(
                                                    p.counsel_coverage
                                                        .support_until,
                                                )}
                                            </p>
                                            <p>
                                                {t(
                                                    'Updates eligible until',
                                                    'Elegibilidade a atualizações até',
                                                )}{' '}
                                                {utcDate(
                                                    p.counsel_coverage
                                                        .updates_until,
                                                )}
                                            </p>
                                            {!p.counsel_coverage
                                                .support_active &&
                                                !p.counsel_coverage
                                                    .updates_active && (
                                                    <p>
                                                        {t(
                                                            'Support & updates expired',
                                                            'Suporte e atualizações expirados',
                                                        )}
                                                    </p>
                                                )}
                                            <p>
                                                {t(
                                                    'Optional renewal: USD 49 for six months.',
                                                    'Renovação opcional: US$ 49 por seis meses.',
                                                )}
                                            </p>
                                            <p>
                                                {t(
                                                    'Check compatible packages and renewal availability through the official channel.',
                                                    'Consulte os pacotes compatíveis e a disponibilidade da renovação no canal oficial.',
                                                )}
                                            </p>
                                        </div>
                                    )}
                                    {p.counsel_coverage_unavailable && (
                                        <p>
                                            {t(
                                                'Maintenance coverage could not be verified.',
                                                'A cobertura de manutenção não pôde ser verificada.',
                                            )}
                                        </p>
                                    )}
                                    {p.preview && (
                                        <p>{t('Preview', 'Prévia')}</p>
                                    )}
                                    {!p.included &&
                                        !p.external_offer &&
                                        !p.offers.length && (
                                            <p>{t('extensions.unpublished')}</p>
                                        )}
                                    {p.offers.map((o) => (
                                        <div key={o.id}>
                                            {p.offers.length > 1 && (
                                                <p>
                                                    <Money
                                                        amount={o.amount}
                                                        currency={o.currency}
                                                    />{' '}
                                                    · {o.months}{' '}
                                                    {t('extensions.months')}
                                                </p>
                                            )}
                                            {o.seller && (
                                                <p>
                                                    {t('Seller', 'Vendedor')}:{' '}
                                                    {o.seller}
                                                </p>
                                            )}
                                            <p>{o.renewal}</p>
                                        </div>
                                    ))}
                                </div>
                            )}
                            <div className="flex flex-wrap gap-2">
                                {p.id === 'official.billing' &&
                                p.active &&
                                !canOpenConfiguration(p) ? (
                                    <Button asChild variant="outline">
                                        <Link href="/operator">
                                            {t(
                                                'Select a workspace',
                                                'Selecione um workspace',
                                            )}
                                        </Link>
                                    </Button>
                                ) : (
                                    <DiscoverActions
                                        product={p}
                                        canManage={center.canManage}
                                        operator={center.operator}
                                        now={offerNow}
                                        busy={busy}
                                        unavailableReason={unavailableReason}
                                        onMutate={(operation) =>
                                            mutate(p, operation)
                                        }
                                    />
                                )}
                                {p.active &&
                                    center.canManage &&
                                    p.entitled === true && (
                                        <details className="w-full text-sm">
                                            <summary className="cursor-pointer text-muted-foreground">
                                                {t(
                                                    'Manage extension',
                                                    'Gerenciar extensão',
                                                )}
                                            </summary>
                                            <Button
                                                disabled={busy}
                                                variant="outline"
                                                onClick={() =>
                                                    mutate(p, 'deactivate')
                                                }
                                            >
                                                {t('extensions.deactivate')}
                                            </Button>
                                        </details>
                                    )}
                            </div>
                        </article>
                    ))}
                </div>
                {!visibleProducts.length && (
                    <div
                        className="surface space-y-3 rounded-xl border p-5"
                        role="status"
                    >
                        <p>{t('extensions.empty')}</p>
                        {(query || category) && (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setQuery('');
                                    setCategory('');
                                }}
                            >
                                {t('Clear filters', 'Limpar filtros')}
                            </Button>
                        )}
                        {owned && !query && !category && (
                            <Button asChild variant="outline">
                                <Link href={navigation.discover!}>
                                    {t(
                                        'Discover extensions',
                                        'Descobrir extensões',
                                    )}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
            </section>
        </PlatformLayout>
    );
}
