import { useT } from '@/platform/i18n';
import { usePage } from '@inertiajs/react';
import { useEffect, useId, useRef, useState } from 'react';
import { api } from '@/ai/api';
import { ConversationRequests } from '@/ai/conversation-requests';
import {
    formatMemoryExpiry,
    serializeMemoryExpiry,
} from '@/ai/memory-datetime';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Preferences = {
    personal: boolean;
    project: boolean;
    workspace: boolean;
    revision: number;
};
type Metadata = {
    type?: string;
    evidence_status?: string;
    attributed_to?: string | null;
    claim_key?: string | null;
    effective_from?: string | null;
    review_after?: string | null;
    dependencies?: { memory_id: string; version_id: string }[];
    origin?: string;
    independent_verification?: boolean;
};
const semanticTypes: Record<string, [string, string]> = {
    stated_preference: ['Stated preference', 'Preferência declarada'],
    reported_fact: [
        'Reported fact or observation',
        'Fato ou observação relatada',
    ],
    evidence_backed_statement: [
        'Statement linked to evidence',
        'Declaração vinculada a evidência',
    ],
    authorized_decision: [
        'Recorded decision within my authority',
        'Decisão registrada no âmbito da minha autoridade',
    ],
    commitment: ['Commitment', 'Compromisso'],
    constraint: ['Constraint', 'Restrição'],
    open_question: ['Open question', 'Questão aberta'],
    working_hypothesis: ['Working hypothesis', 'Hipótese de trabalho'],
    outcome: ['Reported outcome', 'Resultado relatado'],
    correction: ['Correction', 'Correção'],
};
const evidenceStates: Record<string, [string, string]> = {
    reported: [
        'Attributed report; not independently verified',
        'Relato atribuído; sem verificação independente',
    ],
    source_linked: [
        'Source linked; claim not independently verified',
        'Fonte vinculada; alegação sem verificação independente',
    ],
    source_reviewed: [
        'I reviewed the source; not independent verification',
        'Revisei a fonte; não é verificação independente',
    ],
    simulated: [
        'Simulation or synthetic result',
        'Simulação ou resultado sintético',
    ],
    model_derived: [
        'Model-derived proposal; not an observed fact',
        'Proposta derivada de modelo; não é fato observado',
    ],
};
type Item = {
    id: string;
    title: string;
    text: string;
    scope: string;
    status: string;
    revision: number;
    number: number;
    version: string;
    expires_at: string | null;
    source: Record<string, string>;
    can_edit: boolean;
    metadata?: Metadata;
    superseded_by?: string | null;
    history: {
        action: string;
        note?: string | null;
        created_at: string;
        created_by: number;
        result?: { version_id: string | null };
    }[];
};
type View = {
    preferences: Preferences;
    items: Item[];
    next_offset: number | null;
    can_publish_project: boolean;
    can_publish_workspace: boolean;
};
const names = {
    personal: ['Personal in this project', 'Pessoal neste projeto'],
    project: [
        'Shared with project readers',
        'Compartilhada com leitores do projeto',
    ],
    workspace: [
        'Shared with this workspace',
        'Compartilhada com este workspace',
    ],
};
const scopes = ['personal', 'project', 'workspace'] as const;

export function MemoryScopes({ path }: { path: string }) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const [value, setValue] = useState<Preferences | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        const abort = new AbortController();
        setValue(null);
        setError('');
        void api<Preferences>(
            `${path}/memory-scopes`,
            undefined,
            undefined,
            abort.signal,
        )
            .then((v) => {
                if (!abort.signal.aborted) setValue(v);
            })
            .catch(() => {
                if (!abort.signal.aborted)
                    setError(t('Memory unavailable', 'Memória indisponível'));
            });
        return () => abort.abort();
    }, [path, pt]);
    return (
        <details className="rounded-md border p-3 text-sm">
            <summary className="cursor-pointer">
                {t('Memory scopes', 'Escopos de memória')}
                {value && ` · ${scopes.filter((s) => value[s]).length}/3`}
            </summary>
            <p className="my-2 text-muted-foreground">
                {t(
                    'Optional, approved lexical matches only. Not all memories are supplied. Changes affect future runs; disabling a selected scope blocks queued use. Manage records in Settings → Memory.',
                    'Opcional: somente correspondências lexicais aprovadas. Nem todas as memórias são fornecidas. Alterações valem para execuções futuras; desativar um escopo selecionado bloqueia uso em fila. Gerencie em Configurações → Memória.',
                )}
            </p>
            {scopes.map((s) => (
                <label key={s} className="mb-2 flex items-center gap-2">
                    <input
                        type="checkbox"
                        disabled={!value || busy}
                        checked={value?.[s] ?? false}
                        onChange={(e) => {
                            if (!value || busy) return;
                            const next = { ...value, [s]: e.target.checked };
                            setBusy(true);
                            setError('');
                            void api<Preferences>(`${path}/memory-scopes`, next)
                                .then(setValue)
                                .catch(() =>
                                    setError(
                                        t(
                                            'Change not confirmed. Reload before another change.',
                                            'Alteração não confirmada. Recarregue antes de outra alteração.',
                                        ),
                                    ),
                                )
                                .finally(() => setBusy(false));
                        }}
                    />
                    {t(names[s][0], names[s][1])}
                </label>
            ))}
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
            <a className="underline" href="/settings/memory">
                {t('Manage memory', 'Gerenciar memória')}
            </a>
        </details>
    );
}

