import type { ReactNode } from 'react';
import { Check, ShieldCheck } from 'lucide-react';
import { useLocale, useT } from '@/platform/i18n';

export type Capacity = { workspaces: number; projects: number };

export type PriceReference = {
    currency: 'USD';
    amount: 11900;
} & (
    | { fixed: true; valid_until?: never; synthetic?: never }
    | { fixed?: never; valid_until: number; synthetic: boolean }
);

export type Quote = {
    id?: string;
    product_id: string;
    name?: string;
    amount: number;
    currency: string;
    months: number | null;
    renewal: string;
    seller: string;
    capacity?: Capacity | null;
    test_only?: boolean;
    price_reference?: PriceReference;
};

export function ReferencePrice({ reference }: { reference?: PriceReference }) {
    const t = useT();
    const locale = useLocale();
    if (!reference) return null;
    return (
        <div
            className="space-y-1 text-sm text-muted-foreground"
            data-price-reference
        >
            <p>
                {t('Reference price', 'Preço de referência')}:{' '}
                <Money
                    amount={reference.amount}
                    currency={reference.currency}
                />{' '}
                USD
            </p>
            {!reference.fixed && (
                <p>
                    {t(
                        'Valid for a new purchase until',
                        'Válido para uma nova compra até',
                    )}
                    :{' '}
                    {new Intl.DateTimeFormat(locale, {
                        dateStyle: 'short',
                        timeStyle: 'short',
                    }).format(reference.valid_until * 1000)}
                </p>
            )}
            {reference.synthetic && (
                <p>
                    {t(
                        'Synthetic exchange rate for sandbox testing. Not a published offer.',
                        'Câmbio sintético para teste em sandbox. Não é uma oferta publicada.',
                    )}
                </p>
            )}
        </div>
    );
}

export function Money({
    amount,
    currency,
}: {
    amount: number;
    currency: string;
}) {
    const locale = useLocale();
    const format = new Intl.NumberFormat(locale, {
        style: 'currency',
        currency,
    });
    return (
        <>
            {format.format(
                amount /
                    10 ** (format.resolvedOptions().maximumFractionDigits ?? 2),
            )}
        </>
    );
}

export function OfferCard({
    name,
    mark,
    badge,
    price,
    children,
    action,
}: {
    name: string;
    mark?: ReactNode;
    badge?: string;
    price?: ReactNode;
    children?: ReactNode;
    action?: ReactNode;
}) {
    return (
        <article className="surface flex min-w-0 flex-col gap-3 p-5">
            {badge && (
                <p className="text-xs font-semibold tracking-wide text-brand">
                    {badge}
                </p>
            )}
            <div className="flex items-center gap-2">
                {mark}
                <h3 className="text-lg font-semibold">{name}</h3>
            </div>
            {price && (
                <p className="text-xl font-semibold tabular-nums">{price}</p>
            )}
            <div className="flex-1 space-y-2 text-sm text-muted-foreground">
                {children}
            </div>
            {action}
        </article>
    );
}

export function CapacityLine({ capacity }: { capacity: Capacity }) {
    const t = useT();
    return (
        <p className="flex items-start gap-2">
            <Check
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-brand"
            />
            <span>
                {capacity.workspaces} {t('workspaces', 'workspaces')} ·{' '}
                {capacity.projects}{' '}
                {t('active projects total', 'projetos ativos no total')}
            </span>
        </p>
    );
}

export function ReviewQuote({
    quote,
    destination,
}: {
    quote: Quote;
    destination?: string | null;
}) {
    const t = useT();
    return (
        <OfferCard
            name={quote.name ?? quote.product_id}
            badge={
                quote.test_only
                    ? t('Private sandbox offer', 'Oferta privada de teste')
                    : undefined
            }
            price={
                <>
                    <Money amount={quote.amount} currency={quote.currency} />{' '}
                    <span className="text-sm font-normal text-muted-foreground">
                        {quote.currency} ·{' '}
                        {quote.months === null
                            ? t('One-time payment', 'Pagamento único')
                            : `${quote.months} ${t('extensions.months')}`}
                    </span>
                </>
            }
        >
            <p>
                {t('extensions.seller')} · {quote.seller}
            </p>
            {destination && (
                <p>
                    {t('Purchase destination', 'Destino da compra')} ·{' '}
                    {destination}
                </p>
            )}
            {quote.capacity && <CapacityLine capacity={quote.capacity} />}
            <p>{quote.renewal}</p>
            <ReferencePrice reference={quote.price_reference} />
        </OfferCard>
    );
}

export function CheckoutNote() {
    const t = useT();
    return (
        <p className="flex items-start gap-2 text-sm text-muted-foreground">
            <ShieldCheck
                aria-hidden="true"
                className="size-4 shrink-0 text-brand"
            />
            {t(
                'Payment is completed on Stripe Checkout.',
                'O pagamento é concluído no Stripe Checkout.',
            )}
        </p>
    );
}
