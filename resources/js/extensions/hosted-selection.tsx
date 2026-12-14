import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { useLocale, useT } from '@/platform/i18n';
import { connectorConnectionLabel, type Product } from './catalog';

export type HostedSelectionState = {
    endpoint: string;
    can_manage: boolean;
    period: string | null;
    period_end: number | null;
    eligible: string[];
    slots: {
        slot: number;
        selected: string | null;
        active: string | null;
        scheduled: string | null;
    }[];
};

export default function HostedSelection({
    state,
    products,
    reloadProp = 'extensionCenter',
}: {
    state: HostedSelectionState;
    products: Pick<
        Product,
        'id' | 'name' | 'nameKey' | 'provider' | 'connection_status'
    >[];
    reloadProp?: string;
}) {
    const t = useT();
    const locale = useLocale();
    const [choices, setChoices] = useState<Record<number, string>>({});
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    const label = (id: string) => {
        const product = products.find((p) => p.id === id);
        return product?.nameKey ? t(product.nameKey) : (product?.name ?? id);
    };
    const end = state.period_end
        ? new Intl.DateTimeFormat(locale, {
              dateStyle: 'medium',
              timeStyle: 'short',
          }).format(new Date(state.period_end * 1000))
        : null;
    const change = async (slot: number, action: string, product?: string) => {
        setBusy(true);
        setError(false);
        try {
            await api(state.endpoint, {
                slot,
                action,
                product,
                period: state.period,
            });
            setChoices({});
        } catch {
            setError(true);
        } finally {
            router.reload({
                only: [reloadProp],
                onFinish: () => setBusy(false),
            });
        }
    };
    const submit = (event: FormEvent, slot: number, active: boolean) => {
        event.preventDefault();
        if (choices[slot])
            void change(slot, active ? 'schedule' : 'claim', choices[slot]);
    };

    return (
        <section
            className="surface space-y-4 rounded-xl border p-4"
            aria-labelledby="hosted-pro-heading"
        >
            <h2 id="hosted-pro-heading" className="font-semibold">
                {t('extensions.pro_title')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t('extensions.pro_boundary')}
            </p>
            {state.period && end ? (
                <p className="text-sm">
                    {t('extensions.pro_period_end', undefined, { date: end })}
                </p>
            ) : (
                <p role="status" className="text-sm">
                    {t('extensions.pro_awaiting_payment')}
                </p>
            )}
            {error && <p role="alert">{t('extensions.pro_change_failed')}</p>}
            {state.period && state.eligible.length === 0 && (
                <p className="text-sm">{t('extensions.pro_no_eligible')}</p>
            )}
            <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                {state.slots.map(({ slot, selected, active, scheduled }) => {
                    const product = products.find((p) => p.id === active);
                    const options = state.eligible.filter(
                        (id) =>
                            id !== selected &&
                            !state.slots.some(
                                (other) =>
                                    other.slot !== slot &&
                                    (other.selected === id ||
                                        other.scheduled === id),
                            ),
                    );
                    const selectId = `hosted-pro-slot-${slot}`;
                    return (
                        <div
                            key={slot}
                            className="min-w-0 space-y-2 rounded-lg border p-3"
                        >
                            <h3 className="font-medium">
                                {t('extensions.pro_slot', undefined, { slot })}
                            </h3>
                            <p className="text-sm break-words">
                                {active
                                    ? t('extensions.pro_active', undefined, {
                                          name: label(active),
                                      })
                                    : selected
                                      ? t(
                                            'extensions.pro_unavailable',
                                            undefined,
                                            { name: label(selected) },
                                        )
                                      : t('extensions.pro_empty')}
                            </p>
                            {product?.provider && product.connection_status && (
                                <p className="text-sm">
                                    {t(
                                        [
                                            'not_connected',
                                            'disconnected',
                                        ].includes(product.connection_status)
                                            ? 'extensions.pro_awaiting_connection'
                                            : connectorConnectionLabel(
                                                  product.connection_status,
                                              ),
                                    )}
                                </p>
                            )}
                            {scheduled && (
                                <p className="text-sm break-words">
                                    {t('extensions.pro_scheduled', undefined, {
                                        name: label(scheduled),
                                    })}
                                </p>
                            )}
                            {state.can_manage &&
                                state.period &&
                                options.length > 0 && (
                                    <form
                                        onSubmit={(event) =>
                                            submit(
                                                event,
                                                slot,
                                                selected !== null,
                                            )
                                        }
                                        className="space-y-2"
                                    >
                                        <label
                                            htmlFor={selectId}
                                            className="block text-sm"
                                        >
                                            {t('extensions.pro_choose')}
                                        </label>
                                        <select
                                            id={selectId}
                                            className="w-full rounded-md border bg-background p-2"
                                            value={choices[slot] ?? ''}
                                            disabled={busy}
                                            onChange={(event) =>
                                                setChoices({
                                                    ...choices,
                                                    [slot]: event.target.value,
                                                })
                                            }
                                        >
                                            <option value="">
                                                {t('extensions.pro_choose')}
                                            </option>
                                            {options.map((id) => (
                                                <option key={id} value={id}>
                                                    {label(id)}
                                                </option>
                                            ))}
                                        </select>
                                        <Button
                                            type="submit"
                                            disabled={busy || !choices[slot]}
                                            variant="outline"
                                        >
                                            {t(
                                                selected
                                                    ? 'extensions.pro_schedule'
                                                    : 'extensions.pro_select',
                                            )}
                                        </Button>
                                    </form>
                                )}
                            {state.can_manage && state.period && scheduled && (
                                <Button
                                    variant="ghost"
                                    disabled={busy}
                                    onClick={() => void change(slot, 'keep')}
                                >
                                    {t('extensions.pro_keep')}
                                </Button>
                            )}
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
