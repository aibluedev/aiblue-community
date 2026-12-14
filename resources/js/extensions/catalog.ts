import type { PurchaseAction } from './offer-actions';
import type { PriceReference } from '@/extensions/purchase-ui';

export type Product = {
    id: string;
    name: string;
    category: string;
    description?: string;
    included: boolean;
    planned: boolean;
    official_catalog_listed?: boolean;
    preview?: boolean;
    external_offer?: {
        offer_id?: string;
        product_id?: string;
        expires_at?: number;
        purchase_action?: PurchaseAction | null;
        url: string;
        mode: 'sandbox' | 'live';
        amount: number;
        currency: string;
        price_reference?: PriceReference;
        months: number | null;
    };
    sandbox_offer_links?: string[];
    price_revision_required?: boolean;
    preview_price?: {
        amount: number;
        currency: string;
        price_reference?: PriceReference;
        months: number | null;
    } | null;
    requires_core: boolean;
    dependencies_satisfied?: boolean;
    nameKey?: string;
    counsel_coverage?: {
        purchased_at: number;
        support_until: number;
        updates_until: number;
        support_active: boolean;
        updates_active: boolean;
    } | null;
    counsel_coverage_unavailable?: boolean;
    right?: {
        expires_at: number | null;
        installation_id: string;
        versions: string[];
    } | null;
    code_available: boolean;
    version: string | null;
    installed_version?: string | null;
    catalog_version?: string | null;
    registered: boolean;
    active: boolean;
    revision: string | null;
    entitled: boolean | null;
    entitlement_status: string | null;
    configuration?: string | null;
    provider?: string;
    project_entitlement?: 'active' | 'required' | null;
    connection_status?: string | null;
    configuration_available?: boolean;
    activation_known?: boolean;
    purchases?: {
        order_id: string;
        installation_id: string;
        state: string;
        payment_recorded: boolean;
    }[];
    offers: {
        mode?: 'sandbox' | 'live';
        expires_at?: number;
        purchase_action?: PurchaseAction | null;
        id: string;
        product_id: string;
        seller?: string;
        amount: number;
        currency: string;
        price_reference?: PriceReference;
        months: number | null;
        renewal: string;
        checkout_url: string;
    }[];
};

export function selectProducts(
    products: Product[],
    query: string,
    category: string,
    owned: boolean,
    localizedName: (product: Product) => string = (p) => p.name,
) {
    const term = query.trim().toLocaleLowerCase();
    return products.filter(
        (p) =>
            (!owned ||
                p.included ||
                p.registered ||
                p.entitled === true ||
                p.project_entitlement === 'active' ||
                p.purchases?.some((o) => o.payment_recorded)) &&
            (!category || p.category === category) &&
            `${localizedName(p)} ${p.name} ${p.id}`
                .toLocaleLowerCase()
                .includes(term),
    );
}

/** Coarse authorized catalog state only; never render a credential or arbitrary provider error. */
export function connectorConnectionLabel(status?: string | null): string {
    if (status === 'restricted') return 'extensions.connection_restricted';
    if (status === 'connected' || status === 'active')
        return 'extensions.connection_connected';
    if (
        [
            'uncertain',
            'refresh_uncertain',
            'expired',
            'authorization_pending',
            'authorization_required',
            'reauthorization_required',
        ].includes(status ?? '')
    )
        return 'extensions.connection_review';
    if (status === 'disconnected' || status === 'not_connected')
        return 'extensions.connection_not_connected';
    return 'extensions.connection_unknown';
}

export function productAction(product: Product): string {
    if (product.planned) return 'extensions.planned';
    if (!product.code_available) return 'extensions.update_required';
    if (product.included) return 'extensions.configure';
    if (product.entitled !== true) return 'extensions.right_required';
    if (!product.registered) return 'extensions.register';
    return product.active ? 'extensions.deactivate' : 'extensions.activate';
}

export function canOpenConfiguration(
    product: Product,
): product is Product & { configuration: string } {
    return (
        typeof product.configuration === 'string' &&
        product.configuration !== '' &&
        product.code_available &&
        !product.planned &&
        (product.included ||
            (product.configuration_available !== undefined
                ? product.configuration_available === true
                : product.active && product.entitled === true))
    );
}
