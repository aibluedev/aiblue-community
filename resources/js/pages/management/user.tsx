import { useState } from 'react';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    PersonalFields,
    root,
    Select,
    Toggle,
    type Custom,
    type Plan,
    type Workspace,
} from './shared';
type Member = {
    workspace_id: string;
    name?: string;
    role: string;
    access_status: string;
    access_scope: string;
};
type Account = {
    id: string;
    scope: string;
    plan: Plan;
    credits: number;
    entries?: {
        id: string;
        delta: number;
        balance_after: number;
        reason: string;
        actor_id: number;
        created_at: string;
    }[];
    source: string;
};
type Usage = {
    settled_units: number;
    reserved_units: number;
    monetary_cost: null;
    quotas?: {
        providers: {
            provider: string;
            allowance: number;
            budget_used: number;
            budget_reserved: number;
            available: number;
        }[];
        projects_aggregate: {
            allowance: number;
            settled: number;
            held: number;
        };
    };
};
type Detail = {
    user: {
        id: number;
        name: string;
        email: string;
        email_verified_at: string | null;
        phone?: string;
        country?: string;
        language?: string;
        account_status: string;
        is_operator?: boolean;
        management_version: number;
        created_at: string;
        last_login_at: string | null;
    };
    custom: Custom;
    memberships: Member[];
    plans: { accounts: Account[]; capabilities: Record<string, boolean> };
    usage: Usage | null;
    scoped_usage?: { workspace: string; usage: Usage }[];
    activity: { id: string; type: string; created_at: string }[];
};
type EntitlementWorkspace = Workspace & {
    tenant_name?: string;
    can_manage_tenant?: boolean;
};

