import { loadStripe } from '@stripe/stripe-js/pure';
import type { StripeEmbeddedCheckout } from '@stripe/stripe-js';
import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useT } from '@/platform/i18n';
import { ReviewQuote, type Quote } from './purchase-ui';

function PaymentForm({
    order,
    onComplete,
    sessionUrl,
    sessionBody,
}: {
    order: string;
    onComplete: () => void;
    sessionUrl?: string;
    sessionBody?: Record<string, unknown>;
}) {
    const t = useT();
    const mount = useRef<HTMLDivElement>(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        const controller = new AbortController();
        let instance: StripeEmbeddedCheckout | undefined;
        async function start() {
            const session = await api<{
                publishableKey: string;
                clientSecret: string;
            }>(
                sessionUrl ??
                    `/official-store/orders/${order}/embedded-session`,
                sessionBody ?? {},
                undefined,
                controller.signal,
            );
            if (controller.signal.aborted) return;
            const stripe = await loadStripe(session.publishableKey);
            if (controller.signal.aborted) return;
            if (!stripe) throw new Error('stripe_unavailable');
            const checkout = await stripe.createEmbeddedCheckoutPage({
                clientSecret: session.clientSecret,
                onComplete: () => {
                    if (!controller.signal.aborted) onComplete();
                },
            });
            if (controller.signal.aborted || !mount.current) {
                checkout.destroy();
                return;
            }
            instance = checkout;
            checkout.mount(mount.current);
        }
        start().catch(() => {
            if (!controller.signal.aborted) setFailed(true);
        });
        return () => {
            controller.abort();
            instance?.destroy();
        };
    }, [order, onComplete, sessionUrl, sessionBody]);
    return failed ? (
        <p role="alert">
            {t(
                'Close and reopen this payment to try again.',
                'Feche e reabra o pagamento para tentar novamente.',
            )}
        </p>
    ) : (
        <div ref={mount} />
    );
}

export function EmbeddedPayment({
    order,
    quote,
    destination,
    refresh,
    sessionUrl,
    sessionBody,
}: {
    order: string;
    quote: Quote;
    destination: string;
    refresh: () => void;
    sessionUrl?: string;
    sessionBody?: Record<string, unknown>;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const complete = useCallback(() => {
        setOpen(false);
        refresh();
    }, [refresh]);
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button>{t('extensions.open_checkout')}</Button>
            </DialogTrigger>
            <DialogContent className="max-h-[92dvh] gap-0 overflow-y-auto bg-card p-0 sm:max-w-4xl">
                <DialogTitle className="border-b px-6 py-4 pe-12">
                    {t('Review purchase', 'Revisar compra')}
                </DialogTitle>
                <div className="grid md:grid-cols-2">
                    <section className="min-w-0 bg-card p-6">
                        <ReviewQuote quote={quote} destination={destination} />
                    </section>
                    <section className="min-w-0 border-t bg-background p-4 md:border-s md:border-t-0">
                        <PaymentForm
                            order={order}
                            onComplete={complete}
                            sessionUrl={sessionUrl}
                            sessionBody={sessionBody}
                        />
                    </section>
                </div>
            </DialogContent>
        </Dialog>
    );
}
