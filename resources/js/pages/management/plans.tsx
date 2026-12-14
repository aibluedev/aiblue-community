import { useT } from '@/platform/i18n';
import {
    ActionForm,
    capabilities,
    Field,
    ManagementShell,
    Toggle,
    type Plan,
} from './shared';
export function PlanEditor({ plan }: { plan?: Plan }) {
    const t = useT();
    return (
        <section className="surface space-y-4 p-5">
            <h2 className="font-medium">{plan?.name ?? t('New plan')}</h2>
            {plan?.is_free ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Free includes basic Community capabilities. Existing budgets and access permissions still apply.',
                    )}
                </p>
            ) : (
                <ActionForm
                    action="/operator/plans"
                    resetOnSuccess={!plan}
                    label="Save plan"
                    transform={(d) => ({
                        ...d,
                        manual_paid: d.manual_paid === '1',
                        capabilities: Object.fromEntries(
                            capabilities.map((c) => [
                                c,
                                (d.capabilities as Record<string, string>)[
                                    c
                                ] === '1',
                            ]),
                        ),
                    })}
                >
                    {plan && (
                        <>
                            <input type="hidden" name="id" value={plan.id} />
                            <input
                                type="hidden"
                                name="version"
                                value={plan.version}
                            />
                        </>
                    )}
                    <Field
                        name="name"
                        label="Plan name"
                        value={plan?.name}
                        required
                        maxLength={80}
                    />
                    <Toggle
                        name="manual_paid"
                        label="Manual paid entitlement (no payment received)"
                        checked={plan?.manual_paid}
                    />
                    {capabilities.map((c) => (
                        <Toggle
                            key={c}
                            name={`capabilities[${c}]`}
                            label={`Allow ${c}`}
                            checked={plan?.capabilities[c] ?? true}
                        />
                    ))}
                </ActionForm>
            )}
        </section>
    );
}
export default function Plans({ catalog }: { catalog: Plan[] }) {
    const translateUi = useT();
    const t = useT();
    return (
        <ManagementShell title={translateUi('Plans and entitlements')}>
            <p className="page-description">
                {t(
                    'Plans do not grant roles or workspace membership. Assignments are explicit, scoped and versioned. No checkout or payment collection is enabled.',
                )}
            </p>
            {catalog.map((p) => (
                <PlanEditor key={`${p.id}:${p.version}`} plan={p} />
            ))}
            <PlanEditor />
        </ManagementShell>
    );
}
