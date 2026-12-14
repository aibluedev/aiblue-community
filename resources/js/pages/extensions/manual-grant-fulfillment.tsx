import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { api, ApiError } from '@/ai/api';
import { useT } from '@/platform/i18n';

export type FulfillmentStatus = {
    delivery_status?: 'pending' | 'available' | 'delivered';
    activation_status?: 'unobserved' | 'inactive' | 'active';
};

type ManualGrant = FulfillmentStatus & {
    grant_id: string;
    product_id: string;
    version: string;
    state: 'issued' | 'revocation_pending' | 'revoked';
    not_before: number;
    expires_at: number | null;
    updates_until: number | null;
};

type Discovery = {
    status: 'unavailable' | 'verified';
    grants: ManualGrant[];
    auto_receive_grant: string | null;
};
type Receipt = {
    href: string;
    grant: string;
    state: 'pending' | 'recorded' | 'conflict' | 'unavailable';
};

export function GrantFulfillmentDetails({
    grant,
}: {
    grant: FulfillmentStatus;
}) {
    const t = useT();
    const delivery = {
        pending: t(
            'Pending authorized package',
            'Aguardando pacote autorizado',
        ),
        available: t('Package authorized', 'Pacote autorizado'),
        delivered: t('Delivered', 'Entregue'),
    };
    const activation = {
        unobserved: t('Unverified', 'Não verificada'),
        inactive: t('Inactive', 'Inativa'),
        active: t('Active', 'Ativa'),
    };

    return (
        <>
            <div>
                <dt>{t('Delivery', 'Entrega')}</dt>
                <dd>
                    {grant.delivery_status
                        ? delivery[grant.delivery_status]
                        : t('Unverified', 'Não verificada')}
                </dd>
            </div>
            <div>
                <dt>{t('Activation', 'Ativação')}</dt>
                <dd>{activation[grant.activation_status ?? 'unobserved']}</dd>
            </div>
        </>
    );
}

export default function ManualGrantFulfillment({ href }: { href: string }) {
    const t = useT();
    const [lookup, setLookup] = useState<{ href: string; result: Discovery }>();
    const result = lookup?.href === href ? lookup.result : undefined;
    const [receipt, setReceipt] = useState<Receipt>();
    const automaticGrant = result?.auto_receive_grant;

    useEffect(() => {
        const request = new AbortController();
        void fetch(href, {
            headers: { Accept: 'application/json' },
            signal: request.signal,
        })
            .then(async (response): Promise<Discovery> => {
                if (!response.ok || response.redirected) {
                    throw new Error('manual_fulfillment_unavailable');
                }

                return response.json();
            })
            .then((result) => {
                if (!request.signal.aborted) setLookup({ href, result });
            })
            .catch(() => {
                if (!request.signal.aborted)
                    setLookup({
                        href,
                        result: {
                            status: 'unavailable',
                            grants: [],
                            auto_receive_grant: null,
                        },
                    });
            });

        return () => request.abort();
    }, [href]);

    useEffect(() => {
        if (!automaticGrant) return;
        const request = new AbortController();
        void api<{ status: 'pending' | 'recorded' }>(
            `${href}/${automaticGrant}`,
            {},
            undefined,
            request.signal,
        )
            .then(({ status }) => {
                if (!request.signal.aborted)
                    setReceipt({ href, grant: automaticGrant, state: status });
            })
            .catch((error: unknown) => {
                if (request.signal.aborted) return;
                const state =
                    error instanceof ApiError && error.status === 409
                        ? 'conflict'
                        : 'unavailable';
                setReceipt({ href, grant: automaticGrant, state });
            });

        return () => request.abort();
    }, [href, automaticGrant]);

    const receiptState =
        receipt?.href === href && receipt.grant === automaticGrant
            ? receipt.state
            : null;
    const receiptText = {
        pending: t(
            'Waiting for the signed right',
            'Aguardando o direito assinado',
        ),
        recorded: t(
            'Right recorded on this host',
            'Direito registrado nesta instalação',
        ),
        conflict: t(
            'Existing right preserved. Review required.',
            'Direito existente preservado. Revisão necessária.',
        ),
        unavailable: t(
            'Could not record the right.',
            'Não foi possível registrar o direito.',
        ),
    };

    return (
        <section
            className="surface space-y-3 p-4"
            aria-label={t('Manual grants', 'Concessões manuais')}
        >
            <h3 className="font-semibold">
                {t('Manual grants', 'Concessões manuais')}
            </h3>
            {!result && (
                <p role="status">
                    {t(
                        'Checking manual grants…',
                        'Consultando concessões manuais…',
                    )}
                </p>
            )}
            {result?.status === 'unavailable' && (
                <p role="status">
                    {t(
                        'Manual grant lookup is unavailable.',
                        'Consulta de concessões manuais indisponível.',
                    )}
                </p>
            )}
            {result?.status === 'verified' && result.grants.length === 0 && (
                <p>
                    {t(
                        'No manual grants for this workspace.',
                        'Nenhuma concessão manual para este workspace.',
                    )}
                </p>
            )}
            {result?.grants.map((grant) => (
                <article
                    className="space-y-2 border-t pt-3"
                    key={grant.grant_id}
                >
                    <h4 className="font-medium">
                        {grant.product_id} · {grant.version}
                    </h4>
                    <p>
                        {grant.state === 'issued'
                            ? t('Issued', 'Emitida')
                            : grant.state === 'revoked'
                              ? t('Revoked', 'Revogada')
                              : t('Revocation pending', 'Revogação pendente')}
                    </p>
                    {automaticGrant === grant.grant_id && (
                        <p role="status">
                            {receiptState
                                ? receiptText[receiptState]
                                : t(
                                      'Recording the signed right…',
                                      'Registrando o direito assinado…',
                                  )}
                        </p>
                    )}
                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt>{t('Valid until', 'Válida até')}</dt>
                            <dd>
                                {grant.expires_at === null
                                    ? t(
                                          'Lifetime use of the granted version',
                                          'Uso vitalício da versão concedida',
                                      )
                                    : new Date(
                                          grant.expires_at * 1000,
                                      ).toLocaleString()}
                            </dd>
                        </div>
                        {grant.updates_until !== null && (
                            <div>
                                <dt>
                                    {t(
                                        'Updates and support until',
                                        'Atualizações e suporte até',
                                    )}
                                </dt>
                                <dd>
                                    {new Date(
                                        grant.updates_until * 1000,
                                    ).toLocaleString()}
                                </dd>
                            </div>
                        )}
                        <GrantFulfillmentDetails grant={grant} />
                    </dl>
                    {(grant.delivery_status === 'available' ||
                        grant.delivery_status === 'delivered') &&
                        grant.activation_status !== 'active' &&
                        (grant.product_id !== 'official.billing' ||
                            (receiptState === 'recorded' &&
                                automaticGrant === grant.grant_id)) && (
                            <Link
                                href="/settings/updates"
                                className="underline"
                            >
                                {t(
                                    'Open Update Center',
                                    'Abrir Central de atualizações',
                                )}
                            </Link>
                        )}
                </article>
            ))}
        </section>
    );
}
