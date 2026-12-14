import { canOpenConfiguration, type Product } from './catalog';

export type PurchaseActionKind =
    | 'buy'
    | 'subscribe'
    | 'free_trial'
    | 'contact_sales';
export type ActionSubject = {
    offer_id: string;
    product_id: string;
    amount: number;
    currency: string;
    months: number | null;
    checkout_url: string;
    action: PurchaseActionKind;
    mode: 'sandbox' | 'live';
    expires_at: number;
};
/** Only the existing server authority may supply this read-only admitted projection. */
export type PurchaseAction = {
    schema: 'aiblue.offer-action.v1';
    subject: ActionSubject;
    binding_sha256: string;
    qualification: { state: 'accepted'; receipt_sha256: string };
};
export type PublicOffer = {
    id?: string;
    offer_id?: string;
    product_id?: string;
    amount: number;
    currency: string;
    months: number | null;
    checkout_url?: string;
    url?: string;
    mode?: 'sandbox' | 'live';
    purchase_action?: PurchaseAction | null;
};
export type DiscoverProduct = Omit<Product, 'offers' | 'external_offer'> & {
    installed_version?: string | null;
    offers: PublicOffer[];
    external_offer?: PublicOffer;
};
export type DiscoverAction =
    | {
          kind: 'manage' | 'review_test' | PurchaseActionKind;
          href: string;
          offer_id?: string;
      }
    | { kind: 'install'; operation: 'register' }
    | { kind: 'activate'; operation: 'activate'; revision: string }
    | {
          kind: 'none';
          reason:
              | 'permission'
              | 'planned'
              | 'rights_or_offer_required'
              | 'dependency'
              | 'state_unknown'
              | 'package_required'
              | 'update_plan_required'
              | 'configuration_required';
      };
const digest = (value: unknown): value is string =>
    typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const uuid = (value: unknown): value is string =>
    typeof value === 'string' &&
    /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
const object = (v: unknown): v is Record<string, unknown> =>
    v !== null && typeof v === 'object' && !Array.isArray(v);
const keys = (v: Record<string, unknown>, allowed: string[]) =>
    Object.keys(v).length === allowed.length &&
    Object.keys(v).sort().join('\0') === [...allowed].sort().join('\0');
