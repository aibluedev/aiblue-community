import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';
import { Button } from '@/components/ui/button';
import {
    CheckoutNote,
    ReviewQuote,
    type Quote,
} from '@/extensions/purchase-ui';

export default function Purchase({
    offer,
    destinations,
}: {
    offer: Quote & { id: string };
    destinations: { id: string; label: string }[];
}) {
    const t = useT();
    const form = useForm({
        offer: offer.id,
        installation: destinations.length === 1 ? destinations[0].id : '',
        request_key: crypto.randomUUID(),
    });
    const selected = destinations.find(
        (item) => item.id === form.data.installation,
    );

    return (
        <PlatformLayout>
            <Head title={t('extensions.review_purchase')} />
            <section className="mx-auto w-full max-w-4xl space-y-6 p-4 sm:p-8">
                <Button asChild variant="ghost">
                    <Link href="/extensions">
                        <ArrowLeft />
                        {t('extensions.title')}
                    </Link>
                </Button>
                <h1 className="text-2xl font-semibold">
                    {t('extensions.review_purchase')}
                </h1>
                <div className="grid items-start gap-5 md:grid-cols-2">
                    <ReviewQuote quote={offer} destination={selected?.label} />
                    <form
                        className="surface space-y-4 p-5"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post('/official-store/orders');
                        }}
                    >
                        <label
                            className="block text-sm font-medium"
                            htmlFor="purchase-destination"
                        >
                            {t('Verified destination', 'Destino verificado')}
                        </label>
                        <select
                            className="w-full rounded-md border bg-background p-2"
                            id="purchase-destination"
                            required
                            value={form.data.installation}
                            onChange={(event) =>
                                form.setData('installation', event.target.value)
                            }
                        >
                            <option value="">
                                {t(
                                    'Select an installation',
                                    'Selecione uma instalação',
                                )}
                            </option>
                            {destinations.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.label}
                                </option>
                            ))}
                        </select>
                        {destinations.length === 0 && (
                            <p>
                                {t(
                                    'A verified installation is required.',
                                    'É necessária uma instalação verificada.',
                                )}
                            </p>
                        )}
                        {Object.entries(form.errors).map(([key, message]) => (
                            <p key={key} role="alert">
                                {message}
                            </p>
                        ))}
                        <CheckoutNote />
                        <Button
                            type="submit"
                            disabled={!selected || form.processing}
                        >
                            {t('extensions.create_order')}
                        </Button>
                    </form>
                </div>
            </section>
        </PlatformLayout>
    );
}
