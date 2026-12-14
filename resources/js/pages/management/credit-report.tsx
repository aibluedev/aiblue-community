import { operatingModeLabel } from '@/credits/presentation';
import { Link } from '@inertiajs/react';
import { useT } from '@/platform/i18n';
import { ActivityList, type Activity } from '@/pages/settings/usage';
import {
    ActionForm,
    Field,
    ManagementShell,
    Select,
    Toggle,
    type Workspace,
} from './shared';
import type { Policy } from './economics';
type Pending = {
    id: string;
    execution_id: string;
    run_id: string | null;
    attempt_id: string | null;
    reserved: number;
    reason: string;
    receipt: {
        id: string;
        basis: string;
        reference: string | null;
        normalized: {
            input_tokens: number | null;
            output_tokens: number | null;
            reasoning_tokens: number | null;
            cached_tokens: number | null;
        };
        quote: { status: string; issues: string[] };
    } | null;
};
export default function CreditReport({
    report,
    workspace,
    policies,
}: {
    workspace: Workspace;
    policies: Policy[];
    report: {
        period: { start: string; end: string };
        binding: { version: number; policy_id: string | null };
        totals: {
            currency: string;
            provider: string;
            api: string;
            model: string;
            covered_cost: string;
            sale_value: string;
            covered_contribution: string | null;
            charged_value: string;
            mode: string;
            synthetic: boolean;
            charged_credits: number;
            settlements: number;
        }[];
        pending: Pending[];
        activity: Activity[];
    };
}) {
    const translateUi = useT();
    const t = useT();
    const path = `/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/administration/credit-economics`;
    return (
        <ManagementShell
            title={translateUi('Credit accounting')}
            workspace={workspace}
        >
            <Link
                className="text-sm underline"
                href="/operator/credit-economics"
            >
                {t('Manage rate cards and pricing policies')}
            </Link>
            <p className="page-description">
                {t(
                    'Provider cost is calculated from frozen rates and reported usage. Sale values are references, not customer payments or guaranteed net margin.',
                )}
            </p>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">
                    {t('Explicit workspace policy')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Selecting BYOK disables automatic debit only for subsequent executions. Existing reservations and frozen policies are preserved.',
                    )}
                </p>
                <ActionForm
                    key={report.binding.version}
                    action={`${path}/policy`}
                    method="put"
                    label="Apply to subsequent executions"
                >
                    <input
                        type="hidden"
                        name="version"
                        value={report.binding.version}
                    />
                    <Select
                        name="policy_id"
                        label="Pricing policy"
                        value={report.binding.policy_id ?? ''}
                        choices={[
                            ['', 'BYOK · no automatic debit'],
                            ...policies.map(
                                (p) =>
                                    [
                                        p.id,
                                        `${p.name} · v${p.version} · ${p.currency}`,
                                    ] as [string, string],
                            ),
                        ]}
                    />
                    <Toggle
                        name="authorized"
                        label="I explicitly authorize this workspace policy selection"
                    />
                </ActionForm>
            </section>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">
                    {t('Period cost and credit references')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {report.period.start} → {report.period.end} · UTC
                </p>
                {report.totals.length === 0 && (
                    <p>
                        {t(
                            'No priced settlements in this period. Unknown cost is not zero.',
                        )}
                    </p>
                )}
                {report.totals.map((r, i) => (
                    <dl
                        className="grid grid-cols-2 gap-2 rounded-md border p-4 text-sm"
                        key={i}
                    >
                        <dt>{t('Currency')}</dt>
                        <dd>
                            {r.provider} · {r.model} · {r.api} · {r.currency} ·{' '}
                            {t(operatingModeLabel(r.mode))} ·{' '}
                            {t(
                                r.synthetic
                                    ? 'Synthetic'
                                    : 'Operator configured',
                            )}
                        </dd>
                        <dt>{t('Covered variable cost')}</dt>
                        <dd>{r.covered_cost}</dd>
                        <dt>{t('Priced sale reference')}</dt>
                        <dd>{r.sale_value}</dd>
                        <dt>
                            {t(
                                'Consumed credit reference value (not payments)',
                            )}
                        </dt>
                        <dd>{r.charged_value}</dd>
                        <dt>{t('Reference contribution (not net margin)')}</dt>
                        <dd>
                            {r.covered_contribution ??
                                t('Not applicable to BYOK')}
                        </dd>
                        <dt>{t('Credits used')}</dt>
                        <dd>{r.charged_credits}</dd>
                    </dl>
                ))}
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Customer payments: unverified. Infrastructure, taxes, payment fees and other excluded costs are not inferred. No currency conversion is performed.',
                    )}
                </p>
            </section>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">
                    {t('Unresolved credit accounting')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'These are new credit-engine records. Historical uncertain token reservations remain separate and untouched. Never regenerate to discover an earlier outcome.',
                    )}
                </p>
                {report.pending.length === 0 && (
                    <p>{t('No unresolved credit-engine records.')}</p>
                )}
                {report.pending.map((p) => (
                    <details key={p.id} className="rounded-md border p-4">
                        <summary className="cursor-pointer text-sm">
                            {t(p.reason)} · {t('Held')}: {p.reserved}
                        </summary>
                        {p.receipt && (
                            <div className="mt-3 space-y-2 text-sm">
                                <p>
                                    {t('Input')}:{' '}
                                    {p.receipt.normalized.input_tokens ??
                                        t('Unknown')}{' '}
                                    · {t('Output')}:{' '}
                                    {p.receipt.normalized.output_tokens ??
                                        t('Unknown')}
                                </p>
                                <p>
                                    {t('Cache')}:{' '}
                                    {p.receipt.normalized.cached_tokens ??
                                        t('Unknown')}{' '}
                                    · {t('Reasoning subset')}:{' '}
                                    {p.receipt.normalized.reasoning_tokens ??
                                        t('Unknown')}
                                </p>
                                <ul>
                                    {p.receipt.quote.issues.map((i) => (
                                        <li key={i}>{i}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {p.run_id && p.attempt_id && (
                            <div className="mt-4">
                                <ActionForm
                                    action={`${path}/executions/${p.execution_id}/review`}
                                    label="Review receipt without regeneration"
                                >
                                    <input
                                        type="hidden"
                                        name="attempt_id"
                                        value={p.attempt_id}
                                    />
                                    <label className="block space-y-2 text-sm">
                                        <span>
                                            {t(
                                                'Provider usage receipt (numeric metadata only)',
                                            )}
                                        </span>
                                        <textarea
                                            name="usage_receipt"
                                            className="min-h-32 w-full rounded-md border bg-background p-3 font-mono"
                                            maxLength={20000}
                                            required
                                        />
                                    </label>
                                    <Field
                                        name="reference"
                                        label="Reliable receipt reference (required)"
                                        required
                                        maxLength={240}
                                    />
                                    <Toggle
                                        name="confirmed"
                                        label="I have reliable receipt evidence; this does not authorize inventing missing usage"
                                    />
                                </ActionForm>
                            </div>
                        )}
                    </details>
                ))}
            </section>
            <section className="surface space-y-3 p-5">
                <h2 className="font-medium">{t('Recent activity')}</h2>
                <ActivityList items={report.activity} />
            </section>
        </ManagementShell>
    );
}
