import { Link } from '@inertiajs/react';
import { base } from '@/ai/api';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    Select,
    type Workspace,
} from '../management/shared';

export default function Workspaces({
    tenants,
    workspaces,
    limit,
}: {
    tenants: { id: string; name: string }[];
    workspaces: Workspace[];
    limit: number;
}) {
    const t = useT();
    return (
        <ManagementShell title="Workspaces">
            <p className="page-description">
                {t(
                    'Workspaces organize projects and configuration. Creating one does not copy credentials, members, context, Core rights or spending authorization.',
                    'Workspaces organizam projetos e configurações. Criar um não copia credenciais, membros, contexto, direitos Core ou autorização de gastos.',
                )}
            </p>
            {workspaces.map((w) => (
                <section className="surface space-y-3 p-5" key={w.id}>
                    <h2 className="font-medium">{w.name}</h2>
                    <nav
                        aria-label={w.name}
                        className="flex flex-wrap gap-4 text-sm"
                    >
                        <Link
                            className="underline"
                            href={`${base(w)}/projects`}
                        >
                            {t('Enter workspace', 'Entrar no workspace')}
                        </Link>
                        <Link
                            className="underline"
                            href={`${base(w)}/administration/teams`}
                        >
                            {t('Project teams', 'Equipes de projetos')}
                        </Link>
                    </nav>
                    <ActionForm
                        action={`${base(w)}/administration/workspace`}
                        method="put"
                        label="Rename workspace"
                    >
                        <Field
                            name="name"
                            label="Workspace name"
                            value={w.name}
                            required
                            maxLength={100}
                        />
                    </ActionForm>
                </section>
            ))}
            {tenants.length > 0 && (
                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">
                        {t('Create workspace', 'Criar workspace')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Operational limit per tenant',
                            'Limite operacional por tenant',
                        )}
                        : {limit}
                    </p>
                    <ActionForm
                        action="/operator/workspaces"
                        label="Create workspace"
                        resetOnSuccess
                    >
                        <Select
                            name="tenant_id"
                            label="Authorized tenant"
                            choices={tenants.map((tenant) => [
                                tenant.id,
                                tenant.name,
                            ])}
                        />
                        <Field
                            name="name"
                            label="Workspace name"
                            required
                            maxLength={100}
                        />
                    </ActionForm>
                </section>
            )}
        </ManagementShell>
    );
}
