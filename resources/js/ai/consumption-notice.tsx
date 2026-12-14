import { useLocale, useT } from '@/platform/i18n';
import { useState } from 'react';

export type ConsumptionStatus = {
    alerts: Array<
        | 'credits_empty'
        | 'credits_low'
        | 'credits_held'
        | 'billing_unavailable'
        | 'paid_period_ended'
        | 'allowance_low'
        | 'allowance_empty'
    >;
    available_credits?: number | null;
    reserved_credits?: number | null;
    consumed_ratio?: number | null;
    allowance_held?: number | null;
    period_end?: number | null;
    blocked: boolean;
    basis: string;
    usage_url: string;
    billing_url: string | null;
    action: 'view_usage' | 'buy_credits' | 'ask_admin';
};

export default function ConsumptionNotice({
    status,
}: {
    status?: ConsumptionStatus;
}) {
    const t = useT();
    const locale = useLocale();
    const [dismissed, setDismissed] = useState<string | null>(null);
    const code = status?.alerts[0];
    if (!status || !code) return null;

    const key = 'consumption-notice:' + status.basis;
    if (!status.blocked) {
        if (dismissed === status.basis) return null;
        try {
            if (sessionStorage.getItem(key)) return null;
        } catch {
            // The notice can still be dismissed while this page is mounted.
        }
    }
    const count = (value: number) =>
        new Intl.NumberFormat(locale).format(value);
    const text = {
        credits_low: t(
            'Credits are running low.',
            'Seus créditos estão acabando.',
        ),
        credits_empty: t(
            'Insufficient credits to send.',
            'Créditos insuficientes para enviar.',
        ),
        credits_held: status.blocked
            ? t(
                  'Sending is blocked while credits are reserved.',
                  'O envio está bloqueado enquanto há créditos reservados.',
              )
            : t(
                  'Some credits are reserved.',
                  'Parte dos créditos está reservada.',
              ),
        billing_unavailable: t(
            'Sending with this subscription is unavailable.',
            'O envio com esta assinatura está indisponível.',
        ),
        paid_period_ended: t(
            'Your verified paid period has ended.',
            'Seu período pago verificado terminou.',
        ),
        allowance_low: t(
            'Your period allowance is running low.',
            'Sua franquia do período está acabando.',
        ),
        allowance_empty: t(
            'There is no allowance available to send.',
            'Não há franquia disponível para enviar.',
        ),
    };
    const purchase = status.action === 'buy_credits' && status.billing_url;

    return (
        <aside
            aria-label={t('Consumption status', 'Estado de consumo')}
            role="status"
            className="mb-2 flex flex-wrap items-baseline gap-x-3 gap-y-1 rounded-lg border px-3 py-2 text-xs text-muted-foreground"
        >
            <p>
                {text[code]}
                {status.consumed_ratio != null && (
                    <>
                        {' '}
                        {t('{percent} used.', '{percent} consumidos.', {
                            percent: new Intl.NumberFormat(locale, {
                                style: 'percent',
                                maximumFractionDigits: 1,
                            }).format(status.consumed_ratio),
                        })}
                    </>
                )}
                {status.available_credits != null && (
                    <>
                        {' '}
                        {t(
                            '{count} credits available.',
                            '{count} créditos disponíveis.',
                            { count: count(status.available_credits) },
                        )}
                    </>
                )}
                {!!status.reserved_credits && (
                    <>
                        {' '}
                        {t(
                            '{count} credits reserved.',
                            '{count} créditos reservados.',
                            { count: count(status.reserved_credits) },
                        )}
                    </>
                )}
                {!!status.allowance_held && (
                    <>
                        {' '}
                        {t(
                            '{count} attempts reserved.',
                            '{count} tentativas reservadas.',
                            { count: count(status.allowance_held) },
                        )}
                    </>
                )}
                {status.period_end != null && (
                    <>
                        {' '}
                        {t(
                            'Current period ends {date}.',
                            'O período atual termina em {date}.',
                            {
                                date: new Intl.DateTimeFormat(locale, {
                                    dateStyle: 'medium',
                                }).format(status.period_end * 1000),
                            },
                        )}
                    </>
                )}
            </p>
            {status.action === 'ask_admin' ? (
                <span className="font-medium">
                    {t('Ask your administrator', 'Fale com seu administrador')}
                </span>
            ) : (
                <a
                    href={purchase || status.usage_url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="underline"
                >
                    {purchase
                        ? t('Buy credits', 'Comprar créditos')
                        : t('View usage', 'Ver uso')}
                </a>
            )}
            {!status.blocked && (
                <button
                    type="button"
                    className="underline"
                    onClick={() => {
                        setDismissed(status.basis);
                        try {
                            sessionStorage.setItem(key, '1');
                        } catch {
                            // The local state still records the dismissal.
                        }
                    }}
                >
                    {t('Dismiss this notice', 'Dispensar este aviso')}
                </button>
            )}
        </aside>
    );
}
