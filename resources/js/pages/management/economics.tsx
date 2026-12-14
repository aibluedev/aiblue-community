import type { StarterOptions } from '@/credits/free-simulator';
import PricingWizard from './pricing-wizard';
import { operatingModeLabel } from '@/credits/presentation';
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    Select,
    Toggle,
    type Workspace,
} from './shared';
export type Rate = {
    id: string;
    version: number;
    provider: string;
    api: string;
    model: string;
    currency: string;
    prices: Record<string, string | null>;
    response_models: string[];
    input_ceiling: number;
    service_tier: string;
    synthetic: boolean;
    source_reference: string;
    effective_from: string;
    effective_until: string;
};
export type Policy = {
    id: string;
    version: number;
    name: string;
    kind: string;
    debit_enabled: boolean;
    currency: string;
    markup_bps: number;
    rounding: string;
    credit_value_nanos: string;
    max_credits_per_attempt: number;
    account_scope: string;
    waive_free: boolean;
    excluded_costs: string[];
    override_reason: string | null;
    license_reference: string | null;
    effective_from: string;
    effective_until: string;
};
export function amount(n: string | null | undefined) {
    if (n == null) return '';
    const s = n.padStart(10, '0');
    return `${s.slice(0, -9)}.${s.slice(-9)}`;
}
function utc(value: unknown): string {
    return typeof value === 'string' ? `${value}Z` : '';
}
const initialTime = () => new Date().toISOString().slice(0, 16);
const laterTime = () =>
    new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 16);
const dateValue = (v?: string) =>
    v ? new Date(v).toISOString().slice(0, 16) : initialTime();