const coreSubscriptionProducts = new Set(['core.basic', 'core.plus']);
export function safeActionUrl(
    value: unknown,
    mode: 'sandbox' | 'live',
): value is string {
    if (
        typeof value !== 'string' ||
        value.length > 2048 ||
        !/^[\x21-\x7e]+$/.test(value) ||
        value.includes('\\') ||
        /%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i.test(value)
    )
        return false;
    if (value.startsWith('/') && !value.startsWith('//')) return true;
    try {
        const url = new URL(value);
        return (
            !url.username &&
            !url.password &&
            (url.protocol === 'https:' ||
                (mode === 'sandbox' &&
                    url.protocol === 'http:' &&
                    ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname)))
        );
    } catch {
        return false;
    }
}
/** Defensive UI check, NOT a cryptographic verifier or order/entitlement authorization. */
export function admittedPurchaseAction(
    offer: PublicOffer,
    product: string,
    at: number,
): PurchaseAction | null {
    const r: unknown = offer.purchase_action;
    if (
        !object(r) ||
        !keys(r, ['schema', 'subject', 'binding_sha256', 'qualification']) ||
        r.schema !== 'aiblue.offer-action.v1' ||
        !digest(r.binding_sha256) ||
        !object(r.subject) ||
        !object(r.qualification)
    )
        return null;
    const s = r.subject,
        q = r.qualification;
    if (
        !keys(s, [
            'offer_id',
            'product_id',
            'amount',
            'currency',
            'months',
            'checkout_url',
            'action',
            'mode',
            'expires_at',
        ]) ||
        !keys(q, ['state', 'receipt_sha256']) ||
        q.state !== 'accepted' ||
        !digest(q.receipt_sha256) ||
        !['buy', 'subscribe', 'free_trial', 'contact_sales'].includes(
            String(s.action),
        ) ||
        !['sandbox', 'live'].includes(String(s.mode))
    )
        return null;
    if (
        !uuid(s.offer_id) ||
        s.offer_id !== (offer.id ?? offer.offer_id) ||
        s.product_id !== product ||
        (offer.product_id !== undefined && offer.product_id !== product) ||
        !Number.isSafeInteger(s.amount) ||
        (s.amount as number) < 0 ||
        (s.amount as number) > 100000000 ||
        s.amount !== offer.amount ||
        typeof s.currency !== 'string' ||
        !/^[A-Z]{3}$/.test(s.currency) ||
        s.currency !== offer.currency ||
        s.months !== offer.months ||
        (s.months !== null &&
            (!Number.isSafeInteger(s.months) ||
                (s.months as number) < 1 ||
                (s.months as number) > 120)) ||
        !Number.isSafeInteger(s.expires_at) ||
        !Number.isSafeInteger(at) ||
        (s.expires_at as number) <= at ||
        !safeActionUrl(s.checkout_url, s.mode as 'sandbox' | 'live') ||
        s.checkout_url !== (offer.checkout_url ?? offer.url) ||
        offer.mode !== s.mode
    )
        return null;
    if (
        coreSubscriptionProducts.has(product) &&
        (s.action !== 'subscribe' || s.months !== 12 || s.amount === 0)
    )
        return null;
    return r as PurchaseAction;
}
/** Per-product result only. Store/campaign availability never controls installed rights. */
export function discoverActions(
    p: DiscoverProduct,
    context: { canManage: boolean; operator: boolean; now: number },
): DiscoverAction[] {
    const none = (
        reason: Extract<DiscoverAction, { kind: 'none' }>['reason'],
    ): DiscoverAction[] => [{ kind: 'none', reason }];
    if (p.planned && !coreSubscriptionProducts.has(p.id))
        return none('planned');
    if (!context.canManage || !context.operator) return none('permission');
    if (
        !p.planned &&
        canOpenConfiguration(p as Product) &&
        safeActionUrl(p.configuration, 'live')
    )
        return [{ kind: 'manage', href: p.configuration! }];
    const owned =
        p.included || p.entitled === true || p.project_entitlement === 'active';
    if (owned) {
        if (p.planned) return none('planned');
        if (!p.included && p.entitled !== true)
            return none('configuration_required');
        if (
            !p.code_available ||
            !p.version ||
            !/^\d+\.\d+\.\d+$/.test(p.version)
        )
            return none('package_required');
        if (
            typeof p.registered !== 'boolean' ||
            typeof p.active !== 'boolean' ||
            p.activation_known !== true
        )
            return none('state_unknown');
        if (p.dependencies_satisfied !== true) return none('dependency');
        if (p.active) return none('configuration_required');
        if (!p.registered) return [{ kind: 'install', operation: 'register' }];
        if (!p.installed_version) return none('state_unknown');
        if (p.installed_version !== p.version)
            return none('update_plan_required');
        if (!uuid(p.revision)) return none('state_unknown');
        return [
            { kind: 'activate', operation: 'activate', revision: p.revision },
        ];
    }
    const candidates = [
        ...p.offers,
        ...(p.external_offer ? [p.external_offer] : []),
    ];
    const ids = candidates.map((offer) => offer.id ?? offer.offer_id);
    const actions: DiscoverAction[] = [];
    for (const offer of candidates) {
        const record = admittedPurchaseAction(offer, p.id, context.now);
        if (
            !record ||
            ids.filter((id) => id === record.subject.offer_id).length !== 1
        )
            continue;
        actions.push({
            kind:
                record.subject.mode === 'sandbox'
                    ? 'review_test'
                    : record.subject.action,
            href: record.subject.checkout_url,
            offer_id: record.subject.offer_id,
        });
    }
    if (actions.length) return actions;
    if (p.planned) return none('planned');
    // Retained explicit TEST review paths do not become an operational purchase.
    for (const href of [
        ...(p.sandbox_offer_links ?? []),
        ...(p.external_offer?.mode === 'sandbox' && p.external_offer.url
            ? [p.external_offer.url]
            : []),
    ]) {
        if (safeActionUrl(href, 'sandbox'))
            actions.push({ kind: 'review_test', href });
    }
    return actions.length ? actions : none('rights_or_offer_required');
}

/** One page-level timer is enough; there is no polling, network or per-card interval. */
export function nextOfferExpiry(
    products: DiscoverProduct[],
    at: number,
): number | null {
    let next: number | null = null;
    for (const product of products) {
        for (const offer of [
            ...product.offers,
            ...(product.external_offer ? [product.external_offer] : []),
        ]) {
            const record = admittedPurchaseAction(offer, product.id, at);
            if (record && (next === null || record.subject.expires_at < next))
                next = record.subject.expires_at;
        }
    }
    return next;
}
