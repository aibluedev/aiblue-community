import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import PlatformLayout from '@/platform/layout';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';

type Installation = {
    id: string;
    label: string;
    beneficiary: number;
    workspaces: string[];
    targets: { workspace: string; project: string; label: string }[];
};

export default function Grants({
    products,
    installations,
    grants,
}: {
    products: { id: string; name: string; versions: string[] }[];
    installations: Installation[];
    grants: { id: string; product_id: string; state: string }[];
}) {
    const t = useT();
    const [revoking, setRevoking] = useState<string | null>(null);
    const [reason, setReason] = useState('');
    const [error, setError] = useState(false);
    const form = useForm({
        installation: '',
        product: '',
        version: '',
        target: '',
        not_before: '',
        expires_at: '',
        reason: '',
        request_key: crypto.randomUUID(),
    });
    const installation = installations.find(
        (row) => row.id === form.data.installation,
    );
    const product = products.find((row) => row.id === form.data.product);
    const core = product?.id === 'core.basic' || product?.id === 'core.plus';
    const billing = product?.id === 'official.billing';
    const workspaceOnly = core || billing;
    const targets = workspaceOnly
        ? installation?.workspaces.map((id) => ({
              workspace: id,
              project: '',
              label: id,
          }))
        : installation?.targets;
    const target = targets?.find(
        (row) =>
            (workspaceOnly ? row.workspace : row.project) === form.data.target,
    );
    const label = 'block space-y-1 text-sm font-medium';
    const input = 'w-full rounded-md border bg-background p-2';
    const base = '/official-store/administration/grants';
    const title = t('Grant license', 'Conceder licença');
    return (
        <PlatformLayout>
            <Head title={title} />
            <section className="mx-auto w-full max-w-4xl space-y-5 p-4 sm:p-8">
                <h1 className="text-2xl font-semibold">{title}</h1>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Issue a signed manual grant for a verified installation.',
                        'Emita uma concessão manual assinada para uma instalação verificada.',
                    )}
                </p>
                <form
                    className="surface grid gap-4 p-5 sm:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!target) return;
                        form.transform(
                            ({
                                target: _target,
                                not_before,
                                expires_at,
                                ...data
                            }) => ({
                                ...data,
                                workspace: target.workspace,
                                project: target.project || null,
                                not_before: Math.floor(
                                    Date.parse(not_before) / 1000,
                                ),
                                expires_at: Math.floor(
                                    Date.parse(expires_at) / 1000,
                                ),
                            }),
                        );
                        form.post(base, {
                            onSuccess: () =>
                                form.setData(
                                    'request_key',
                                    crypto.randomUUID(),
                                ),
                        });
                    }}
                >
                    <label className={label}>
                        {t(
                            'Verified beneficiary and installation',
                            'Beneficiário e instalação verificados',
                        )}
                        <select
                            required
                            className={input}
                            value={form.data.installation}
                            onChange={(event) =>
                                form.setData({
                                    ...form.data,
                                    installation: event.target.value,
                                    target: '',
                                })
                            }
                        >
                            <option value="">
                                {t(
                                    'Select an installation',
                                    'Selecione uma instalação',
                                )}
                            </option>
                            {installations.map((item) => (
                                <option value={item.id} key={item.id}>
                                    {item.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className={label}>
                        {t('Product', 'Produto')}
                        <select
                            required
                            className={input}
                            value={form.data.product}
                            onChange={(event) =>
                                form.setData({
                                    ...form.data,
                                    product: event.target.value,
                                    version: '',
                                    target: '',
                                })
                            }
                        >
                            <option value="">
                                {t('Choose a product', 'Escolha um produto')}
                            </option>
                            {products.map((item) => (
                                <option value={item.id} key={item.id}>
                                    {item.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className={label}>
                        {t('Version', 'Versão')}
                        <select
                            required
                            className={input}
                            value={form.data.version}
                            onChange={(event) =>
                                form.setData('version', event.target.value)
                            }
                        >
                            <option value="">
                                {t('Choose a version', 'Escolha uma versão')}
                            </option>
                            {product?.versions.map((version) => (
                                <option key={version}>{version}</option>
                            ))}
                        </select>
                    </label>
                    <label className={label}>
                        {billing
                            ? t(
                                  'Verified workspace (installation license)',
                                  'Workspace verificado (licença da instalação)',
                              )
                            : core
                              ? t('Workspace', 'Workspace')
                              : t(
                                    'Workspace and project',
                                    'Workspace e projeto',
                                )}
                        <select
                            required
                            className={input}
                            value={form.data.target}
                            onChange={(event) =>
                                form.setData('target', event.target.value)
                            }
                        >
                            <option value="">
                                {t('Choose scope', 'Escolha o escopo')}
                            </option>
                            {targets?.map((item) => (
                                <option
                                    key={item.project || item.workspace}
                                    value={item.project || item.workspace}
                                >
                                    {item.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className={label}>
                        {t('Valid from', 'Válida a partir de')}
                        <input
                            required
                            type="datetime-local"
                            className={input}
                            value={form.data.not_before}
                            onChange={(event) =>
                                form.setData('not_before', event.target.value)
                            }
                        />
                    </label>
                    <label className={label}>
                        {t('Expires at', 'Expira em')}
                        <input
                            required
                            type="datetime-local"
                            className={input}
                            value={form.data.expires_at}
                            onChange={(event) =>
                                form.setData('expires_at', event.target.value)
                            }
                        />
                    </label>
                    <label className={`${label} sm:col-span-2`}>
                        {t('Reason for grant', 'Motivo da concessão')}
                        <textarea
                            required
                            minLength={8}
                            maxLength={500}
                            className={input}
                            value={form.data.reason}
                            onChange={(event) =>
                                form.setData('reason', event.target.value)
                            }
                        />
                    </label>
                    {Object.entries(form.errors).map(([key, message]) => (
                        <p role="alert" key={key}>
                            {message}
                        </p>
                    ))}
                    <div>
                        <Button disabled={!target || form.processing}>
                            {title}
                        </Button>
                    </div>
                </form>
                {error && (
                    <p role="alert">
                        {t(
                            'Could not update the grant.',
                            'Não foi possível atualizar a concessão.',
                        )}
                    </p>
                )}
                <section className="surface divide-y px-5">
                    {grants.map((grant) => (
                        <article key={grant.id} className="space-y-3 py-4">
                            <h2 className="font-medium">
                                {products.find(
                                    (item) => item.id === grant.product_id,
                                )?.name ?? grant.product_id}
                            </h2>
                            <p className="text-sm">
                                {grant.state === 'issued'
                                    ? t('Issued', 'Emitida')
                                    : grant.state === 'revoked'
                                      ? t('Revoked', 'Revogada')
                                      : t(
                                            'Pending issuer',
                                            'Aguardando emissor',
                                        )}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                {['issued', 'revoked'].includes(
                                    grant.state,
                                ) && (
                                    <Button variant="outline" asChild>
                                        <a
                                            href={`/official-store/manual-proofs/${grant.id}`}
                                        >
                                            {grant.state === 'revoked'
                                                ? t(
                                                      'Download revocation',
                                                      'Baixar revogação',
                                                  )
                                                : t(
                                                      'extensions.download_right',
                                                  )}
                                        </a>
                                    </Button>
                                )}
                                {grant.state === 'issued' && (
                                    <Button
                                        variant="outline"
                                        onClick={() => {
                                            setRevoking(grant.id);
                                            setReason('');
                                        }}
                                    >
                                        {t('Revoke license', 'Revogar licença')}
                                    </Button>
                                )}
                                {['pending', 'revocation_pending'].includes(
                                    grant.state,
                                ) && (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                `${base}/${grant.id}/complete`,
                                                {},
                                                {
                                                    onError: () =>
                                                        setError(true),
                                                },
                                            )
                                        }
                                    >
                                        {t(
                                            'Complete signing',
                                            'Concluir assinatura',
                                        )}
                                    </Button>
                                )}
                            </div>
                            {revoking === grant.id && (
                                <form
                                    className="flex flex-wrap items-end gap-2"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        router.post(
                                            `${base}/${grant.id}/revoke`,
                                            { reason },
                                            {
                                                onSuccess: () =>
                                                    setRevoking(null),
                                                onError: () => setError(true),
                                            },
                                        );
                                    }}
                                >
                                    <label className={label}>
                                        {t(
                                            'Reason for revocation',
                                            'Motivo da revogação',
                                        )}
                                        <input
                                            className={input}
                                            required
                                            minLength={8}
                                            maxLength={500}
                                            value={reason}
                                            onChange={(event) =>
                                                setReason(event.target.value)
                                            }
                                        />
                                    </label>
                                    <Button variant="destructive">
                                        {t(
                                            'Confirm revocation',
                                            'Confirmar revogação',
                                        )}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setRevoking(null)}
                                    >
                                        {t('Cancel', 'Cancelar')}
                                    </Button>
                                </form>
                            )}
                        </article>
                    ))}
                </section>
            </section>
        </PlatformLayout>
    );
}