export const componentLabels: Record<string, string> = {
    input: 'Input per 1M tokens',
    cached_input: 'Cached input per 1M tokens',
    cache_write_5m: '5-minute cache writes per 1M tokens',
    cache_write_1h: '1-hour cache writes per 1M tokens',
    cache_write_unknown: 'Unknown cache TTL per 1M tokens',
    output: 'Output per 1M tokens (includes reasoning)',
    web_search_call: 'Native search per 1,000 billable calls',
    x_posts_fetched: 'X posts per 1,000 fetched items',
    x_users_fetched: 'X profiles per 1,000 fetched items',
    audio_second: 'Transcription per reported audio second',
};
function RateForm({
    previous,
    components,
    apis,
}: {
    previous?: Rate;
    components: string[];
    apis: Record<string, string[]>;
}) {
    const [provider, setProvider] = useState(previous?.provider ?? 'openai');
    const t = useT();
    return (
        <section className="surface space-y-4 p-5">
            <h2 className="font-medium">
                {t(previous ? 'Publish a new rate version' : 'New rate card')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Enter verified prices for the exact API/model. Blank means unknown; zero must be explicit. All times are UTC. No exchange rate is assumed.',
                )}
            </p>
            <ActionForm
                action="/operator/credit-economics/rates"
                label="Publish rate card"
                transform={(d) => ({
                    ...d,
                    synthetic: d.synthetic === '1',
                    effective_from: utc(d.effective_from),
                    effective_until: utc(d.effective_until),
                })}
            >
                {previous && (
                    <input
                        type="hidden"
                        name="previous_id"
                        value={previous.id}
                    />
                )}
                <label className="block space-y-2 text-sm">
                    <span>{t('Provider')}</span>
                    <select
                        className="h-10 w-full rounded-md border bg-background px-3"
                        name="provider"
                        value={provider}
                        onChange={(e) => setProvider(e.target.value)}
                    >
                        {Object.keys(apis).map((p) => (
                            <option key={p}>{p}</option>
                        ))}
                    </select>
                </label>
                <Select
                    key={provider}
                    name="api"
                    label="Exact API"
                    value={previous?.api ?? apis[provider][0]}
                    choices={apis[provider].map((a) => [a, a])}
                />
                <Field
                    name="model"
                    label="Exact API model ID"
                    value={previous?.model}
                    required
                    maxLength={160}
                />
                <Field
                    name="currency"
                    label="Currency (e.g. USD; no automatic conversion)"
                    value={previous?.currency ?? 'USD'}
                    required
                    maxLength={3}
                />
                <Field
                    name="input_ceiling"
                    label="Maximum input covered by this rate"
                    type="number"
                    value={previous?.input_ceiling ?? 0}
                    required
                />
                <Select
                    name="service_tier"
                    label="Covered service tier"
                    value={previous?.service_tier ?? 'standard'}
                    choices={[
                        'standard',
                        'default',
                        'priority',
                        'flex',
                        'auto',
                    ].map((s) => [s, s])}
                />
                <div className="grid gap-4 sm:grid-cols-2">
                    {components.map((c) => (
                        <Field
                            key={c}
                            name={`prices[${c}]`}
                            label={componentLabels[c] ?? c}
                            value={amount(previous?.prices[c])}
                            maxLength={22}
                        />
                    ))}
                </div>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Reasoning and modality breakdowns are subsets of reported totals. Uniform token prices must cover the reported modalities; do not add them again. This is configured covered cost, not a provider invoice.',
                    )}
                </p>
                <Field
                    name="source_reference"
                    label="Official source reference (or synthetic fixture description)"
                    value={previous?.source_reference}
                    required
                    maxLength={500}
                />
                <Toggle
                    name="source_verified"
                    label={t(
                        'I checked the official source for the exact model, API and service tier.',
                        'Conferi a fonte oficial para o modelo, a API e o nível de serviço exatos.',
                    )}
                />
                <Toggle
                    name="synthetic"
                    label="Synthetic fixture only; cannot price a live execution"
                    checked={previous?.synthetic ?? false}
                />
                <label className="block space-y-2 text-sm">
                    <span>
                        {t(
                            'Accepted response model IDs (one per line; blank uses requested ID)',
                        )}
                    </span>
                    <textarea
                        className="min-h-20 w-full rounded-md border bg-background p-3"
                        name="response_models_text"
                        defaultValue={
                            previous?.response_models.join('\n') ?? ''
                        }
                    />
                </label>
                <Field
                    name="effective_from"
                    label="Effective from (UTC)"
                    type="datetime-local"
                    value={dateValue(previous?.effective_from)}
                    required
                />
                <Field
                    name="effective_until"
                    label="Effective until / review deadline (UTC)"
                    type="datetime-local"
                    value={
                        previous
                            ? dateValue(previous.effective_until)
                            : laterTime()
                    }
                    required
                />
            </ActionForm>
        </section>
    );
}
const excludedCostLabels: Record<string, string> = {
    infrastructure: 'Infrastructure',
    taxes: 'Taxes',
    payment_fees: 'Payment fees',
    storage: 'Storage',
    native_search_fees: 'Native search fees',
    unreported_modalities: 'Unreported modalities',
    support: 'Support',
};
function PolicyForm({
    previous,
    excluded,
}: {
    previous?: Policy;
    excluded: string[];
}) {
    const t = useT();
    return (
        <section className="surface space-y-4 p-5">
            <h2 className="font-medium">
                {t(
                    previous
                        ? 'Publish a new pricing policy version'
                        : 'New pricing policy',
                )}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    '300% markup means cost 1 → sale reference 4. It is not a guaranteed net margin. Credits, customer payments and Core license rights remain separate.',
                )}
            </p>
            <ActionForm
                action="/operator/credit-economics/policies"
                label="Publish pricing policy"
                transform={(d) => ({
                    ...d,
                    debit_enabled: d.debit_enabled === '1',
                    waive_free: d.waive_free === '1',
                    authorized: d.authorized === '1',
                    effective_from: utc(d.effective_from),
                    effective_until: utc(d.effective_until),
                })}
            >
                {previous && (
                    <input
                        type="hidden"
                        name="previous_id"
                        value={previous.id}
                    />
                )}
                <Field
                    name="name"
                    label="Policy name"
                    value={previous?.name}
                    required
                    maxLength={100}
                />
                <Select
                    name="kind"
                    label="Operating mode"
                    value={previous?.kind ?? 'byok'}
                    choices={[
                        ['byok', 'Community / self-hosted BYOK'],
                        [
                            'licensed_hosted',
                            'Licensed aiBlue-operated commercial policy',
                        ],
                        ['custom_hosted', 'Explicit custom hosted policy'],
                    ]}
                />
                <Toggle
                    name="debit_enabled"
                    label="Explicitly debit internal credits for covered usage"
                    checked={previous?.debit_enabled}
                />
                <Field
                    name="currency"
                    label="Currency (e.g. USD; no automatic conversion)"
                    value={previous?.currency ?? 'USD'}
                    required
                    maxLength={3}
                />
                <Field
                    name="markup_percent"
                    label="Markup over covered variable cost (%)"
                    value={previous ? String(previous.markup_bps / 100) : '300'}
                    required
                />
                <Field
                    name="credit_value"
                    label="Pricing reference value per internal credit"
                    value={previous ? amount(previous.credit_value_nanos) : ''}
                    required
                />
                <Select
                    name="rounding"
                    label="Cost/sale rounding to currency nanounits"
                    value={previous?.rounding ?? 'ceil'}
                    choices={[
                        ['ceil', 'Round up'],
                        ['half_up', 'Half up'],
                    ]}
                />
                <p className="text-sm text-muted-foreground">
                    {t(
                        'The final credit debit always rounds up to an integer, once per provider attempt. Available balance excludes held reservations.',
                    )}
                </p>
                <Field
                    name="max_credits_per_attempt"
                    label="Maximum credits per provider attempt"
                    type="number"
                    value={previous?.max_credits_per_attempt ?? 0}
                    required
                />
                <Select
                    name="account_scope"
                    label="Explicit funding wallet scope"
                    value={previous?.account_scope ?? 'workspace'}
                    choices={[
                        ['workspace', 'Workspace'],
                        ['tenant', 'Tenant'],
                        ['installation', 'Installation'],
                    ]}
                />
                <Toggle
                    name="waive_free"
                    label="Subsidize Free assignments: report cost but debit zero credits"
                    checked={previous?.waive_free}
                />
                <fieldset className="space-y-3 rounded-md border p-4">
                    <legend className="px-2 text-sm">
                        {t('Excluded costs (do not claim these are covered)')}
                    </legend>
                    {excluded.map((c) => (
                        <Toggle
                            key={c}
                            name={`excluded[${c}]`}
                            label={excludedCostLabels[c] ?? c}
                            checked={
                                previous?.excluded_costs.includes(c) ??
                                [
                                    'infrastructure',
                                    'taxes',
                                    'payment_fees',
                                    'storage',
                                    'support',
                                ].includes(c)
                            }
                        />
                    ))}
                </fieldset>
                <Field
                    name="override_reason"
                    label="Reason for an explicit non-licensed pricing override"
                    value={previous?.override_reason}
                    maxLength={500}
                />
                <Field
                    name="license_reference"
                    label="Operator license reference (does not activate Core)"
                    value={previous?.license_reference}
                    maxLength={240}
                />
                <Field
                    name="effective_from"
                    label="Effective from (UTC)"
                    type="datetime-local"
                    value={dateValue(previous?.effective_from)}
                    required
                />
                <Field
                    name="effective_until"
                    label="Effective until / review deadline (UTC)"
                    type="datetime-local"
                    value={
                        previous
                            ? dateValue(previous.effective_until)
                            : laterTime()
                    }
                    required
                />
                <Toggle
                    name="authorized"
                    label="I authorize this explicit pricing policy; provider spending still requires its existing separate authorization"
                />
            </ActionForm>
        </section>
    );
}
export default function Economics({
    rates,
    policies,
    components,
    excluded_costs,
    apis,
    workspaces,
    publicChat,
    pricingSources,
}: {
    rates: Rate[];
    policies: Policy[];
    components: string[];
    excluded_costs: string[];
    apis: Record<string, string[]>;
    workspaces: Workspace[];
    publicChat: StarterOptions;
    pricingSources: Record<string, string>;
}) {
    const translateUi = useT();
    const t = useT();
    const [rate, setRate] = useState<Rate>();
    const [policy, setPolicy] = useState<Policy>();
    return (
        <ManagementShell title={translateUi('AI costs', 'Custos de IA')}>
            <p className="page-description">
                {t(
                    'Unconfigured workspaces remain BYOK without automatic credit debit. Publishing a table does not activate it, charge a customer or grant a Core license.',
                )}
            </p>
            <PricingWizard
                options={publicChat}
                sources={pricingSources}
                policies={policies}
            />
            <details
                id="advanced-configuration"
                className="surface space-y-3 p-4 sm:p-6"
            >
                <summary className="cursor-pointer font-semibold">
                    {t('Advanced Configuration', 'Configuração avançada')}
                </summary>
                <div className="space-y-4">
                    <section className="surface space-y-3 p-5">
                        <h2 className="font-medium">
                            {t('Workspace policy and accounting')}
                        </h2>
                        {workspaces.map((w) => (
                            <p key={w.id}>
                                <Link
                                    className="underline"
                                    href={`/tenants/${w.tenant_id}/workspaces/${w.id}/administration/credit-economics`}
                                >
                                    {w.name}
                                </Link>
                            </p>
                        ))}
                    </section>
                    <section className="surface space-y-3 p-5">
                        <h2 className="font-medium">
                            {t('Immutable rate versions')}
                        </h2>
                        {rates.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'No provider price has been configured. Missing or expired prices cannot authorize credit debit.',
                                )}
                            </p>
                        )}
                        {rates.map((r) => (
                            <div
                                key={r.id}
                                className="flex flex-wrap items-center justify-between gap-3 border-b py-3 text-sm"
                            >
                                <div>
                                    <p>
                                        {r.provider} · {r.model} · {r.api} ·{' '}
                                        {r.currency} · v{r.version}
                                    </p>
                                    <p className="text-muted-foreground">
                                        {r.effective_from} → {r.effective_until}{' '}
                                        ·{' '}
                                        {t(
                                            r.synthetic
                                                ? 'Synthetic'
                                                : 'Operator configured',
                                        )}
                                    </p>
                                </div>
                                <Button
                                    variant="outline"
                                    type="button"
                                    onClick={() => setRate(r)}
                                >
                                    {t('New version')}
                                </Button>
                            </div>
                        ))}
                        <Button
                            variant="ghost"
                            type="button"
                            onClick={() => setRate(undefined)}
                        >
                            {t('New rate card')}
                        </Button>
                    </section>
                    <RateForm
                        key={`rate:${rate?.id ?? 'new'}`}
                        previous={rate}
                        components={components}
                        apis={apis}
                    />
                    <section className="surface space-y-3 p-5">
                        <h2 className="font-medium">
                            {t('Immutable pricing policies')}
                        </h2>
                        {policies.map((p) => (
                            <div
                                key={p.id}
                                className="flex flex-wrap items-center justify-between gap-3 border-b py-3 text-sm"
                            >
                                <p>
                                    {p.name} · v{p.version} · {p.currency} ·{' '}
                                    {t(operatingModeLabel(p.kind))} ·{' '}
                                    {p.markup_bps / 100}%
                                </p>
                                <Button
                                    variant="outline"
                                    type="button"
                                    onClick={() => setPolicy(p)}
                                >
                                    {t('New version')}
                                </Button>
                            </div>
                        ))}
                        <Button
                            variant="ghost"
                            type="button"
                            onClick={() => setPolicy(undefined)}
                        >
                            {t('New pricing policy')}
                        </Button>
                    </section>
                    <PolicyForm
                        key={`policy:${policy?.id ?? 'new'}`}
                        previous={policy}
                        excluded={excluded_costs}
                    />
                </div>
            </details>
        </ManagementShell>
    );
}
