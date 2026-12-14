import { api } from '@/ai/api';
import { ChartNoAxesColumnIncreasing } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useLocale, useT } from '@/platform/i18n';

export type AutoTask = 'direct' | 'evidence_comparison';

type Source = { reference: string; retrieved_at?: string };
type Step = {
    ordinal: number;
    kind: string;
    demand?: string;
    route?: string;
    reason: string;
    state: string;
    duration_ms?: number;
    estimate_nanos?: number;
    settled_nanos?: number;
    uncertain_nanos?: number;
    reserved_tokens?: number;
    sources: Source[];
    usage?: { total_tokens?: number; queries?: number };
};
export type AutoExecution = {
    trace: {
        demand: string;
        funding: string;
        state: string;
        budget_nanos: number;
        steps: Step[];
    };
    result: { answer: string; reason?: string; sources: Source[] } | null;
};

export async function followAuto(
    url: string,
    update: (execution: AutoExecution) => void,
    signal: AbortSignal,
) {
    for (let attempt = 0; attempt < 60 && !signal.aborted; attempt++) {
        const execution = await api<AutoExecution>(
            url,
            undefined,
            undefined,
            signal,
        );
        update(execution);
        const { state } = execution.trace;
        if (
            [
                'complete',
                'bounded',
                'failed',
                'cancelled',
                'reconciling',
                'stopped',
            ].includes(state)
        )
            return;
        if (['completed', 'settled', 'planned'].includes(state)) {
            await api(`${url}/advance`, {}, undefined, signal);
        }
        await new Promise((resolve) => setTimeout(resolve, 1200));
    }
}

const states: Record<string, [string, string]> = {
    queued: ['Queued', 'Na fila'],
    planned: ['Preparing', 'Preparando'],
    running: ['Running', 'Em andamento'],
    completed: ['Running', 'Em andamento'],
    settled: ['Running', 'Em andamento'],
    complete: ['Complete', 'Concluído'],
    bounded: ['Limited result', 'Resultado limitado'],
    failed: ['Failed', 'Falhou'],
    cancelled: ['Cancelled', 'Cancelado'],
    reconciling: ['Under review', 'Em revisão'],
    stopped: ['Stopped', 'Interrompido'],
};

const steps: Record<string, [string, string]> = {
    direct: ['Direct answer', 'Resposta direta'],
    extraction: ['Extraction', 'Extração'],
    search: ['Search', 'Busca'],
    verification: ['Verification', 'Verificação'],
    synthesis: ['Synthesis', 'Síntese'],
};

const reasons: Record<string, [string, string]> = {
    least_cost_capable_route: [
        'Lowest-cost suitable route',
        'Rota adequada de menor custo',
    ],
    planned_steps_completed: [
        'Planned steps completed',
        'Etapas previstas concluídas',
    ],
    material_conflict_requires_verification: [
        'Conflicting evidence requires verification',
        'Evidências conflitantes exigem verificação',
    ],
    missing_material_source: [
        'Required source missing',
        'Fonte necessária ausente',
    ],
    external_evidence_obtained: [
        'External evidence retrieved',
        'Evidência externa obtida',
    ],
    answer_evidence_check_failed: [
        'Answer evidence check failed',
        'Falha ao verificar as evidências da resposta',
    ],
    original_assignment_unavailable: [
        'Original allowance unavailable',
        'Franquia original indisponível',
    ],
    extracted_claim_unverified: [
        'Extracted claim not verified',
        'Afirmação extraída sem verificação',
    ],
    verification_result_unrecognized: [
        'Verification result not recognized',
        'Resultado da verificação não reconhecido',
    ],
    auto_execution_budget_exhausted: [
        'Execution budget reached',
        'Limite de orçamento da execução atingido',
    ],
};

export function AutoExecutionSummary({
    execution,
}: {
    execution: AutoExecution;
}) {
    const { trace } = execution;
    const t = useT();
    const locale = useLocale();
    const money = new Intl.NumberFormat(locale, {
        style: 'currency',
        currency: 'USD',
        maximumFractionDigits: 6,
    });
    const dollars = (nanos: number) => money.format(nanos / 1e9);
    const status = t(
        ...(states[trace.state] ?? [
            'Status unavailable',
            'Situação indisponível',
        ]),
    );
    return (
        <Dialog>
            <div className="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
                <span role="status">
                    Core Auto · {status} · {t('Simulation', 'Simulação')}
                </span>
                <DialogTrigger asChild>
                    <Button
                        variant="ghost"
                        size="sm"
                        className="h-7 gap-1 px-2 text-xs"
                    >
                        <ChartNoAxesColumnIncreasing
                            aria-hidden="true"
                            className="size-3.5"
                        />
                        {t('Reports', 'Relatórios')}
                    </Button>
                </DialogTrigger>
            </div>
            <DialogContent className="max-h-[85dvh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {t('Core Auto reports', 'Relatórios do Core Auto')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'Simulated provider and search.',
                            'Provedor e busca simulados.',
                        )}
                    </DialogDescription>
                </DialogHeader>
                <p className="text-sm">
                    {status} · {trace.demand} ·{' '}
                    {trace.funding === 'operator_byok'
                        ? t('Operator credential', 'Credencial do operador')
                        : t(
                              'Verified hosted allowance',
                              'Franquia hospedada verificada',
                          )}
                    {' · '}
                    {t('Budget', 'Orçamento')}: {dollars(trace.budget_nanos)}
                </p>
                <ol className="space-y-3 text-sm">
                    {trace.steps.map((step) => {
                        const label = steps[step.kind] ?? states[step.kind];
                        const reason = reasons[step.reason];
                        return (
                            <li
                                key={step.ordinal}
                                className="space-y-1 border-t pt-2 break-words"
                            >
                                <p>
                                    <strong>
                                        {label
                                            ? t(...label)
                                            : t('Step', 'Etapa')}
                                        {step.demand && ` · ${step.demand}`}
                                    </strong>
                                    {step.route && ` · ${step.route}`}
                                    {reason ? ` · ${t(...reason)}` : null}
                                </p>
                                <p className="text-muted-foreground">
                                    {[
                                        step.duration_ms != null &&
                                            `${step.duration_ms} ms`,
                                        step.usage?.total_tokens != null &&
                                            `${step.usage.total_tokens} tokens`,
                                        step.usage?.queries != null &&
                                            `${t('Searches', 'Buscas')}: ${step.usage.queries}`,
                                        step.estimate_nanos != null &&
                                            `${t('Estimated', 'Estimado')}: ${dollars(step.estimate_nanos)}`,
                                        step.settled_nanos != null &&
                                            `${t('Settled', 'Liquidado')}: ${dollars(step.settled_nanos)}`,
                                        !!step.reserved_tokens &&
                                            `${t('Reserved tokens', 'Tokens reservados')}: ${step.reserved_tokens}`,
                                        step.uncertain_nanos != null &&
                                            `${t('Reserved for reconciliation', 'Reservado para conciliação')}: ${dollars(step.uncertain_nanos)}`,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                                {step.sources.map((source) => (
                                    <p
                                        key={source.reference}
                                        className="text-xs text-muted-foreground"
                                    >
                                        {t('Source', 'Fonte')}:{' '}
                                        {source.reference}
                                        {source.retrieved_at &&
                                            ` · ${source.retrieved_at}`}
                                    </p>
                                ))}
                            </li>
                        );
                    })}
                </ol>
            </DialogContent>
        </Dialog>
    );
}
