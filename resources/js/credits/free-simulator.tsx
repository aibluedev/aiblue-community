import { useEffect, useId, useState } from 'react';
import type { StarterReadiness } from './public-starter';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useT } from '@/platform/i18n';

export type StarterOptions = {
    version: number;
    registration: string;
    selection: string | null;
    credits: number | null;
    projects: { id: string; label: string; readiness?: StarterReadiness }[];
    default_plan?: { id: string; name: string; version: number };
    readiness?: StarterReadiness;
    paid_offer?: { state: 'manual_only'; reason: string };
};

export type EstimateModel = {
    provider: string;
    api: string;
    id: string;
    tools: boolean;
    web_search: boolean;
    context_tokens: number | null;
    max_output_tokens: number | null;
};
type PricedModel = EstimateModel & {
    currency: string;
    policy_name: string;
    policy_kind: string;
    policy_version: number;
    rounding: string;
    max_credits_per_attempt: number;
    excluded_costs: string[];
    rate_version: number | null;
    draft: boolean;
    rate_source: string | null;
    rate_verified_at: string | null;
    rate_effective_until: string;
    synthetic: boolean;
    credits_per_message: number;
    reservation_credits: number;
    estimated_messages: number | null;
    expected_messages_per_user: number;
    credit_reference: string;
    provider_per_message: string;
    sale_reference_per_message: string;
    provider_per_user: string;
};
export type Estimate = {
    models: (PricedModel | (EstimateModel & { warning: string }))[];
    recommendation: number | null;
    exposure: {
        currency: string;
        per_user: string;
        cohorts: { signups: number; provider_cost: string }[];
    } | null;
};

export const baselineAssumptions = {
    input_tokens: '1000',
    output_tokens: '150',
    cached_tokens: '0',
    web_calls: '0',
    messages_per_conversation: '6',
    conversations: '3',
    monthly_signups: '1000',
    max_subsidy: '',
};

export type RatePreview = {
    policy_id: string;
    provider: string;
    api: string;
    model: string;
    currency: string;
    input_ceiling: string;
    service_tier: string;
    effective_from: string;
    effective_until: string;
    prices: Record<string, string>;
};

export function getEstimate(
    project: string,
    credits: string,
    assumptions: typeof baselineAssumptions,
    signal: AbortSignal,
    draft?: RatePreview,
) {
    return api<Estimate>(
        '/operator/credit-economics/free-estimate',
        { ...assumptions, project, credits: credits || '0', draft },
        undefined,
        signal,
    );
}

const warnings: Record<string, [string, string]> = {
    credit_policy_not_bound: [
        'No eligible workspace policy is bound.',
        'Nenhuma política elegível está vinculada ao workspace.',
    ],
    credit_policy_not_effective: [
        'The workspace policy is expired or has not started.',
        'A política do workspace expirou ou ainda não entrou em vigor.',
    ],
    credit_rate_missing_or_stale: [
        'No current rate for this model, API and currency.',
        'Não há tarifa vigente para este modelo, API e moeda.',
    ],
    credit_rate_components_missing: [
        'The required rates for admission are incomplete.',
        'Faltam tarifas exigidas para admitir a tentativa.',
    ],
    credit_synthetic_rate_not_for_live_execution: [
        'The rate is restricted to isolated tests.',
        'A tarifa é restrita a testes isolados.',
    ],
    credit_policy_not_bounded: [
        'Free needs metered, workspace-scoped credits and a per-attempt ceiling.',
        'O Free exige créditos debitáveis no workspace e um limite por tentativa.',
    ],
    estimate_model_limit: [
        'The token assumptions exceed this model’s configured limits.',
        'Os tokens informados excedem os limites configurados deste modelo.',
    ],
    estimate_search_not_covered: [
        'Search is disabled or its provider cost is outside the policy.',
        'A busca está desativada ou seu custo está fora da política.',
    ],
    estimate_attempt_ceiling: [
        'This attempt would exceed the policy ceiling.',
        'Esta tentativa excederia o teto da política.',
    ],
};

const fieldLabels: Record<keyof typeof baselineAssumptions, [string, string]> =
    {
        input_tokens: [
            'Input tokens per message',
            'Tokens de entrada por mensagem',
        ],
        output_tokens: [
            'Output tokens per message',
            'Tokens de saída por mensagem',
        ],
        cached_tokens: [
            'Cached tokens included in the input',
            'Tokens em cache dentro da entrada',
        ],
        web_calls: [
            'Native searches per message (0 or 1)',
            'Buscas nativas por mensagem (0 ou 1)',
        ],
        messages_per_conversation: [
            'Messages per conversation',
            'Mensagens por conversa',
        ],
        conversations: [
            'Conversations per Free user',
            'Conversas por usuário Free',
        ],
        monthly_signups: [
            'Expected monthly signups',
            'Cadastros mensais esperados',
        ],
        max_subsidy: [
            'Optional provider budget per user',
            'Orçamento opcional de provedor por usuário',
        ],
    };

