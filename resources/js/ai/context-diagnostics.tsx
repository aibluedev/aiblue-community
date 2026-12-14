import { useT } from '@/platform/i18n';
import { Link } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { api, base, humanError, type Workspace } from './api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Model = { provider: string; id: string; context_tokens: number };
type Account = {
    allowance: number;
    settled: number;
    reserved: number;
    active_holds: number;
    uncertain_holds: number;
    available: number;
    usage_counter_difference: number;
    hold_counter_difference: number;
    holds: { run_id: string; units: number; provider: string }[];
};
type Result = {
    recent_rejections?: {
        id: string;
        reason: string;
        created_at: string;
        diagnostics: {
            provider: string;
            model: string;
            allowance?: {
                limit: number;
                settled: number;
                reserved: number;
                available: number;
                required: number;
            } | null;
            context?: {
                estimated_admission_units: number;
                configured_context_limit: number;
                measured_serialized_bytes: number;
                reasoning_and_output_reserve: number;
            } | null;
        };
    }[];
    accounting?: { project: Account; provider: Account };
    next_reservation?: {
        method: string;
        requires_provider_input_count: boolean;
        required_units: number | null;
        project_shortfall: number | null;
        provider_shortfall: number | null;
    };
    empty_conversation_context?: {
        estimated_admission_units: number;
        fits: boolean;
    };
    effective_output_limit?: number;
    instruction_integrity?: {
        core_occurrences: number;
        duplicate_verbatim_core: boolean;
    };
    project_budget?: { limit: number; used: number; reserved: number };
    admission?: {
        count_before_generation: boolean;
        available_units: number;
        legacy_required_units: number;
        legacy_shortfall_units: number;
        usage_ledger_sum: number;
        held_ledger_sum: number;
        latest_counts: {
            run_id: string;
            required_units: number;
            input_tokens: number;
            output_cap: number;
            at: string;
        }[];
        adjustment_path: string;
    };
    reservation_plan?: {
        internal_reasoning_reserve_per_native_turn?: number;
        reasoning_reserve_is_estimate?: boolean;
        per_attempt_units: number;
        native_turn_factor: number;
        maximum_client_attempts: number;
        previous_upfront_units: number;
    };
    budget: {
        measured_tokens: null;
        estimated_admission_units: number;
        measured_serialized_bytes: number;
        core_bytes: number;
        project_instruction_bytes: number;
        history_serialized_bytes: number;
        evidence_serialized_bytes: number;
        tool_definition_reserve: number;
        reasoning_and_output_reserve: number;
        safety_margin: number;
        configured_context_limit: number;
        documented_context_limit: number | null;
        fits: boolean;
        remaining_units: number;
    };
    core: { version: string; sha256: string; bytes: number } | null;
    provider: string;
    model: string;
};
export default function ContextDiagnostics({
    workspace,
    project,
    models,
    conversations,
    profileId,
}: {
    workspace: Workspace;
    project: { id: string };
    models: Model[];
    conversations: { id: string; title: string }[];
    pt: boolean;
    profileId?: string;
}) {
    const translateUi = useT();
    const t = translateUi,
        root = base(workspace),
        path = `${root}/projects/${project.id}`;
    const [selection, setSelection] = useState(
            models[0] ? `${models[0].provider}:${models[0].id}` : '',
        ),
        [conversation, setConversation] = useState(''),
        [input, setInput] = useState(''),
        [result, setResult] = useState<Result | null>(null),
        [busy, setBusy] = useState(false),
        [error, setError] = useState('');
    const [web, setWeb] = useState(false);
    const guard = useRef(false);
    const rows: [keyof Result['budget'], string][] = [
        [
            'core_bytes',
            t('Private Core · measured bytes', 'Core privado · bytes medidos'),
        ],
        [
            'project_instruction_bytes',
            t(
                'Project instructions/packages · bytes',
                'Instruções/pacotes do projeto · bytes',
            ),
        ],
        [
            'history_serialized_bytes',
            t('History · serialized bytes', 'Histórico · bytes serializados'),
        ],
        [
            'evidence_serialized_bytes',
            t(
                'Attachments and selected knowledge · bytes',
                'Anexos e conhecimento selecionado · bytes',
            ),
        ],
        [
            'measured_serialized_bytes',
            t(
                'Complete serialized request · measured bytes',
                'Solicitação serializada completa · bytes medidos',
            ),
        ],
        [
            'tool_definition_reserve',
            t(
                'Tool definition allowance · estimated',
                'Reserva de definições de ferramentas · estimada',
            ),
        ],
        [
            'reasoning_and_output_reserve',
            t(
                'Reasoning + answer · configured token reservation',
                'Raciocínio + resposta · reserva configurada de tokens',
            ),
        ],
        [
            'safety_margin',
            t('Safety margin · estimated', 'Margem de segurança · estimada'),
        ],
        [
            'estimated_admission_units',
            t(
                'Total conservative admission estimate',
                'Estimativa conservadora total de admissão',
            ),
        ],
        [
            'configured_context_limit',
            t('Application context limit', 'Limite de contexto da aplicação'),
        ],
        [
            'documented_context_limit',
            t(
                'Official model ceiling (not account entitlement)',
                'Teto oficial do modelo (não garante acesso da conta)',
            ),
        ],
    ];
    return (
        <section className="surface space-y-4 p-5">
            <h2 className="font-medium">
                {t(
                    'Context budget diagnostics',
                    'Diagnóstico do orçamento de contexto',
                )}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Administrator-only aggregate counts. No provider request or spending occurs. The full runtime is preserved; this does not expose Core text.',
                    'Contagens agregadas somente para administradores. Não faz chamada ao provedor nem gera gasto. O runtime integral é preservado; isto não expõe o texto Core.',
                )}
            </p>
            <form
                className="space-y-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (guard.current) return;
                    guard.current = true;
                    setBusy(true);
                    setError('');
                    const model = models.find(
                        (m) => `${m.provider}:${m.id}` === selection,
                    );
                    if (!model) {
                        guard.current = false;
                        setBusy(false);
                        return;
                    }
                    void api<Result>(`${path}/context-budget`, {
                        provider: model.provider,
                        model: model.id,
                        input,
                        web_search: web,
                        ...(conversation
                            ? { conversation_id: conversation }
                            : {}),
                        ...(profileId ? { test_profile_id: profileId } : {}),
                    })
                        .then(setResult)
                        .catch((e) =>
                            setError(
                                translateUi(
                                    humanError(
                                        e instanceof Error
                                            ? e.message
                                            : 'request_failed',
                                        false,
                                    ),
                                    humanError(
                                        e instanceof Error
                                            ? e.message
                                            : 'request_failed',
                                        true,
                                    ),
                                ),
                            ),
                        )
                        .finally(() => {
                            guard.current = false;
                            setBusy(false);
                        });
                }}
            >
                <Label htmlFor="context-diagnostic-model">
                    {t(
                        'Model to check (does not change Chat selection)',
                        'Modelo a conferir (não muda o modelo no Chat)',
                    )}
                </Label>
                <select
                    id="context-diagnostic-model"
                    className="w-full rounded-lg border bg-background p-2"
                    value={selection}
                    onChange={(e) => {
                        setSelection(e.target.value);
                        setResult(null);
                    }}
                >
                    {!models.length && (
                        <option value="">
                            {t(
                                'Configure an integration first',
                                'Configure primeiro uma integração',
                            )}
                        </option>
                    )}
                    {models.map((m) => (
                        <option
                            key={`${m.provider}:${m.id}`}
                            value={`${m.provider}:${m.id}`}
                        >
                            {m.provider} · {m.id} ·{' '}
                            {m.context_tokens.toLocaleString()}
                        </option>
                    ))}
                </select>
                <Label htmlFor="context-diagnostic-conversation">
                    {t('Authorized conversation', 'Conversa autorizada')}
                </Label>
                <select
                    id="context-diagnostic-conversation"
                    className="w-full rounded-lg border bg-background p-2"
                    value={conversation}
                    onChange={(e) => {
                        setConversation(e.target.value);
                        setResult(null);
                    }}
                >
                    <option value="">
                        {t(
                            'New conversation (empty history)',
                            'Nova conversa (histórico vazio)',
                        )}
                    </option>
                    {conversations.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.title}
                        </option>
                    ))}
                </select>
                <Label htmlFor="context-diagnostic-input">
                    {t(
                        'Next message (optional, never sent)',
                        'Próxima mensagem (opcional, nunca enviada)',
                    )}
                </Label>
                <Input
                    id="context-diagnostic-input"
                    value={input}
                    onChange={(e) => {
                        setInput(e.target.value);
                        setResult(null);
                    }}
                    maxLength={6000}
                />
                <label className="flex gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={web}
                        onChange={(e) => {
                            setWeb(e.target.checked);
                            setResult(null);
                        }}
                    />
                    {t(
                        'Include native search allowance (does not execute search)',
                        'Incluir reserva de pesquisa nativa (não executa pesquisa)',
                    )}
                </label>
                <Button disabled={busy || !selection}>
                    {busy
                        ? t('Checking…', 'Conferindo…')
                        : t(
                              'Check complete context',
                              'Conferir contexto integral',
                          )}
                </Button>
            </form>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {result && (
                <div className="space-y-3">
                    <p
                        role="status"
                        className={
                            result.budget.fits ||
                            result.next_reservation
                                ?.requires_provider_input_count
                                ? 'text-sm'
                                : 'text-sm text-destructive'
                        }
                    >
                        {result.next_reservation?.requires_provider_input_count
                            ? t(
                                  'This path requires the official input count before generation. The byte estimate below does not itself reject the request.',
                                  'Este caminho exige a contagem oficial da entrada antes da geração. A estimativa em bytes abaixo não recusa a solicitação por si só.',
                              )
                            : result.budget.fits
                              ? t(
                                    'Fits the configured conservative admission limit. This is not an exact tokenizer measurement.',
                                    'Cabe no limite conservador configurado. Não é uma medição exata do tokenizador.',
                                )
                              : t(
                                    'Does not fit. No provider call was made. No instructions were truncated or removed.',
                                    'Não cabe. Nenhuma chamada ao provedor foi feita. Nenhuma instrução foi cortada ou removida.',
                                )}
                    </p>
                    <dl className="space-y-2 text-sm">
                        {rows.map(([key, label]) => (
                            <div
                                className="flex flex-wrap justify-between gap-2 border-b py-2"
                                key={key}
                            >
                                <dt>{label}</dt>
                                <dd className="font-mono">
                                    {typeof result.budget[key] === 'number'
                                        ? result.budget[key].toLocaleString()
                                        : t(
                                              'Not established',
                                              'Não estabelecido',
                                          )}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Text bytes are measured; admission uses serialized UTF-8 bytes plus explicit allowances. It is a heuristic, not a model tokenizer count or a stable conversion ratio. Output reservation includes reasoning, not an additional measured reasoning count. Component byte rows are explanatory subsets, not additive to complete request bytes.',
                            'Bytes de texto são medidos; a admissão usa bytes UTF-8 serializados mais reservas explícitas. É uma heurística, não contagem do tokenizador nem proporção estável de conversão. A saída inclui raciocínio; não é contagem medida adicional. As linhas de componentes são subconjuntos explicativos, não devem ser somadas aos bytes da solicitação completa.',
                        )}
                    </p>
                    {result.empty_conversation_context && (
                        <p className="text-sm">
                            {t(
                                'Empty conversation with the same fixed configuration',
                                'Conversa vazia com a mesma configuração fixa',
                            )}
                            :{' '}
                            {result.empty_conversation_context.estimated_admission_units.toLocaleString()}{' '}
                            {t('estimated units', 'unidades estimadas')} ·{' '}
                            {result.empty_conversation_context.fits
                                ? t(
                                      'fits the heuristic bound',
                                      'cabe no limite heurístico',
                                  )
                                : result.next_reservation
                                        ?.requires_provider_input_count
                                  ? t(
                                        'exceeds the heuristic; the official counter decides admission',
                                        'excede a heurística; o contador oficial decide a admissão',
                                    )
                                  : t(
                                        'also exceeds the heuristic bound; a new chat alone will not solve it',
                                        'também excede o limite heurístico; uma nova conversa sozinha não resolve',
                                    )}
                            .{' '}
                            {t(
                                'Effective response cap',
                                'Teto de resposta efetivo',
                            )}
                            : {result.effective_output_limit?.toLocaleString()}.{' '}
                            {t(
                                'Verbatim Core occurrences',
                                'Ocorrências do Core integral',
                            )}
                            : {result.instruction_integrity?.core_occurrences}.
                        </p>
                    )}
                    {result.accounting && (
                        <section className="space-y-3 rounded-lg border p-3 text-sm">
                            <h3 className="font-medium">
                                {t(
                                    'Project and workspace/provider allowances',
                                    'Limites do projeto e workspace/provedor',
                                )}
                            </h3>
                            {(['project', 'provider'] as const).map((scope) => {
                                const account = result.accounting![scope];
                                return (
                                    <div key={scope} className="space-y-1">
                                        <h4>
                                            {scope === 'project'
                                                ? t('Project', 'Projeto')
                                                : `${t('Workspace/provider', 'Workspace/provedor')}: ${result.provider}`}
                                        </h4>
                                        <p>
                                            {t(
                                                'Allowance / settled / active holds / uncertain holds / available',
                                                'Limite / liquidado / reservas ativas / reservas incertas / disponível',
                                            )}
                                            :{' '}
                                            {[
                                                account.allowance,
                                                account.settled,
                                                account.active_holds,
                                                account.uncertain_holds,
                                                account.available,
                                            ]
                                                .map((n) => n.toLocaleString())
                                                .join(' / ')}
                                        </p>
                                        <p>
                                            {t(
                                                'Counter differences: usage / holds',
                                                'Diferenças dos contadores: uso / reservas',
                                            )}
                                            : {account.usage_counter_difference}{' '}
                                            / {account.hold_counter_difference}
                                        </p>
                                        {account.holds.map((hold) => (
                                            <p
                                                key={hold.run_id}
                                                className="text-xs break-all"
                                            >
                                                {hold.run_id} · {hold.provider}{' '}
                                                · {hold.units.toLocaleString()}
                                            </p>
                                        ))}
                                    </div>
                                );
                            })}
                            <p>
                                {t('Next reservation', 'Próxima reserva')}:{' '}
                                {result.next_reservation?.required_units ===
                                null
                                    ? t(
                                          'exact provider input count + effective response cap, calculated by the worker before generation',
                                          'entrada contada pelo provedor + teto efetivo, calculado pelo worker antes da geração',
                                      )
                                    : result.next_reservation?.required_units?.toLocaleString()}
                                .
                            </p>
                            {result.next_reservation?.required_units !==
                                null && (
                                <p>
                                    {t(
                                        'Project / provider shortfall',
                                        'Falta no projeto / provedor',
                                    )}
                                    :{' '}
                                    {result.next_reservation?.project_shortfall?.toLocaleString()}{' '}
                                    /{' '}
                                    {result.next_reservation?.provider_shortfall?.toLocaleString()}
                                </p>
                            )}
                            {!!result.reservation_plan
                                ?.reasoning_reserve_is_estimate && (
                                <p className="text-xs" role="note">
                                    {t(
                                        'Internal reasoning estimate per native turn',
                                        'Estimativa interna de raciocínio por rodada nativa',
                                    )}
                                    :{' '}
                                    {result.reservation_plan.internal_reasoning_reserve_per_native_turn?.toLocaleString()}
                                    .{' '}
                                    {t(
                                        'Included in this reservation. The provider does not enforce this estimate; a request may exceed it.',
                                        'Incluída nesta reserva. O provedor não impõe esta estimativa; uma execução pode ultrapassá-la.',
                                    )}
                                </p>
                            )}
                            <p className="text-xs">
                                {t(
                                    'Reservation units are not measured or billed tokens. Adjustments require an explicit administrator save in project controls or API Integrations; no limit or hold is changed here.',
                                    'Unidades de reserva não são tokens medidos ou faturados. Ajustes exigem salvamento explícito pelo administrador nos controles do projeto ou Integrações de API; nenhum limite ou reserva é alterado aqui.',
                                )}
                            </p>
                        </section>
                    )}
                    {!!result.recent_rejections?.length && (
                        <details className="rounded-lg border p-3 text-sm">
                            <summary>
                                {t(
                                    'Requests rejected before generation',
                                    'Solicitações recusadas antes da geração',
                                )}{' '}
                                ({result.recent_rejections.length})
                            </summary>
                            {result.recent_rejections.map((rejection) => (
                                <div
                                    key={rejection.id}
                                    className="mt-3 space-y-1 break-words"
                                >
                                    <p className="font-mono text-xs">
                                        {rejection.id} · {rejection.created_at}
                                    </p>
                                    <p>
                                        {rejection.diagnostics.provider} ·{' '}
                                        {rejection.diagnostics.model}:{' '}
                                        {translateUi(
                                            humanError(rejection.reason, false),
                                            humanError(rejection.reason, true),
                                        )}
                                    </p>
                                    {rejection.diagnostics.allowance && (
                                        <p className="text-xs">
                                            {t(
                                                'Required / available / allowance / settled / reserved at admission',
                                                'Necessário / disponível / limite / registrado / reservado na admissão',
                                            )}
                                            {' · '}
                                            {[
                                                rejection.diagnostics.allowance
                                                    .required,
                                                rejection.diagnostics.allowance
                                                    .available,
                                                rejection.diagnostics.allowance
                                                    .limit,
                                                rejection.diagnostics.allowance
                                                    .settled,
                                                rejection.diagnostics.allowance
                                                    .reserved,
                                            ]
                                                .map((n) => n.toLocaleString())
                                                .join(' / ')}
                                        </p>
                                    )}
                                    {rejection.diagnostics.context && (
                                        <p className="text-xs">
                                            {t(
                                                'Estimated total / configured context / serialized bytes / output cap',
                                                'Total estimado / contexto configurado / bytes serializados / teto de saída',
                                            )}
                                            :{' '}
                                            {[
                                                rejection.diagnostics.context
                                                    .estimated_admission_units,
                                                rejection.diagnostics.context
                                                    .configured_context_limit,
                                                rejection.diagnostics.context
                                                    .measured_serialized_bytes,
                                                rejection.diagnostics.context
                                                    .reasoning_and_output_reserve,
                                            ]
                                                .map((n) => n.toLocaleString())
                                                .join(' / ')}
                                        </p>
                                    )}
                                </div>
                            ))}
                        </details>
                    )}
                    {result.admission && (
                        <section className="space-y-2 rounded-lg border p-3 text-sm">
                            <h3 className="font-medium">
                                {t(
                                    'Project budget admission',
                                    'Admissão do orçamento do projeto',
                                )}
                            </h3>
                            <p>
                                {t(
                                    'Allowance / settled usage / total reserved / available',
                                    'Limite / uso registrado / total reservado / disponível',
                                )}
                                :{' '}
                                {result.project_budget?.limit.toLocaleString()}{' '}
                                / {result.project_budget?.used.toLocaleString()}{' '}
                                /{' '}
                                {result.project_budget?.reserved.toLocaleString()}{' '}
                                /{' '}
                                {result.admission.available_units.toLocaleString()}
                            </p>
                            <p className="text-xs">
                                {result.admission.count_before_generation
                                    ? t(
                                          'This request uses the OpenAI input count endpoint plus the bounded output cap. The worker counts the exact assembled input before generation and reserves atomically. Context capacity is independent. A count is not billed usage.',
                                          'Esta solicitação usa a contagem OpenAI da entrada montada mais o teto de saída. O worker conta antes da geração e reserva atomicamente. A capacidade de contexto é independente. Contagem não é uso faturado.',
                                      )
                                    : t(
                                          'This tool/provider path retains its conservative configured ceiling; no validated bounded counter is available here.',
                                          'Este caminho de ferramentas/provedor mantém o teto conservador configurado; não há contador limitado validado aqui.',
                                      )}
                            </p>
                            <p>
                                {t(
                                    'Conservative ceiling / shortfall',
                                    'Teto conservador / valor faltante',
                                )}
                                :{' '}
                                {result.admission.legacy_required_units.toLocaleString()}{' '}
                                /{' '}
                                {result.admission.legacy_shortfall_units.toLocaleString()}{' '}
                                {t(
                                    'reservation units, not billed tokens',
                                    'unidades de reserva, não tokens faturados',
                                )}
                            </p>
                            {result.admission.latest_counts.map((c) => (
                                <p key={c.run_id} className="text-xs">
                                    {c.at} ·{' '}
                                    {t(
                                        'Counted input + output cap',
                                        'Entrada contada + teto de saída',
                                    )}
                                    : {c.input_tokens.toLocaleString()} +{' '}
                                    {c.output_cap.toLocaleString()} ={' '}
                                    {c.required_units.toLocaleString()} ·{' '}
                                    {t('Current shortfall', 'Falta atual')}:{' '}
                                    {Math.max(
                                        0,
                                        c.required_units -
                                            result.admission!.available_units,
                                    ).toLocaleString()}
                                </p>
                            ))}
                            <p className="text-xs">
                                {t(
                                    'Ledger sums: settled / held',
                                    'Somas dos registros: uso / retenção',
                                )}
                                :{' '}
                                {result.admission.usage_ledger_sum.toLocaleString()}{' '}
                                /{' '}
                                {result.admission.held_ledger_sum.toLocaleString()}
                            </p>
                            <p className="text-xs">
                                {t(
                                    'Authorized adjustment path (administrator decision only)',
                                    'Caminho de ajuste autorizado (decisão exclusiva do administrador)',
                                )}
                                :{' '}
                                {t(
                                    'Configure assistant → Advanced → Administrator controls → Project token budget',
                                    result.admission.adjustment_path,
                                )}
                            </p>
                        </section>
                    )}
                    {result.core && (
                        <p className="text-xs break-all">
                            Core {result.core.version} ·{' '}
                            {result.core.bytes.toLocaleString()} bytes · SHA256{' '}
                            {result.core.sha256}
                        </p>
                    )}
                    <p className="text-sm">
                        {t(
                            'If supported by the verified model/account and existing spending limits, explicitly adjust the integration context limit to at least',
                            'Se suportado pelo modelo/conta verificados e pelos limites de gasto existentes, ajuste explicitamente o contexto na integração para pelo menos',
                        )}{' '}
                        {Math.ceil(
                            result.budget.estimated_admission_units / 1000,
                        ) * 1000}
                        .{' '}
                        {t(
                            'On counted plain-chat requests, changing context capacity does not change the amount reserved. Uncounted native-tool paths keep their conservative ceiling. The Core binding and Chat model stay unchanged.',
                            'Em mensagens com contagem, alterar a capacidade de contexto não muda o valor reservado. Caminhos nativos sem contador mantêm o teto conservador. O vínculo Core e o modelo do Chat permanecem iguais.',
                        )}
                    </p>
                    <Button variant="outline" asChild>
                        <Link href={`${root}/integrations`}>
                            {t(
                                'Review API Integrations',
                                'Revisar integrações de API',
                            )}
                        </Link>
                    </Button>
                </div>
            )}
        </section>
    );
}
