import { useT } from '@/platform/i18n';
import { useCallback, useEffect, useState } from 'react';
import { Check, FileText } from 'lucide-react';
import { api } from '@/ai/api';
import SafeMarkdown from '@/ai/markdown';
import { Button } from '@/components/ui/button';

type Plan = {
    id: string;
    producer: string;
    critic: string;
    core: boolean;
    limit: number;
};

const emptyCorrection = {
    source: '',
    criterion: '',
    case_type: '',
    approved_for_curation: false,
};

export type NativeWork = {
    phase:
        | 'ready'
        | 'preparation'
        | 'working'
        | 'review1'
        | 'review2'
        | 'approved'
        | 'closed'
        | 'blocked'
        | 'changed';
    digest: string;
    document: { id: string; revision: string; number?: number } | null;
    generated: string | null;
    checked: string | null;
    gate: string | null;
    critique: string | null;
    directions: string | null;
    changes: string | null;
    instruction: string | null;
    plan: Plan | null;
    plans: Plan[];
    canApprove: boolean;
    canOrient: boolean;
    reviewReceipt: string | null;
    executions?: { stage: string; model: string; core_mode: string | null }[];
    history: string[];
    pending: string[];
    failure?: string | null;
    usage: number | null;
    connectors: Record<string, string>;
    preparation: string;
};

