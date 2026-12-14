import { Head, usePage, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { api } from '@/ai/api';
import PlatformLayout from '@/platform/layout';
import ExtensionsHeader from '@/extensions/header';
import { extensionNavigation } from '@/extensions/navigation';
import { useT } from '@/platform/i18n';
import ManualGrantFulfillment from './manual-grant-fulfillment';

type Destination = { id: string; name: string };
type License = {
    product: string;
    name: string;
    active: boolean;
    revoked: boolean;
    recipient: string | null;
    valid_from: string | null;
    valid_until: string | null;
    updates_until: string | null;
    assigned: (string | null)[];
    assignment_scope?: 'workspace' | 'project';
};

export default function ExtensionAccess({
    workspace,
    licenses,
    projects,
    manualFulfillmentHref,
}: {
    workspace: Destination & { tenant_id: string };
    licenses: License[];
    projects: Destination[];
    manualFulfillmentHref?: string | null;
}) {
    const t = useT();
    const installationHref = usePage<{
        installationExtensions?: string | null;
    }>().props.installationExtensions;
    const navigation = extensionNavigation(installationHref ?? null, {
        tenant_id: workspace.tenant_id,
        workspace_id: workspace.id,
    });
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const title = t('Licenses and access', 'Licenças e acesso');
    async function change(
        product: string,
        project: string | null,
        enabled: boolean,
    ) {
        setBusy(true);
        setFailed(false);
        try {
            await api(
                `/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/extensions/access/${product}`,
                { project_id: project, enabled },
            );
            router.reload({
                only: ['licenses'],
                onFinish: () => setBusy(false),
            });
        } catch {
            setFailed(true);
            setBusy(false);
        }
    }
    return (
        <PlatformLayout>
            <Head title={title} />
            <main className="mx-auto w-full max-w-4xl space-y-4 p-6">
                <ExtensionsHeader view="access" links={navigation} />
                <h2 className="text-xl font-semibold">{title}</h2>
                <p>{workspace.name}</p>
                <Link
                    className="inline-flex min-h-11 items-center rounded-lg border px-4 py-2"
                    href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/extensions/billing-purchase`}
                >
                    {t(
                        'Billing for this organization',
                        'Billing desta organização',
                    )}
                </Link>
                {failed && (
                    <p role="alert">
                        {t(
                            'Could not save the assignment.',
                            'Não foi possível salvar a atribuição.',
                        )}
                    </p>
                )}
                {manualFulfillmentHref && (
                    <ManualGrantFulfillment href={manualFulfillmentHref} />
                )}
                {!licenses.length && (
                    <p>
                        {t(
                            'No tenant licenses available to assign.',
                            'Nenhuma licença do tenant disponível para atribuição.',
                        )}
                    </p>
                )}
                {licenses.map((license) => (
                    <fieldset
                        key={license.product}
                        disabled={busy || !license.active}
                        className="surface space-y-2 rounded-xl p-4"
                    >
                        <legend>{license.name}</legend>
                        {!license.active && (
                            <p>
                                {license.revoked
                                    ? t('Revoked license', 'Licença revogada')
                                    : t('Inactive license', 'Licença inativa')}
                            </p>
                        )}
                        <dl className="grid gap-2 text-sm sm:grid-cols-2">
                            <div>
                                <dt className="font-medium">
                                    {t(
                                        'Recipient organization',
                                        'Organização beneficiária',
                                    )}
                                </dt>
                                <dd>
                                    {license.recipient ??
                                        t('Not recorded', 'Não registrado')}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium">
                                    {t('Issue date', 'Data de emissão')}
                                </dt>
                                <dd>
                                    {t(
                                        'Check the issuing store',
                                        'Consulte a loja emissora',
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium">
                                    {t('Valid from', 'Válida a partir de')}
                                </dt>
                                <dd>
                                    {license.valid_from ? (
                                        <time dateTime={license.valid_from}>
                                            {new Date(
                                                license.valid_from,
                                            ).toLocaleString()}
                                        </time>
                                    ) : (
                                        t('Not recorded', 'Não registrado')
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium">
                                    {t('Valid until', 'Válida até')}
                                </dt>
                                <dd>
                                    {license.valid_until ? (
                                        <time dateTime={license.valid_until}>
                                            {new Date(
                                                license.valid_until,
                                            ).toLocaleString()}
                                        </time>
                                    ) : (
                                        t('No expiration', 'Sem expiração')
                                    )}
                                </dd>
                            </div>
                            {license.updates_until && (
                                <div>
                                    <dt className="font-medium">
                                        {t(
                                            'Updates and support until',
                                            'Atualizações e suporte até',
                                        )}
                                    </dt>
                                    <dd>
                                        <time dateTime={license.updates_until}>
                                            {new Date(
                                                license.updates_until,
                                            ).toLocaleString()}
                                        </time>
                                    </dd>
                                </div>
                            )}
                        </dl>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Access in this workspace',
                                'Acesso neste workspace',
                            )}{' '}
                            ·{' '}
                            {license.active && license.assigned.includes(null)
                                ? t('Entire workspace', 'Workspace inteiro')
                                : projects
                                      .filter(
                                          (project) =>
                                              license.active &&
                                              license.assigned.includes(
                                                  project.id,
                                              ),
                                      )
                                      .map((project) => project.name)
                                      .join(', ') ||
                                  t('No assignment', 'Sem atribuição')}
                        </p>
                        {[
                            {
                                id: null,
                                name: t(
                                    'Entire workspace',
                                    'Workspace inteiro',
                                ),
                            },
                            ...(license.assignment_scope === 'workspace'
                                ? []
                                : projects),
                        ].map(({ id, name }) => {
                            const inherited =
                                id !== null && license.assigned.includes(null);
                            return (
                                <label
                                    key={id ?? 'workspace'}
                                    className="flex min-h-11 items-center gap-2"
                                >
                                    <input
                                        type="checkbox"
                                        checked={
                                            license.active &&
                                            (inherited ||
                                                license.assigned.includes(id))
                                        }
                                        disabled={inherited}
                                        onChange={(e) =>
                                            void change(
                                                license.product,
                                                id,
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    {name}
                                </label>
                            );
                        })}
                        {license.product === 'official.billing' &&
                            license.active &&
                            license.assigned.includes(null) && (
                                <Link
                                    className="inline-flex min-h-11 items-center rounded-lg border px-4 py-2"
                                    href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/billing`}
                                >
                                    {t(
                                        'Open Billing administration',
                                        'Abrir administração do Billing',
                                    )}
                                </Link>
                            )}
                    </fieldset>
                ))}
            </main>
        </PlatformLayout>
    );
}