export default function FreeCreditSimulator({
    project,
    credits,
    onCredits,
    draft,
}: {
    project: string;
    credits: string;
    onCredits: (credits: string) => void;
    draft?: RatePreview;
}) {
    const t = useT();
    const title = useId();
    const [assumptions, setAssumptions] = useState(baselineAssumptions);
    const [result, setResult] = useState<Estimate | null>(null);
    const [state, setState] = useState<'idle' | 'loading' | 'error'>('idle');

    useEffect(() => {
        if (!project) return;
        const request = new AbortController();
        const timer = window.setTimeout(() => {
            setState('loading');
            getEstimate(
                project,
                credits || '100',
                assumptions,
                request.signal,
                draft,
            )
                .then((data) => {
                    if (!request.signal.aborted) {
                        setResult(data);
                        setState('idle');
                    }
                })
                .catch(() => {
                    if (!request.signal.aborted) {
                        setResult(null);
                        setState('error');
                    }
                });
        }, 280);
        return () => {
            window.clearTimeout(timer);
            request.abort();
        };
    }, [project, credits, assumptions, draft]);

    if (!project) {
        return (
            <p className="text-sm text-muted-foreground">
                {t(
                    'Choose a starter project to estimate credits.',
                    'Escolha um projeto inicial para simular os créditos.',
                )}
            </p>
        );
    }

    return (
        <section
            aria-labelledby={title}
            className="min-w-0 space-y-4 rounded-xl border bg-background/60 p-4 sm:p-5"
        >
            <h3 id={title} className="font-semibold">
                {t('Free credit simulator', 'Simulador de créditos Free')}
            </h3>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Estimates use the bound rates and the platform’s rounding and reservation rules. Starter messages have no customer charge. Provider bills and subscriptions are separate.',
                    'As estimativas usam as tarifas vinculadas e as regras de arredondamento e reserva da plataforma. As mensagens iniciais são gratuitas para o cliente. Faturas de provedor e assinaturas são separadas.',
                )}
            </p>
            {!credits && (
                <p className="text-sm font-medium">
                    {t(
                        'Example with 100 credits. Choose an allowance before saving.',
                        'Exemplo com 100 créditos. Escolha uma franquia antes de salvar.',
                    )}
                </p>
            )}
            <details className="space-y-3">
                <summary className="cursor-pointer font-medium">
                    {t(
                        'Edit usage and budget assumptions',
                        'Ajustar premissas de uso e orçamento',
                    )}
                </summary>
                <div className="grid gap-3 sm:grid-cols-2">
                    {(
                        Object.keys(fieldLabels) as (keyof typeof fieldLabels)[]
                    ).map((field) => (
                        <label key={field} className="space-y-1 text-sm">
                            <span>{t(...fieldLabels[field])}</span>
                            <Input
                                type={
                                    field === 'max_subsidy' ? 'text' : 'number'
                                }
                                inputMode={
                                    field === 'max_subsidy'
                                        ? 'decimal'
                                        : 'numeric'
                                }
                                min={0}
                                value={assumptions[field]}
                                onChange={(e) =>
                                    setAssumptions({
                                        ...assumptions,
                                        [field]: e.target.value.replace(
                                            ',',
                                            '.',
                                        ),
                                    })
                                }
                            />
                        </label>
                    ))}
                </div>
                <p className="text-xs text-muted-foreground">
                    {t(
                        'Budget is in the bound policy currency. These are text-message estimates with reasoning counted in output, before unmodeled fees or taxes.',
                        'O orçamento usa a moeda da política vinculada. São estimativas de mensagens de texto com raciocínio incluído na saída, antes de taxas e impostos fora da simulação.',
                    )}
                </p>
            </details>
            <div
                aria-live="polite"
                aria-busy={state === 'loading'}
                className="space-y-3"
            >
                {state === 'loading' && (
                    <p className="text-sm">
                        {t('Calculating…', 'Calculando…')}
                    </p>
                )}
                {state === 'error' && (
                    <p className="text-sm text-destructive">
                        {t(
                            'Could not estimate. Check the values and project authorization.',
                            'Não foi possível calcular. Verifique os valores e a autorização do projeto.',
                        )}
                    </p>
                )}
                {state === 'idle' && result?.models.length === 0 && (
                    <p>
                        {t(
                            'This project has no verified, enabled Chat model.',
                            'Este projeto não tem um modelo de Chat verificado e habilitado.',
                        )}
                    </p>
                )}
                {state === 'idle' &&
                    result?.models.map((row) => {
                        const key = `${row.provider}:${row.api}:${row.id}`;
                        if ('warning' in row) {
                            const warning = warnings[row.warning] ?? [
                                'Missing rate data for this usage.',
                                'Faltam tarifas para este uso.',
                            ];
                            return (
                                <p
                                    key={key}
                                    className="rounded-lg border p-3 text-sm break-words"
                                >
                                    <strong>{row.id}</strong> · {t(...warning)}
                                </p>
                            );
                        }
                        const money = (n: string) =>
                            `${row.currency} ${n.replace(/0+$/, '').replace(/\.$/, '') || '0'}`;
                        return (
                            <div
                                key={key}
                                className="min-w-0 rounded-lg border p-3 text-sm"
                            >
                                <p className="font-semibold break-words">
                                    {row.id} · {row.provider}
                                </p>
                                <dl className="mt-2 grid gap-2 sm:grid-cols-2">
                                    <div>
                                        <dt>
                                            {t(
                                                'Credit allowance reference',
                                                'Valor de referência da franquia',
                                            )}
                                        </dt>
                                        <dd>{money(row.credit_reference)}</dd>
                                    </div>
                                    <div>
                                        <dt>
                                            {t(
                                                'Estimated available messages',
                                                'Mensagens estimadas com a franquia',
                                            )}
                                        </dt>
                                        <dd>
                                            {row.estimated_messages ??
                                                t(
                                                    'No per-message debit under these assumptions',
                                                    'Sem débito por mensagem nestas premissas',
                                                )}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt>
                                            {t(
                                                'Credits per message / held per attempt',
                                                'Créditos por mensagem / reserva por tentativa',
                                            )}
                                        </dt>
                                        <dd>
                                            {row.credits_per_message} /{' '}
                                            {row.reservation_credits}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt>
                                            {t(
                                                'Provider per message',
                                                'Provedor por mensagem',
                                            )}
                                        </dt>
                                        <dd>
                                            {money(row.provider_per_message)}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt>
                                            {t(
                                                'Commercial reference per message',
                                                'Referência comercial por mensagem',
                                            )}
                                        </dt>
                                        <dd>
                                            {money(
                                                row.sale_reference_per_message,
                                            )}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt>
                                            {t(
                                                'Operator subsidy per Free user',
                                                'Subsídio do operador por usuário Free',
                                            )}
                                        </dt>
                                        <dd>
                                            {money(row.provider_per_user)} ·{' '}
                                            {row.expected_messages_per_user}{' '}
                                            {t('messages', 'mensagens')}
                                        </dd>
                                    </div>
                                </dl>
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {row.policy_name} v{row.policy_version} ·{' '}
                                    {row.policy_kind} ·{' '}
                                    {t('Attempt ceiling', 'Teto por tentativa')}{' '}
                                    {row.max_credits_per_attempt} ·{' '}
                                    {row.draft
                                        ? t(
                                              'Unpublished draft rate',
                                              'Rascunho de tarifa sem publicação',
                                          )
                                        : `${t('Rate', 'Tarifa')} v${row.rate_version}`}
                                    {row.synthetic &&
                                        ` · ${t('Synthetic fixture', 'Cenário sintético')}`}
                                </p>
                                {row.rate_verified_at && (
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {t('Configured at', 'Configurada em')}{' '}
                                        {new Date(
                                            row.rate_verified_at,
                                        ).toLocaleString()}
                                    </p>
                                )}
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {t('Review due', 'Revisar até')}{' '}
                                    {new Date(
                                        row.rate_effective_until,
                                    ).toLocaleString()}
                                </p>
                                {row.excluded_costs.length > 0 && (
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {t(
                                            'Policy exclusions',
                                            'Exclusões da política',
                                        )}
                                        :{' '}
                                        {row.excluded_costs
                                            .map((cost) =>
                                                t(cost.replaceAll('_', ' ')),
                                            )
                                            .join(', ')}
                                    </p>
                                )}
                            </div>
                        );
                    })}
                {state === 'idle' && result?.exposure && (
                    <div className="space-y-2 rounded-lg border p-3 text-sm">
                        <p className="font-semibold">
                            {t(
                                'Estimated monthly provider exposure',
                                'Exposição mensal estimada ao provedor',
                            )}
                        </p>
                        <dl className="grid gap-2 sm:grid-cols-2">
                            {result.exposure.cohorts.map(
                                ({ signups, provider_cost }) => (
                                    <div key={signups}>
                                        <dt>
                                            {new Intl.NumberFormat().format(
                                                signups,
                                            )}{' '}
                                            {t('signups', 'cadastros')}
                                        </dt>
                                        <dd>
                                            {result.exposure?.currency}{' '}
                                            {provider_cost
                                                .replace(/0+$/, '')
                                                .replace(/\.$/, '')}
                                        </dd>
                                    </div>
                                ),
                            )}
                        </dl>
                    </div>
                )}
                {state === 'idle' && result?.recommendation != null && (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onCredits(String(result.recommendation))}
                    >
                        {t(
                            'Use suggested credits',
                            'Usar sugestão de créditos',
                        )}{' '}
                        · {result.recommendation}
                    </Button>
                )}
            </div>
        </section>
    );
}