export function useNativeWork(url?: string) {
    const [snapshot, setSnapshot] = useState<{
        url: string;
        state: NativeWork;
    } | null>(null);
    const [unavailable, setUnavailable] = useState(false);
    const [reload, setReload] = useState(0);
    const refresh = useCallback(() => setReload((n) => n + 1), []);

    useEffect(() => {
        if (!url) return;
        let active = true;
        let timer: ReturnType<typeof setTimeout>;
        const observe = async () => {
            try {
                const next = await api<NativeWork>(url);
                if (!active) return;
                setSnapshot({ url, state: next });
                setUnavailable(false);
            } catch {
                if (!active) return;
                setSnapshot(null);
                setUnavailable(true);
            }
            if (active) timer = setTimeout(observe, 1800);
        };
        void observe();
        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [url, reload]);

    return {
        state: url && snapshot?.url === url ? snapshot.state : null,
        unavailable,
        refresh,
    };
}

export function NativeWorkPanel({
    url,
    state,
    dirty,
    revisionSynced,
    openCanvas,
    refresh,
    unavailable,
}: {
    url: string;
    state: NativeWork | null;
    dirty: boolean;
    revisionSynced: boolean;
    openCanvas?: () => void;
    refresh: () => void;
    unavailable: boolean;
}) {
    const t = useT();
    const [directions, setDirections] = useState('');
    const [note, setNote] = useState('');
    const [decision, setDecision] = useState('');
    const [correction, setCorrection] = useState(emptyCorrection);
    const [error, setError] = useState('');
    const [saving, setSaving] = useState(false);
    const draftKey = state?.reviewReceipt
        ? `native-work-review:${url}:${state.reviewReceipt}`
        : null;
    useEffect(() => {
        if (!draftKey) return;
        try {
            const saved = JSON.parse(sessionStorage.getItem(draftKey) ?? '{}');
            setDirections(saved.directions ?? '');
            setNote(saved.note ?? '');
            setDecision(saved.decision ?? '');
            setCorrection(saved.correction ?? emptyCorrection);
        } catch {
            /* The live form remains usable without browser storage. */
        }
    }, [draftKey]);
    const saveDraft = (
        patch: Partial<{
            directions: string;
            note: string;
            decision: string;
            correction: typeof emptyCorrection;
        }>,
    ) => {
        if (!draftKey) return;
        try {
            sessionStorage.setItem(
                draftKey,
                JSON.stringify({
                    directions,
                    note,
                    decision,
                    correction,
                    ...patch,
                }),
            );
        } catch {
            /* The live form remains usable without browser storage. */
        }
    };

    if (!state)
        return (
            <p role="status" className="my-3 text-sm text-muted-foreground">
                {unavailable
                    ? t(
                          'The work is not accessible. Check the dossier and permissions.',
                          'O trabalho não está acessível. Confira o dossiê e as permissões.',
                      )
                    : t('Loading work…', 'Carregando trabalho…')}
            </p>
        );

    const first = state.phase === 'review1';
    const stageLabels: Record<string, string> = {
        v1: t('Initial draft', 'Minuta inicial'),
        check1: t('Preliminary check', 'Checagem preliminar'),
        v2: t('Revised draft', 'Minuta revisada'),
        check2: t('Final critique', 'Crítica final'),
    };
    const receiptLabels: Record<string, string> = {
        ...stageLabels,
        authorization: t('Request authorized', 'Pedido autorizado'),
        review1: t('First review recorded', 'Primeiro parecer registrado'),
        review2: t('Final review recorded', 'Parecer final registrado'),
        signature_request: t(
            'Signature requested',
            'Solicitação de assinatura registrada',
        ),
        signature: t(
            'Signature outcome recorded',
            'Resultado da assinatura registrado',
        ),
    };
    const history = state.history.map((event) => receiptLabels[event] ?? event);
    const failureMessages: Record<string, string> = {
        access: t(
            'Case or source access changed. Check project permissions.',
            'O acesso ao caso ou às fontes mudou. Confira as permissões do projeto.',
        ),
        changed: t(
            'The dossier or Canvas changed. Check the saved revision and sources.',
            'O dossiê ou o Canvas mudou. Confira a revisão salva e as fontes.',
        ),
        failed: t(
            'Execution failed. Ask the administrator to check the existing request.',
            'A execução falhou. Peça ao administrador para conferir a solicitação existente.',
        ),
        cancelled: t(
            'Execution was cancelled. Check the case history.',
            'A execução foi cancelada. Confira o histórico do caso.',
        ),
    };
    const reviewing = first || state.phase === 'review2';
    const changed =
        !first &&
        !!state.document &&
        state.checked !== state.document.revision &&
        reviewing;
    const labels = {
        preparation: t('Dossier with pending items', 'Dossiê com pendências'),
        ready: state.plans.length
            ? t('Ready for the request', 'Pronto para o pedido')
            : t(
                  'Institutional admission unavailable',
                  'Admissão institucional indisponível',
              ),
        working: t(
            'Institutional execution in progress',
            'Execução institucional em andamento',
        ),
        review1: t('Human review 1', 'Revisão humana 1'),
        review2: t('Human review 2', 'Revisão humana 2'),
        approved: t('V2 approved', 'V2 aprovada'),
        closed: t(
            'Work closed by professional decision',
            'Trabalho encerrado por decisão profissional',
        ),
        blocked: t(
            'Execution paused for checking',
            'Execução pausada para conferência',
        ),
        changed: t('Changed after checking', 'Alterado após a checagem'),
    };
    const review = async () => {
        if (
            !state.document ||
            !state.reviewReceipt ||
            saving ||
            dirty ||
            !revisionSynced
        )
            return;
        setError('');
        setSaving(true);
        try {
            await api(url, {
                action: state.phase,
                dossier: state.digest,
                parent: state.reviewReceipt,
                revision: state.document.revision,
                decision,
                note,
                ...(first ? { directions } : {}),
                ...(Object.values(correction).some(Boolean) ? correction : {}),
            });
            if (draftKey) sessionStorage.removeItem(draftKey);
            setDirections('');
            setNote('');
            setDecision('');
            setCorrection(emptyCorrection);
            refresh();
        } catch {
            setError(
                t(
                    'Could not record the review. Check the document and current state.',
                    'Não foi possível registrar o parecer. Confira o documento e o estado atual.',
                ),
            );
            refresh();
        } finally {
            setSaving(false);
        }
    };
    return (
        <section
            className="surface my-4 grid gap-3 p-4 text-sm"
            aria-label={t('Institutional work', 'Trabalho institucional')}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold" aria-live="polite">
                    {labels[state.phase]}
                </h2>
                {openCanvas && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={openCanvas}
                    >
                        <FileText aria-hidden="true" />{' '}
                        {t('Open Canvas', 'Abrir canvas')}
                    </Button>
                )}
            </div>
            {state.document?.number !== undefined && (
                <p className="text-muted-foreground">
                    {t('Current Canvas revision', 'Revisão atual do Canvas')}{' '}
                    {state.document.number}
                    {state.checked === state.document.revision &&
                        t(' · checked', ' · checada')}
                </p>
            )}
            {state.phase === 'blocked' && (
                <p role="alert">
                    {failureMessages[state.failure ?? ''] ??
                        t(
                            'Ask the administrator to reconcile the existing request.',
                            'Peça ao administrador para conferir o estado da solicitação existente.',
                        )}
                </p>
            )}
            {state.phase === 'changed' && (
                <p role="alert">
                    {t(
                        'The previous review belongs to the checked revision. The current revision needs a new authorized check.',
                        'O parecer anterior está vinculado à revisão checada. A revisão atual exige nova checagem autorizada.',
                    )}
                </p>
            )}
            {state.connectors.Ambiente && (
                <p className="text-muted-foreground">
                    {state.connectors.Ambiente}
                </p>
            )}
            {state.pending.length > 0 && (
                <ul className="list-disc pl-4">
                    {state.pending.map((p) => (
                        <li key={p}>{p}</li>
                    ))}
                </ul>
            )}
            {state.phase === 'preparation' && (
                <a className="underline" href={state.preparation}>
                    {t(
                        'Check service, dossier and sources',
                        'Conferir atendimento, dossiê e fontes',
                    )}
                </a>
            )}
            {state.phase === 'ready' && !state.plans.length && (
                <p>
                    {t(
                        'The host must enable an institutional plan and validate the case sources.',
                        'O host precisa habilitar um plano institucional e validar as fontes do caso.',
                    )}
                </p>
            )}
            {state.instruction && (
                <p>
                    <strong>
                        {t('Authorized request', 'Pedido autorizado')}
                    </strong>
                    <br />
                    {state.instruction}
                </p>
            )}
            {state.plan && (
                <p className="text-muted-foreground">
                    {state.plan.producer} · {state.plan.critic} ·{' '}
                    {state.plan.core
                        ? t('With Core', 'Com Core')
                        : t('Without Core', 'Sem Core')}{' '}
                    {t('· Limit', '· Limite')} {state.plan.limit} ·{' '}
                    {state.usage === null
                        ? t('Usage pending', 'Uso pendente')
                        : t(
                              'Accounted usage :usage',
                              'Uso contabilizado :usage',
                              { usage: state.usage },
                          )}
                </p>
            )}
            {state.directions && (
                <p>
                    <strong>
                        {t(
                            'First review directions',
                            'Orientação da primeira revisão',
                        )}
                    </strong>
                    <br />
                    {state.directions}
                </p>
            )}
            {state.changes && (
                <p>
                    <strong>{t('Changes in V2', 'Mudanças na V2')}</strong>
                    <br />
                    {state.changes}
                </p>
            )}
            {reviewing && (
                <>
                    <p>
                        {state.gate === 'passed'
                            ? t(
                                  'Applicable gate passed',
                                  'Gate aplicável aprovado',
                              )
                            : state.gate === 'not_applicable'
                              ? t(
                                    'Gate not applicable with justification',
                                    'Gate inaplicável com justificativa',
                                )
                              : t(
                                    'Gate pending or with caveats · diagnostic',
                                    'Gate pendente ou com ressalvas · diagnóstico',
                                )}
                    </p>
                    {state.critique && (
                        <div className="rounded-md border bg-muted p-3">
                            <SafeMarkdown>{state.critique}</SafeMarkdown>
                        </div>
                    )}
                    <a
                        className="underline"
                        href={state.preparation}
                        target="_blank"
                        rel="noreferrer"
                    >
                        {t('Check case sources', 'Conferir fontes do caso')}
                    </a>
                    {(changed || (state.phase === 'review2' && dirty)) && (
                        <p role="alert">
                            {t(
                                'Changed after checking. Approval requires a critique of the current revision.',
                                'Alterado após a checagem. A aprovação exige uma crítica da revisão atual.',
                            )}
                        </p>
                    )}
                    <label className="grid gap-1">
                        {t('Professional decision', 'Decisão profissional')}
                        <select
                            value={decision}
                            onChange={(e) => {
                                setDecision(e.target.value);
                                saveDraft({ decision: e.target.value });
                            }}
                            className="rounded-md border bg-background p-2"
                        >
                            <option value="">
                                {t(
                                    'Select a professional decision',
                                    'Selecione',
                                )}
                            </option>
                            {first ? (
                                <>
                                    {state.canOrient && (
                                        <option value="orient">
                                            {t('Guide V2', 'Orientar a V2')}
                                        </option>
                                    )}
                                    <option value="diagnostic">
                                        {t(
                                            'Guide toward diagnosis',
                                            'Orientar para diagnóstico',
                                        )}
                                    </option>
                                </>
                            ) : (
                                <>
                                    {state.canApprove && !dirty && (
                                        <option value="approved">
                                            {t('Approve V2', 'Aprovar a V2')}
                                        </option>
                                    )}
                                    <option value="return">
                                        {t(
                                            'Return for correction',
                                            'Devolver para correção',
                                        )}
                                    </option>
                                    <option value="reformulate">
                                        {t('Reformulate', 'Reformular')}
                                    </option>
                                    <option value="abandon">
                                        {t('Abandon', 'Abandonar')}
                                    </option>
                                </>
                            )}
                        </select>
                    </label>
                    {first && (
                        <label className="grid gap-1">
                            {t('Directions for V2', 'Orientações para a V2')}
                            <textarea
                                value={directions}
                                onChange={(e) => {
                                    setDirections(e.target.value);
                                    saveDraft({ directions: e.target.value });
                                }}
                                rows={3}
                                className="rounded-md border p-2"
                            />
                        </label>
                    )}
                    <label className="grid gap-1">
                        {t('Review rationale', 'Motivo do parecer')}
                        <textarea
                            value={note}
                            onChange={(e) => {
                                setNote(e.target.value);
                                saveDraft({ note: e.target.value });
                            }}
                            rows={2}
                            className="rounded-md border p-2"
                        />
                    </label>
                    <details>
                        <summary>
                            {t(
                                'Record correction for curation',
                                'Registrar correção para curadoria',
                            )}
                        </summary>
                        <div className="mt-2 grid gap-2">
                            {(
                                [
                                    [
                                        'source',
                                        t(
                                            'Source reference',
                                            'Referência de fonte',
                                        ),
                                    ],
                                    [
                                        'criterion',
                                        t(
                                            'Applied criterion',
                                            'Critério aplicado',
                                        ),
                                    ],
                                    [
                                        'case_type',
                                        t('Case type', 'Tipo de caso'),
                                    ],
                                ] as const
                            ).map(([field, label]) => (
                                <label key={field} className="grid gap-1">
                                    {label}
                                    <input
                                        value={correction[field]}
                                        onChange={(e) => {
                                            const next = {
                                                ...correction,
                                                [field]: e.target.value,
                                            };
                                            setCorrection(next);
                                            saveDraft({ correction: next });
                                        }}
                                        className="rounded-md border bg-background p-2"
                                    />
                                </label>
                            ))}
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={correction.approved_for_curation}
                                    onChange={(e) => {
                                        const next = {
                                            ...correction,
                                            approved_for_curation:
                                                e.target.checked,
                                        };
                                        setCorrection(next);
                                        saveDraft({ correction: next });
                                    }}
                                />
                                {t(
                                    'Allow this correction for curation',
                                    'Aprovar o registro para curadoria',
                                )}
                            </label>
                        </div>
                    </details>
                    {error && <p role="alert">{error}</p>}
                    <Button
                        type="button"
                        onClick={() => void review()}
                        disabled={
                            saving ||
                            dirty ||
                            !revisionSynced ||
                            !decision ||
                            note.trim().length < 3 ||
                            (first && directions.trim().length < 3) ||
                            (decision === 'approved' && !state.canApprove)
                        }
                    >
                        <Check aria-hidden="true" />{' '}
                        {t('Record professional review', 'Registrar parecer')}
                    </Button>
                </>
            )}
            {state.phase === 'approved' && (
                <p>
                    {t(
                        'Forwarding depends on signing and delivery services and authorization for the effect.',
                        'Encaminhamento depende dos serviços de assinatura e entrega e da autorização do efeito.',
                    )}
                </p>
            )}
            {!!state.executions?.length && (
                <details>
                    <summary>
                        {t('Models used per stage', 'Modelos usados por etapa')}
                    </summary>
                    <ul>
                        {state.executions.map((stage) => (
                            <li key={stage.stage}>
                                {stageLabels[stage.stage] ??
                                    t(
                                        'Institutional execution',
                                        'Execução institucional',
                                    )}{' '}
                                · {stage.model}
                                {stage.core_mode === 'direct_governed' &&
                                    t(' · Without Core', ' · Sem Core')}
                                {stage.core_mode === 'licensed_core' &&
                                    t(' · With Core', ' · Com Core')}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {history.length > 0 && (
                <details>
                    <summary>
                        {t('Work history', 'Histórico do trabalho')}
                    </summary>
                    <p>{history.join(' · ')}</p>
                </details>
            )}
            {Object.keys(state.connectors).length > 0 && (
                <details>
                    <summary>
                        {t(
                            'Connectors and environment',
                            'Conectores e ambiente',
                        )}
                    </summary>
                    <ul>
                        {Object.entries(state.connectors).map(
                            ([label, value]) => (
                                <li key={label}>
                                    {label} · {value}
                                </li>
                            ),
                        )}
                    </ul>
                </details>
            )}
        </section>
    );
}