export default function MemoryManager({ path }: { path: string }) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const [view, setView] = useState<View | null>(null);
    const [scopeFilter, setScopeFilter] = useState('all');
    const [formOpen, setFormOpen] = useState(false);
    const formRef = useRef<HTMLFieldSetElement>(null);
    const formId = useId();
    const [loadingMore, setLoadingMore] = useState(false);
    const pageRequests = useRef(new ConversationRequests());
    const [editing, setEditing] = useState<Item | null>(null);
    const [title, setTitle] = useState('');
    const [text, setText] = useState('');
    const [scope, setScope] = useState('personal');
    const [consent, setConsent] = useState(false);
    const [expiry, setExpiry] = useState('');
    const [semanticType, setSemanticType] = useState('reported_fact');
    const [evidenceStatus, setEvidenceStatus] = useState('reported');
    const [attributedTo, setAttributedTo] = useState('');
    const [claimKey, setClaimKey] = useState('');
    const [effectiveFrom, setEffectiveFrom] = useState('');
    const [reviewAfter, setReviewAfter] = useState('');
    const [reviewConfirmed, setReviewConfirmed] = useState(false);
    const [proposal, setProposal] = useState(false);
    const [reason, setReason] = useState('');
    const [replacementId, setReplacementId] = useState('');
    const [dependencies, setDependencies] = useState('[]');
    const [historical, setHistorical] = useState<{
        title: string;
        text: string;
        number: number;
    } | null>(null);
    const [sourceKind, setSourceKind] = useState('manual');
    const [firstId, setFirstId] = useState('');
    const [secondId, setSecondId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [status, setStatus] = useState('');
    const flight = useRef(false);
    const pending = useRef<{ json: string; key: string } | null>(null);
    useEffect(() => {
        setView(null);
        setEditing(null);
        setText('');
        setTitle('');
        setConsent(false);
        setError('');
        setStatus('');
        setScope('personal');
        setSourceKind('manual');
        setFirstId('');
        setSecondId('');
        setExpiry('');
        setSemanticType('reported_fact');
        setEvidenceStatus('reported');
        setAttributedTo('');
        setClaimKey('');
        setEffectiveFrom('');
        setReviewAfter('');
        setReviewConfirmed(false);
        setProposal(false);
        setReason('');
        setReplacementId('');
        setDependencies('[]');
        setHistorical(null);
        setScopeFilter('all');
        setFormOpen(false);
    }, [path]);
    const listUrl = (offset?: number) => {
        const query = new URLSearchParams();
        if (scopeFilter !== 'all') query.set('scope', scopeFilter);
        if (offset !== undefined) query.set('offset', String(offset));
        const suffix = query.toString();
        return `${path}/memories${suffix ? `?${suffix}` : ''}`;
    };
    useEffect(() => {
        const abort = new AbortController();
        const pages = pageRequests.current;
        pages.cancel();
        setLoadingMore(false);
        setView(null);
        setError('');
        void api<View>(listUrl(), undefined, undefined, abort.signal)
            .then((v) => {
                if (!abort.signal.aborted) setView(v);
            })
            .catch(() => {
                if (!abort.signal.aborted)
                    setError(
                        t(
                            'Memory could not be loaded.',
                            'Não foi possível carregar a memória.',
                        ),
                    );
            });
        return () => {
            abort.abort();
            pages.cancel();
        };
    }, [path, pt, scopeFilter]);
    async function loadMore() {
        if (loadingMore || !view || view.next_offset === null) return;
        const offset = view.next_offset;
        setLoadingMore(true);
        setError('');
        await pageRequests.current.load(
            (signal) =>
                api<View>(listUrl(offset), undefined, undefined, signal),
            (next) => {
                setView((current) =>
                    current
                        ? {
                              ...next,
                              items: [
                                  ...current.items,
                                  ...next.items.filter(
                                      (item) =>
                                          !current.items.some(
                                              (existing) =>
                                                  existing.id === item.id,
                                          ),
                                  ),
                              ],
                          }
                        : current,
                );
                setLoadingMore(false);
            },
            () => {
                setError(
                    t(
                        'More memories could not be loaded.',
                        'Não foi possível carregar mais memórias.',
                    ),
                );
                setLoadingMore(false);
            },
        );
    }
    function edit(item: Item | null) {
        setFormOpen(true);
        if (item)
            requestAnimationFrame(() =>
                formRef.current?.scrollIntoView({ block: 'start' }),
            );
        setEditing(item);
        setTitle(item?.title ?? '');
        setText(item?.text ?? '');
        setScope(item?.scope ?? 'personal');
        setConsent(false);
        setSemanticType(
            item?.metadata?.type && semanticTypes[item.metadata.type]
                ? item.metadata.type
                : 'reported_fact',
        );
        setEvidenceStatus(item?.metadata?.evidence_status ?? 'reported');
        setAttributedTo(item?.metadata?.attributed_to ?? '');
        setClaimKey(item?.metadata?.claim_key ?? '');
        setEffectiveFrom(
            item?.metadata?.effective_from
                ? formatMemoryExpiry(item.metadata.effective_from)
                : '',
        );
        setReviewAfter(
            item?.metadata?.review_after
                ? formatMemoryExpiry(item.metadata.review_after)
                : '',
        );
        setReviewConfirmed(false);
        setProposal(false);
        setReason('');
        setReplacementId('');
        setDependencies(
            JSON.stringify(item?.metadata?.dependencies ?? [], null, 2),
        );
        setExpiry(item?.expires_at ? formatMemoryExpiry(item.expires_at) : '');
        setSourceKind(item?.source.kind ?? 'manual');
        setFirstId(
            item?.source.document_id ??
                item?.source.conversation_id ??
                item?.source.source_id ??
                '',
        );
        setSecondId(
            item?.source.kind === 'source_version'
                ? (item.source.conversation_id ?? '')
                : (item?.source.revision_id ?? item?.source.message_id ?? ''),
        );
    }
    async function mutate(action: string, item = editing) {
        if (flight.current || !consent) return;
        let expiresAt: string | null;
        try {
            expiresAt =
                action === 'forget'
                    ? null
                    : serializeMemoryExpiry(expiry, item?.expires_at ?? null);
        } catch {
            setError(
                t(
                    'Choose a valid expiry in your local time.',
                    'Escolha uma validade válida no seu horário local.',
                ),
            );
            return;
        }
        const source =
            sourceKind === 'manual'
                ? { kind: 'manual' }
                : sourceKind === 'document_revision'
                  ? {
                        kind: sourceKind,
                        document_id: firstId,
                        revision_id: secondId,
                    }
                  : sourceKind === 'source_version'
                    ? {
                          kind: sourceKind,
                          source_id: firstId,
                          conversation_id: secondId || null,
                      }
                    : {
                          kind: sourceKind,
                          conversation_id: firstId,
                          message_id: secondId,
                      };
        const writing = ['save', 'correct', 'propose'].includes(action);
        let metadata:
            | (Metadata & { source_review_confirmed: boolean })
            | undefined;
        try {
            if (writing)
                metadata = {
                    type: semanticType,
                    evidence_status: evidenceStatus,
                    attributed_to: attributedTo || null,
                    claim_key: claimKey || null,
                    effective_from: serializeMemoryExpiry(
                        effectiveFrom,
                        item?.metadata?.effective_from ?? null,
                    ),
                    review_after: serializeMemoryExpiry(
                        reviewAfter,
                        item?.metadata?.review_after ?? null,
                    ),
                    dependencies: JSON.parse(dependencies),
                    source_review_confirmed: reviewConfirmed,
                };
        } catch {
            setError(
                t(
                    'Check the dates and derived-version references; your text is preserved.',
                    'Confira datas e referências de versões derivadas; seu texto foi preservado.',
                ),
            );
            return;
        }
        const needsReason = [
            'correct',
            'dispute',
            'supersede',
            'restrict',
            'expire',
            'delete',
        ].includes(action);
        if (needsReason && reason.trim().length < 3) {
            setError(
                t(
                    'Explain the change in the review field first.',
                    'Explique primeiro a mudança no campo de revisão.',
                ),
            );
            return;
        }
        const body = {
            action,
            memory_id: item?.id ?? null,
            expected_revision: item?.revision ?? 1,
            scope: item?.scope ?? scope,
            consent,
            expires_at: expiresAt,
            ...(writing ? { title, text, source, metadata } : {}),
            ...(needsReason ? { reason } : {}),
            ...(action === 'supersede'
                ? { replacement_id: replacementId }
                : {}),
        };
        const json = JSON.stringify(body);
        if (pending.current?.json !== json)
            pending.current = { json, key: crypto.randomUUID() };
        flight.current = true;
        setBusy(true);
        setError('');
        setStatus('');
        try {
            await api(`${path}/memories`, body, pending.current.key);
            setView(await api<View>(listUrl()));
            edit(null);
            setFormOpen(false);
            pending.current = null;
            setStatus(
                t(
                    'Saved. Only explicitly approved, enabled and relevant versions can be supplied. Forget blocks future use; historical snapshots remain.',
                    'Salvo. Somente versões explicitamente aprovadas, habilitadas e relevantes podem ser fornecidas. Esquecer bloqueia uso futuro; snapshots históricos permanecem.',
                ),
            );
        } catch {
            setError(
                t(
                    'Operation not confirmed. Your text is preserved. Check access, source, expiry and version; reload before resolving a conflict.',
                    'Operação não confirmada. Seu texto foi preservado. Confira acesso, fonte, validade e versão; recarregue antes de resolver um conflito.',
                ),
            );
        } finally {
            setBusy(false);
            flight.current = false;
        }
    }
    return (
        <div className="space-y-5">
            <MemoryScopes key={path} path={path} />
            <p className="text-sm text-muted-foreground">
                {t(
                    'Memory is attributed, unverified context. Saving creates a draft; approval is separate. Nothing is remembered automatically. Workspace/project sharing requires management permission. No AI call is needed.',
                    'Memória é contexto atribuído, não verificado. Salvar cria um rascunho; a aprovação é separada. Nada é lembrado automaticamente. Compartilhar no workspace/projeto exige permissão de gestão. Nenhuma chamada de IA é necessária.',
                )}
            </p>
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
            {status && <p role="status">{status}</p>}
            <Button
                variant="outline"
                type="button"
                aria-expanded={formOpen}
                aria-controls={formId}
                onClick={() => setFormOpen(!formOpen)}
            >
                {editing
                    ? t('Edit memory', 'Editar memória')
                    : t('Add memory', 'Adicionar memória')}
            </Button>
            <fieldset
                ref={formRef}
                id={formId}
                hidden={!formOpen}
                disabled={busy || loadingMore || !view}
                className="space-y-3 rounded-lg border p-4"
            >
                <legend className="px-1 font-medium">
                    {editing
                        ? t(
                              'Edit selected memory',
                              'Editar memória selecionada',
                          )
                        : t('New memory', 'Nova memória')}
                </legend>
                <label className="block text-sm">
                    {t('Title', 'Título')}
                    <Input
                        value={title}
                        onChange={(e) => setTitle(e.target.value)}
                        maxLength={160}
                    />
                </label>
                <label className="block text-sm">
                    {t(
                        'Text (up to 4,000 characters)',
                        'Texto (até 4.000 caracteres)',
                    )}
                    <textarea
                        className="min-h-32 w-full rounded-md border bg-background p-2"
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        maxLength={4000}
                    />
                </label>
                <label className="block text-sm">
                    {t('Scope', 'Escopo')}
                    <select
                        className="w-full rounded-md border bg-background p-2"
                        value={scope}
                        disabled={!!editing || proposal}
                        onChange={(e) => setScope(e.target.value)}
                    >
                        {scopes
                            .filter(
                                (s) =>
                                    s === 'personal' ||
                                    (s === 'project'
                                        ? view?.can_publish_project
                                        : view?.can_publish_workspace),
                            )
                            .map((s) => (
                                <option value={s} key={s}>
                                    {t(names[s][0], names[s][1])}
                                </option>
                            ))}
                    </select>
                </label>
                <label className="block text-sm">
                    {t(
                        'Optional expiry (local time)',
                        'Validade opcional (horário local)',
                    )}
                    <Input
                        type="datetime-local"
                        value={expiry}
                        onChange={(e) => setExpiry(e.target.value)}
                    />
                </label>
                <details>
                    <summary>
                        {t('Source attribution', 'Atribuição da fonte')}
                    </summary>
                    <label className="block text-sm">
                        {t('Source type', 'Tipo de fonte')}
                        <select
                            className="w-full rounded-md border bg-background p-2"
                            value={sourceKind}
                            onChange={(e) => setSourceKind(e.target.value)}
                        >
                            <option value="manual">
                                {t('Manual statement', 'Declaração manual')}
                            </option>
                            <option value="document_revision">
                                {t(
                                    'Authorized document revision',
                                    'Revisão documental autorizada',
                                )}
                            </option>
                            <option value="source_version">
                                {t(
                                    'Authorized extracted source version',
                                    'Versão extraída de fonte autorizada',
                                )}
                            </option>
                            <option value="conversation_message">
                                {t(
                                    'My conversation message (personal only)',
                                    'Mensagem da minha conversa (somente pessoal)',
                                )}
                            </option>
                        </select>
                    </label>
                    {sourceKind !== 'manual' && (
                        <>
                            <label className="block text-sm">
                                {sourceKind === 'document_revision'
                                    ? t(
                                          'Document identifier',
                                          'Identificador do documento',
                                      )
                                    : sourceKind === 'source_version'
                                      ? t(
                                            'Source version identifier',
                                            'Identificador da versão da fonte',
                                        )
                                      : t(
                                            'Conversation identifier',
                                            'Identificador da conversa',
                                        )}
                                <Input
                                    value={firstId}
                                    onChange={(e) => setFirstId(e.target.value)}
                                />
                            </label>
                            <label className="block text-sm">
                                {sourceKind === 'document_revision'
                                    ? t(
                                          'Revision identifier',
                                          'Identificador da revisão',
                                      )
                                    : sourceKind === 'source_version'
                                      ? t(
                                            'Conversation identifier (attachments only)',
                                            'Identificador da conversa (somente anexos)',
                                        )
                                      : t(
                                            'Message identifier',
                                            'Identificador da mensagem',
                                        )}
                                <Input
                                    value={secondId}
                                    onChange={(e) =>
                                        setSecondId(e.target.value)
                                    }
                                />
                            </label>
                        </>
                    )}
                </details>
                <details className="space-y-3 rounded-md border p-3">
                    <summary className="cursor-pointer">
                        {t(
                            'Quality, applicability and review',
                            'Qualidade, aplicabilidade e revisão',
                        )}
                    </summary>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Accepting a record does not verify a claim or grant permission to act. Conflicting statements with the same claim key are flagged, not resolved automatically.',
                            'Aceitar um registro não verifica uma alegação nem concede permissão para agir. Declarações diferentes com a mesma chave de assunto são sinalizadas, sem resolução automática.',
                        )}
                    </p>
                    <label className="block text-sm">
                        {t('Memory type', 'Tipo de memória')}
                        <select
                            className="w-full rounded-md border bg-background p-2"
                            value={semanticType}
                            onChange={(e) => setSemanticType(e.target.value)}
                        >
                            {Object.entries(semanticTypes).map(
                                ([key, labels]) => (
                                    <option key={key} value={key}>
                                        {t(labels[0], labels[1])}
                                    </option>
                                ),
                            )}
                        </select>
                    </label>
                    <label className="block text-sm">
                        {t('Evidence status', 'Estado da evidência')}
                        <select
                            className="w-full rounded-md border bg-background p-2"
                            value={evidenceStatus}
                            onChange={(e) => setEvidenceStatus(e.target.value)}
                        >
                            {Object.entries(evidenceStates).map(
                                ([key, labels]) => (
                                    <option key={key} value={key}>
                                        {t(labels[0], labels[1])}
                                    </option>
                                ),
                            )}
                        </select>
                    </label>
                    {evidenceStatus === 'source_reviewed' && (
                        <label className="flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={reviewConfirmed}
                                onChange={(e) =>
                                    setReviewConfirmed(e.target.checked)
                                }
                            />
                            {t(
                                'I reviewed the linked source. This is my attestation, not independent verification.',
                                'Revisei a fonte vinculada. Esta é minha declaração, não uma verificação independente.',
                            )}
                        </label>
                    )}
                    <label className="block text-sm">
                        {t(
                            'Attribution as reported (optional)',
                            'Atribuição conforme relatada (opcional)',
                        )}
                        <Input
                            value={attributedTo}
                            maxLength={200}
                            onChange={(e) => setAttributedTo(e.target.value)}
                        />
                    </label>
                    <label className="block text-sm">
                        {t(
                            'Shared claim key for conflict review (optional)',
                            'Chave de assunto para revisão de conflitos (opcional)',
                        )}
                        <Input
                            value={claimKey}
                            maxLength={120}
                            onChange={(e) => setClaimKey(e.target.value)}
                        />
                    </label>
                    <label className="block text-sm">
                        {t(
                            'Effective from (local time)',
                            'Aplicável a partir de (horário local)',
                        )}
                        <Input
                            type="datetime-local"
                            value={effectiveFrom}
                            onChange={(e) => setEffectiveFrom(e.target.value)}
                        />
                    </label>
                    <label className="block text-sm">
                        {t(
                            'Review by (local time)',
                            'Revisar até (horário local)',
                        )}
                        <Input
                            type="datetime-local"
                            value={reviewAfter}
                            onChange={(e) => setReviewAfter(e.target.value)}
                        />
                    </label>
                    {!editing && (
                        <label className="flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={proposal}
                                onChange={(e) => {
                                    setProposal(e.target.checked);
                                    if (e.target.checked) {
                                        setScope('personal');
                                        setSourceKind('conversation_message');
                                        setSemanticType('working_hypothesis');
                                        setEvidenceStatus('model_derived');
                                    }
                                }}
                            />
                            {t(
                                'Propose selected text from my completed assistant message. Review is separate; no model call.',
                                'Propor texto selecionado de uma resposta concluída na minha conversa. A revisão é separada; sem chamada de IA.',
                            )}
                        </label>
                    )}
                    <details>
                        <summary>
                            {t(
                                'Derived-version references (advanced)',
                                'Referências de versões derivadas (avançado)',
                            )}
                        </summary>
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Optional JSON array of memory_id/version_id pairs. Sources must remain approved and accessible. Withdrawal invalidates derived use.',
                                'Array JSON opcional de pares memory_id/version_id. As fontes devem continuar aprovadas e acessíveis. A retirada invalida o uso derivado.',
                            )}
                        </p>
                        <textarea
                            className="min-h-20 w-full rounded-md border bg-background p-2 font-mono text-xs"
                            aria-label={t(
                                'Derived memory references',
                                'Referências de memória derivada',
                            )}
                            value={dependencies}
                            onChange={(e) => setDependencies(e.target.value)}
                            maxLength={2000}
                        />
                    </details>
                    {editing && (
                        <>
                            <label className="block text-sm">
                                {t(
                                    'Reason for lifecycle change',
                                    'Motivo da mudança de estado',
                                )}
                                <Input
                                    value={reason}
                                    maxLength={500}
                                    onChange={(e) => setReason(e.target.value)}
                                />
                            </label>
                            <label className="block text-sm">
                                {t(
                                    'Replacement approved memory (for superseding)',
                                    'Memória aprovada substituta (para supersessão)',
                                )}
                                <select
                                    className="w-full rounded-md border bg-background p-2"
                                    value={replacementId}
                                    onChange={(e) =>
                                        setReplacementId(e.target.value)
                                    }
                                >
                                    <option value="">
                                        {t(
                                            'Choose explicitly',
                                            'Escolha explicitamente',
                                        )}
                                    </option>
                                    {view?.items
                                        .filter(
                                            (i) =>
                                                i.id !== editing.id &&
                                                i.status === 'active' &&
                                                i.scope === editing.scope,
                                        )
                                        .map((i) => (
                                            <option key={i.id} value={i.id}>
                                                {i.title} · v{i.number}
                                            </option>
                                        ))}
                                </select>
                            </label>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    variant="outline"
                                    disabled={
                                        !consent ||
                                        editing.status === 'superseded'
                                    }
                                    onClick={() => void mutate('correct')}
                                >
                                    {t(
                                        'Save correction for review',
                                        'Salvar correção para revisão',
                                    )}
                                </Button>
                                {(
                                    [
                                        'dispute',
                                        'supersede',
                                        'restrict',
                                        'expire',
                                        'delete',
                                    ] as const
                                ).map((action) => (
                                    <Button
                                        key={action}
                                        variant="outline"
                                        disabled={
                                            !consent ||
                                            (action === 'supersede' &&
                                                (!replacementId ||
                                                    editing.status !==
                                                        'active'))
                                        }
                                        onClick={() => void mutate(action)}
                                    >
                                        {
                                            {
                                                dispute: t(
                                                    'Dispute',
                                                    'Contestar',
                                                ),
                                                supersede: t(
                                                    'Supersede',
                                                    'Substituir por outra memória',
                                                ),
                                                restrict: t(
                                                    'Restrict',
                                                    'Restringir',
                                                ),
                                                expire: t('Expire', 'Expirar'),
                                                delete: t(
                                                    'Delete from usable memory',
                                                    'Excluir da memória utilizável',
                                                ),
                                            }[action]
                                        }
                                    </Button>
                                ))}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Deletion blocks reuse and indexing, including dependent notes. Encrypted history and frozen snapshots remain; this is not erasure from backups or provider systems.',
                                    'A exclusão bloqueia reutilização e busca, inclusive de notas dependentes. Histórico cifrado e snapshots permanecem; isto não apaga backups nem sistemas de provedores.',
                                )}
                            </p>
                        </>
                    )}
                </details>
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={consent}
                        onChange={(e) => setConsent(e.target.checked)}
                    />
                    {t(
                        'I explicitly authorize this operation and the selected visibility. This does not publish knowledge or authorize external actions.',
                        'Autorizo explicitamente esta operação e a visibilidade selecionada. Isso não publica conhecimento nem autoriza ações externas.',
                    )}
                </label>
                <div className="flex flex-wrap gap-2">
                    <Button
                        disabled={
                            !consent ||
                            ['superseded', 'disputed', 'restricted'].includes(
                                editing?.status ?? '',
                            )
                        }
                        onClick={() =>
                            void mutate(proposal ? 'propose' : 'save')
                        }
                    >
                        {t('Save draft', 'Salvar rascunho')}
                    </Button>
                    {editing && (
                        <>
                            <Button
                                variant="outline"
                                disabled={
                                    !consent ||
                                    [
                                        'superseded',
                                        'disputed',
                                        'restricted',
                                        'forgotten',
                                        'expired',
                                    ].includes(editing.status)
                                }
                                onClick={() => void mutate('approve')}
                            >
                                {t(
                                    'Approve selected saved version',
                                    'Aprovar versão salva selecionada',
                                )}
                            </Button>
                            <Button
                                variant="outline"
                                disabled={!consent}
                                onClick={() => void mutate('forget')}
                            >
                                {t(
                                    'Forget for future runs',
                                    'Esquecer para próximas execuções',
                                )}
                            </Button>
                            <Button variant="ghost" onClick={() => edit(null)}>
                                {t('New memory', 'Nova memória')}
                            </Button>
                        </>
                    )}
                </div>
            </fieldset>
            <label className="block text-sm">
                {t(
                    'Filter memories by visibility',
                    'Filtrar memórias por visibilidade',
                )}
                <select
                    className="mt-1 w-full rounded-md border bg-background p-2"
                    value={scopeFilter}
                    disabled={busy || loadingMore}
                    onChange={(event) => setScopeFilter(event.target.value)}
                >
                    <option value="all">
                        {t(
                            'All authorized scopes',
                            'Todos os escopos autorizados',
                        )}
                    </option>
                    {scopes.map((value) => (
                        <option key={value} value={value}>
                            {t(names[value][0], names[value][1])}
                        </option>
                    ))}
                </select>
            </label>
            <p className="text-xs text-muted-foreground">
                {t(
                    'The list can change as records are edited. Reload it to see the latest order.',
                    'A lista pode mudar enquanto registros são editados. Recarregue para ver a ordem atualizada.',
                )}
            </p>
            {!view && !error && (
                <p role="status">
                    {t('Loading memories…', 'Carregando memórias…')}
                </p>
            )}
            <ul className="space-y-3">
                {view?.items.map((item) => (
                    <li
                        key={item.id}
                        className="space-y-2 rounded-lg border p-4"
                    >
                        <h2 className="font-medium">
                            {item.title ||
                                (item.status === 'deleted'
                                    ? t('Deleted memory', 'Memória excluída')
                                    : t(
                                          'Source unavailable',
                                          'Fonte indisponível',
                                      ))}
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {names[item.scope as keyof typeof names]
                                ? translateUi(
                                      names[
                                          item.scope as keyof typeof names
                                      ][0],
                                      names[
                                          item.scope as keyof typeof names
                                      ][1],
                                  )
                                : undefined}{' '}
                            · v{item.number} ·{' '}
                            {{
                                active: t('Approved', 'Aprovada'),
                                draft: t('Draft', 'Rascunho'),
                                forgotten: t('Forgotten', 'Esquecida'),
                                expired: t('Expired', 'Expirada'),
                                proposed: t(
                                    'Proposal awaiting review',
                                    'Proposta aguardando revisão',
                                ),
                                corrected: t(
                                    'Correction awaiting review',
                                    'Correção aguardando revisão',
                                ),
                                disputed: t(
                                    'Disputed; not supplied',
                                    'Contestada; não fornecida',
                                ),
                                restricted: t(
                                    'Restricted; not supplied',
                                    'Restrita; não fornecida',
                                ),
                                superseded: t(
                                    'Superseded; historical only',
                                    'Substituída; somente histórica',
                                ),
                                deleted: t(
                                    'Deleted from usable memory',
                                    'Excluída da memória utilizável',
                                ),
                                review_due_or_not_effective: t(
                                    'Review due or not effective yet',
                                    'Revisão pendente ou ainda não aplicável',
                                ),
                                source_unavailable: t(
                                    'Source unavailable; text withheld',
                                    'Fonte indisponível; texto oculto',
                                ),
                            }[item.status] ?? item.status}
                            {item.expires_at &&
                                ` · ${t('Expires', 'Expira')}: ${item.expires_at}`}
                        </p>
                        {item.metadata && (
                            <p className="text-xs text-muted-foreground">
                                {(semanticTypes[item.metadata.type ?? '']
                                    ? translateUi(
                                          semanticTypes[
                                              item.metadata.type ?? ''
                                          ][0],
                                          semanticTypes[
                                              item.metadata.type ?? ''
                                          ][1],
                                      )
                                    : undefined) ??
                                    t(
                                        'Unclassified attributed record',
                                        'Registro atribuído sem classificação',
                                    )}{' '}
                                ·{' '}
                                {(evidenceStates[
                                    item.metadata.evidence_status ?? ''
                                ]
                                    ? translateUi(
                                          evidenceStates[
                                              item.metadata.evidence_status ??
                                                  ''
                                          ][0],
                                          evidenceStates[
                                              item.metadata.evidence_status ??
                                                  ''
                                          ][1],
                                      )
                                    : undefined) ??
                                    t(
                                        'Not independently verified',
                                        'Sem verificação independente',
                                    )}
                            </p>
                        )}
                        <p className="text-sm whitespace-pre-wrap">
                            {item.text}
                        </p>
                        <details className="text-sm">
                            <summary>
                                {t('Source reference', 'Referência da fonte')}
                            </summary>
                            <p className="text-muted-foreground">
                                {(
                                    {
                                        manual: t(
                                            'Manual statement',
                                            'Declaração manual',
                                        ),
                                        document_revision: t(
                                            'Document revision',
                                            'Revisão de documento',
                                        ),
                                        source_version: t(
                                            'Extracted source version',
                                            'Versão de fonte extraída',
                                        ),
                                        conversation_message: t(
                                            'Conversation message',
                                            'Mensagem da conversa',
                                        ),
                                        retained_private_history: t(
                                            'Unavailable',
                                            'Indisponível',
                                        ),
                                    } as Record<string, string>
                                )[item.source.kind] ??
                                    t('Unavailable', 'Indisponível')}
                            </p>
                            {(
                                [
                                    'document_id',
                                    'revision_id',
                                    'source_id',
                                    'conversation_id',
                                    'message_id',
                                ] as const
                            ).map((key) =>
                                item.source[key] ? (
                                    <p
                                        key={key}
                                        className="text-xs break-all text-muted-foreground"
                                    >
                                        {key}: {item.source[key]}
                                    </p>
                                ) : null,
                            )}
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Access to a linked source is checked separately. A reference is not independent verification.',
                                    'O acesso à fonte vinculada é verificado separadamente. Uma referência não é verificação independente.',
                                )}
                            </p>
                        </details>
                        {item.can_edit && (
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => edit(item)}
                            >
                                {t(
                                    'Select for editing / approval',
                                    'Selecionar para edição / aprovação',
                                )}
                            </Button>
                        )}
                        <details>
                            <summary className="text-sm">
                                {t(
                                    'Operation history',
                                    'Histórico de operações',
                                )}
                            </summary>
                            <ul className="text-xs">
                                {item.history.map((h, i) => (
                                    <li key={i}>
                                        {{
                                            save: t(
                                                'Saved draft',
                                                'Rascunho salvo',
                                            ),
                                            approve: t('Approved', 'Aprovada'),
                                            propose: t(
                                                'Proposed for review',
                                                'Proposta para revisão',
                                            ),
                                            correct: t(
                                                'Correction saved for review',
                                                'Correção salva para revisão',
                                            ),
                                            dispute: t(
                                                'Disputed',
                                                'Contestada',
                                            ),
                                            supersede: t(
                                                'Superseded',
                                                'Substituída',
                                            ),
                                            restrict: t(
                                                'Restricted',
                                                'Restrita',
                                            ),
                                            expire: t('Expired', 'Expirada'),
                                            delete: t(
                                                'Deleted from usable memory',
                                                'Excluída da memória utilizável',
                                            ),
                                            forget: t(
                                                'Forgotten for future runs',
                                                'Esquecida para próximas execuções',
                                            ),
                                        }[h.action] ?? h.action}{' '}
                                        · {h.created_at}
                                        {h.note && (
                                            <p className="mt-1 whitespace-pre-wrap">
                                                {h.note}
                                            </p>
                                        )}
                                        {h.result?.version_id &&
                                            item.status !== 'deleted' && (
                                                <Button
                                                    variant="link"
                                                    disabled={busy}
                                                    onClick={() => {
                                                        setBusy(true);
                                                        void api<{
                                                            title: string;
                                                            text: string;
                                                            number: number;
                                                        }>(
                                                            `${path}/memories/${item.id}/versions/${h.result?.version_id}`,
                                                        )
                                                            .then(setHistorical)
                                                            .catch(() =>
                                                                setError(
                                                                    t(
                                                                        'Historical version or source unavailable.',
                                                                        'Versão histórica ou fonte indisponível.',
                                                                    ),
                                                                ),
                                                            )
                                                            .finally(() =>
                                                                setBusy(false),
                                                            );
                                                    }}
                                                >
                                                    {t(
                                                        'Read saved version',
                                                        'Ler versão salva',
                                                    )}
                                                </Button>
                                            )}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    </li>
                ))}
            </ul>
            {view?.next_offset !== null && view?.next_offset !== undefined && (
                <Button
                    variant="outline"
                    disabled={busy || loadingMore}
                    onClick={() => void loadMore()}
                >
                    {loadingMore
                        ? t('Loading…', 'Carregando…')
                        : t('Load more memories', 'Carregar mais memórias')}
                </Button>
            )}
            {historical && (
                <section
                    className="space-y-2 rounded-md border p-4"
                    aria-label={t(
                        'Historical memory version',
                        'Versão histórica da memória',
                    )}
                >
                    <h2 className="font-medium">
                        {historical.title} · v{historical.number}
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Historical read-only content, not current decision authority.',
                            'Conteúdo histórico somente leitura, não é autoridade de decisão atual.',
                        )}
                    </p>
                    <p className="whitespace-pre-wrap">{historical.text}</p>
                    <Button variant="ghost" onClick={() => setHistorical(null)}>
                        {t('Close', 'Fechar')}
                    </Button>
                </section>
            )}
            {view?.items.length === 0 && (
                <p>
                    {t(
                        'No memories in this scope.',
                        'Sem memórias neste escopo.',
                    )}
                </p>
            )}
        </div>
    );
}