function Entitlement({
    user,
    workspaces,
    catalog,
}: {
    user: number;
    workspaces: EntitlementWorkspace[];
    catalog: Plan[];
}) {
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [operation, setOperation] = useState('assign');
    const [scope, setScope] = useState('installation');
    const t = useT();
    const tenants = Array.from(
        new Map(
            workspaces.map((workspace) => [
                workspace.tenant_id,
                workspace.tenant_name ?? workspace.name,
            ]),
        ),
    );
    return (
        <ActionForm
            action={`/operator/users/${user}/entitlement`}
            label={
                operation === 'assign'
                    ? 'Assign plan'
                    : 'Record manual adjustment'
            }
            onSuccess={() => setKey(crypto.randomUUID())}
            transform={(data) => {
                if (data.scope === 'workspace') {
                    const selected = workspaces.find(
                        (w) => w.id === data.workspace_id,
                    );
                    return { ...data, tenant_id: selected?.tenant_id };
                }
                return data as Record<string, string>;
            }}
        >
            <input name="idempotency_key" type="hidden" value={key} />
            <Select
                name="action"
                label="Operation"
                value={operation}
                onChange={setOperation}
                choices={[
                    ['assign', 'Assign plan'],
                    ['credit', 'Adjust internal credits'],
                ]}
            />
            <Select
                name="scope"
                label="Entitlement scope"
                value={scope}
                onChange={setScope}
                choices={
                    workspaces.length > 0
                        ? [
                              ['installation', 'Installation'],
                              ...(workspaces.some((w) => w.can_manage_tenant)
                                  ? [['tenant', 'Tenant'] as [string, string]]
                                  : []),
                              ['workspace', 'Workspace'],
                          ]
                        : [['installation', 'Installation']]
                }
            />
            {scope === 'workspace' && (
                <Select
                    name="workspace_id"
                    label="Authorized workspace / tenant"
                    choices={workspaces.map((w) => [w.id, w.name])}
                />
            )}
            {scope === 'tenant' && (
                <Select
                    name="tenant_id"
                    label="Tenant"
                    choices={tenants.filter(([id]) =>
                        workspaces.some(
                            (w) => w.tenant_id === id && w.can_manage_tenant,
                        ),
                    )}
                />
            )}
            {operation === 'assign' ? (
                <Select
                    name="plan_id"
                    label="Plan"
                    choices={catalog.map((p) => [p.id, p.name])}
                />
            ) : (
                <>
                    <Field
                        name="delta"
                        label="Internal credits (signed adjustment)"
                        type="number"
                        required
                    />
                    <Field
                        name="reason"
                        label="Reason for credit adjustment (at least 8 characters)"
                        maxLength={240}
                        required
                    />
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Internal credits are neither tokens nor money. This action does not change provider or project token allowances and does not charge a payment method.',
                        )}
                    </p>
                </>
            )}
            {workspaces.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Workspace and organization adjustments require existing access.',
                        'Para ajustar um workspace ou organização, o usuário precisa ter acesso ao escopo primeiro.',
                    )}
                </p>
            )}
        </ActionForm>
    );
}
export default function UserDetail({
    detail,
    workspace,
    workspaces,
    entitlementWorkspaces,
    catalog,
}: {
    detail: Detail;
    workspace?: Workspace;
    workspaces: Workspace[];
    entitlementWorkspaces: EntitlementWorkspace[];
    catalog: Plan[];
}) {
    const translateUi = useT();
    const t = useT();
    const u = detail.user;
    const path = `${root(workspace)}/${u.id}`;
    return (
        <ManagementShell
            title={translateUi('User details')}
            workspace={workspace}
        >
            <section className="surface space-y-4 p-5">
                <h2 className="text-lg font-medium">{u.name}</h2>
                <p>
                    {u.email} ·{' '}
                    {t(u.email_verified_at ? 'Verified' : 'Unverified')}
                </p>
                <dl className="grid grid-cols-2 gap-3 text-sm">
                    <dt>{t('Account status')}</dt>
                    <dd>{t(u.account_status)}</dd>
                    <dt>{t('Created')}</dt>
                    <dd>{u.created_at}</dd>
                    <dt>{t('Last sign-in')}</dt>
                    <dd>{u.last_login_at ?? t('Not recorded')}</dd>
                </dl>
                {!workspace ? (
                    <ActionForm
                        key={`profile:${u.management_version}`}
                        action={`${path}/profile`}
                        method="put"
                    >
                        <Field
                            name="name"
                            label="Name"
                            value={u.name}
                            required
                        />
                        <Field
                            name="email"
                            label="Email address"
                            type="email"
                            value={u.email}
                            required
                        />
                        <PersonalFields personal={u} custom={detail.custom} />
                    </ActionForm>
                ) : (
                    <dl className="space-y-2 text-sm">
                        {detail.custom.definitions.map((f) => (
                            <div key={f.key}>
                                <dt>{f.label}</dt>
                                <dd>
                                    {String(detail.custom.values[f.key] ?? '—')}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </section>
            {!workspace && (
                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">{t('Account access')}</h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Suspension blocks sign-in and future authenticated requests. It preserves records, MFA and historical usage. Workspace suspension affects only that workspace.',
                        )}
                    </p>
                    <ActionForm
                        key={`status:${u.management_version}`}
                        action={`${path}/status`}
                        method="put"
                        label="Update account access"
                        transform={(d) => ({
                            ...d,
                            is_operator: d.is_operator === '1',
                        })}
                    >
                        <input
                            type="hidden"
                            name="management_version"
                            value={u.management_version}
                        />
                        <Select
                            name="account_status"
                            label="Account status"
                            value={u.account_status}
                            choices={[
                                ['active', 'Active'],
                                ['pending', 'Awaiting approval'],
                                ['suspended', 'Suspended'],
                            ]}
                        />
                        <Toggle
                            name="is_operator"
                            label="Installation administrator"
                            checked={u.is_operator}
                        />
                        <Field
                            name="reason"
                            label="Reason (at least 8 characters)"
                            required
                            maxLength={240}
                        />
                    </ActionForm>
                </section>
            )}
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">{t('Workspace memberships')}</h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Only workspaces you are authorized to manage are shown. Roles do not grant installation administration.',
                    )}
                </p>
                {detail.memberships.map((m) => (
                    <p className="text-sm" key={m.workspace_id}>
                        {m.name ?? workspace?.name ?? m.workspace_id} ·{' '}
                        {t(m.role)} · {t(m.access_status)} ·{' '}
                        {t(
                            m.access_scope === 'project'
                                ? 'Project-only association'
                                : 'Workspace browsing',
                        )}
                    </p>
                ))}
                {(workspace || workspaces.length > 0) && (
                    <ActionForm
                        action={`${path}/access`}
                        method="put"
                        label="Update workspace access"
                        transform={(d) => {
                            const selected = workspaces.find(
                                (w) => w.id === d.workspace_id,
                            );
                            return { ...d, tenant_id: selected?.tenant_id };
                        }}
                    >
                        {!workspace && (
                            <Select
                                name="workspace_id"
                                label="Workspace"
                                choices={workspaces.map((w) => [w.id, w.name])}
                            />
                        )}
                        <Select
                            name="role"
                            label="Workspace role"
                            choices={[
                                ['member', 'Member'],
                                ['admin', 'Workspace administrator'],
                            ]}
                        />
                        <Select
                            name="access_scope"
                            label="Workspace association scope"
                            choices={[
                                ['', 'Keep current scope'],
                                ['project', 'Project-only association'],
                                ['full', 'Workspace browsing'],
                            ]}
                        />
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Workspace browsing does not grant participation in every project. Project-only association excludes workspace-wide resources.',
                                'Navegar no workspace não concede participação em todos os projetos. A associação restrita a projetos exclui recursos gerais do workspace.',
                            )}
                        </p>
                        <Select
                            name="access_status"
                            label="Workspace access"
                            choices={[
                                ['active', 'Active'],
                                ['suspended', 'Suspended'],
                            ]}
                        />
                    </ActionForm>
                )}
            </section>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">{t('Plans and usage')}</h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Manual entitlements · No payment received. Unassigned scopes use Free. Existing provider, project and storage quotas remain enforced.',
                    )}
                </p>
                {detail.plans.accounts.map((a) => (
                    <div key={a.id} className="rounded-md border p-3 text-sm">
                        <p>
                            {a.plan.name} · {t('Version')} {a.plan.version}
                        </p>
                        <p className="break-all text-muted-foreground">
                            {a.scope}
                        </p>
                        <p>
                            {t('Internal credits')}: {a.credits}
                        </p>
                        <details className="mt-3">
                            <summary className="cursor-pointer">
                                {t('Credit history (latest 20)')}
                            </summary>
                            <ul className="mt-2 space-y-2">
                                {a.entries?.map((e) => (
                                    <li key={e.id}>
                                        {e.delta > 0 ? '+' : ''}
                                        {e.delta} → {e.balance_after} ·{' '}
                                        {e.reason} · {t('Actor')} {e.actor_id} ·{' '}
                                        {e.created_at}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    </div>
                ))}
                <p className="text-sm text-muted-foreground">
                    {t(
                        workspace
                            ? 'Effective capabilities in this workspace'
                            : 'Installation capabilities; additional workspace restrictions may apply.',
                    )}
                </p>
                <p className="text-sm">
                    {Object.entries(detail.plans.capabilities)
                        .map(
                            ([k, v]) =>
                                `${t(k)}: ${t(v ? 'Allowed' : 'Unavailable')}`,
                        )
                        .join(' · ')}
                </p>
                {(detail.usage
                    ? [
                          {
                              workspace: workspace?.name ?? '',
                              usage: detail.usage,
                          },
                      ]
                    : (detail.scoped_usage ?? [])
                ).map((s, i) => (
                    <div key={i} className="text-sm">
                        <p>{s.workspace}</p>
                        <p>
                            {t(
                                'Shared workspace quotas (not personal credit balances)',
                            )}
                        </p>
                        {s.usage.quotas?.providers.map((p) => (
                            <p key={p.provider}>
                                {p.provider}: {t('Allowance')} {p.allowance} ·{' '}
                                {t('Settled')} {p.budget_used} · {t('Reserved')}{' '}
                                {p.budget_reserved} · {t('Available')}{' '}
                                {p.available}
                            </p>
                        ))}
                        {s.usage.quotas && (
                            <p>
                                {t('Project allowances (aggregate)')}:{' '}
                                {s.usage.quotas.projects_aggregate.allowance} ·{' '}
                                {t('Settled')}{' '}
                                {s.usage.quotas.projects_aggregate.settled} ·{' '}
                                {t('Reserved')}{' '}
                                {s.usage.quotas.projects_aggregate.held}
                            </p>
                        )}
                        <p>
                            {t('Settled accounting units')}:{' '}
                            {s.usage.settled_units} ·{' '}
                            {t('Held reservation units')}:{' '}
                            {s.usage.reserved_units} · {t('Monetary cost')}:{' '}
                            {t('Unknown')}
                        </p>
                    </div>
                ))}
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Reservation units are estimates, not billed tokens. Detailed reconciliation remains in administrator diagnostics. Historical uncertain holds are preserved.',
                    )}
                </p>
                {!workspace && (
                    <Entitlement
                        key={u.id}
                        user={u.id}
                        workspaces={entitlementWorkspaces}
                        catalog={catalog}
                    />
                )}
            </section>
            <section className="surface space-y-3 p-5">
                <h2 className="font-medium">{t('Recent activity')}</h2>
                <ul className="space-y-2 text-sm">
                    {detail.activity.map((e) => (
                        <li key={e.id}>
                            {t(e.type)} · {e.created_at}
                        </li>
                    ))}
                </ul>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Local activity only. No CRM synchronization or external transmission is configured.',
                    )}
                </p>
            </section>
        </ManagementShell>
    );
}
