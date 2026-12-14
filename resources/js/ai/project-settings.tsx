import { useT } from '@/platform/i18n';
import { Link, router, usePage } from '@inertiajs/react';
import { Settings } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { api, base, humanError } from '@/ai/api';
import type { ProjectProps } from '@/ai/types';
import LongTextEditor from '@/ai/long-text-editor';
import WorkspaceInheritance from '@/ai/workspace-inheritance';
import ProjectContextEditor from '@/ai/project-context';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Configuration = {
    name: string;
    instructions: string;
    goal: string;
    tone: string;
    language: string;
    knowledge: boolean;
    web_search: boolean;
};
type Draft = {
    lock_version: number;
    configuration: Configuration;
    versions: { id: string; version: number }[];
    legacy_default_candidate: boolean;
    legacy_acceptance_candidate: boolean;
    acceptance_clean_goal: string;
    neutral_default: string;
};

export default function ProjectSettings({
    props,
    selection,
    onTest,
}: {
    props: ProjectProps;
    selection: string;
    onTest: (id: string) => void;
}) {
    const translateUi = useT();
    const page = usePage<{ auth: { user: { id: number } } }>();
    const pt = page.props.locale === 'pt_BR',
        t = translateUi;
    const path = `${base(props.workspace)}/projects/${props.project.id}`;
    const [tabId] = useState(() => {
        try {
            const key = 'aiblue-assistant-tab';
            const id = sessionStorage.getItem(key) ?? crypto.randomUUID();
            sessionStorage.setItem(key, id);
            return id;
        } catch {
            return crypto.randomUUID();
        }
    });
    const backup = `aiblue-assistant:${page.props.auth.user.id}:${props.project.id}:${tabId}`;
    const [open, setOpen] = useState(false),
        [draft, setDraft] = useState<Draft | null>(null),
        [data, setData] = useState<Configuration | null>(null),
        [recovery, setRecovery] = useState<Configuration | null>(null),
        [error, setError] = useState(''),
        [status, setStatus] = useState(''),
        [busy, setBusy] = useState(false);
    const latestData = useRef<Configuration | null>(null);
    useEffect(() => {
        latestData.current = data;
    }, [data]);
    const trigger = useRef<HTMLButtonElement>(null),
        server = useRef<Draft | null>(null),
        queue = useRef<Promise<void>>(Promise.resolve()),
        pending = useRef<{ json: string; key: string } | null>(null),
        active = useRef(false);
    useEffect(() => {
        if (!open) return;
        let cancelled = false;
        setError('');
        setStatus('');
        setData(null);
        setDraft(null);
        void api<Draft>(`${path}/assistant`)
            .then((result) => {
                if (cancelled) return;
                server.current = result;
                setDraft(result);
                setData(result.configuration);
                try {
                    const saved = localStorage.getItem(backup);
                    setRecovery(
                        saved && saved !== JSON.stringify(result.configuration)
                            ? (JSON.parse(saved) as Configuration)
                            : null,
                    );
                } catch {
                    setRecovery(null);
                }
            })
            .catch((e) => {
                if (!cancelled)
                    setError(
                        translateUi(
                            humanError(e.message, false),
                            humanError(e.message, true),
                        ),
                    );
            });
        return () => {
            cancelled = true;
        };
    }, [open, path, backup, pt]);
    const persist = (value: Configuration) => {
        const operation = queue.current
            .catch(() => {})
            .then(async () => {
                const current = server.current;
                if (
                    !current ||
                    JSON.stringify(value) ===
                        JSON.stringify(current.configuration)
                )
                    return;
                const json = JSON.stringify(value);
                if (pending.current?.json !== json)
                    pending.current = { json, key: crypto.randomUUID() };
                const saved = await api<Draft>(
                    `${path}/instructions/assistant`,
                    {
                        configuration: value,
                        expected_version: current.lock_version,
                    },
                    pending.current.key,
                );
                server.current = saved;
                setDraft(saved);
                pending.current = null;
            });
        queue.current = operation;
        return operation;
    };
    useEffect(() => {
        if (!open || !data || !draft || busy) return;
        if (
            JSON.stringify(data) ===
            JSON.stringify(server.current?.configuration)
        )
            return;
        try {
            localStorage.setItem(backup, JSON.stringify(data));
        } catch {
            /* Server remains the durable copy. */
        }
        setStatus(t('Draft changes', 'Alterações no rascunho'));
        const timer = setTimeout(() => {
            void persist(data)
                .then(
                    () =>
                        JSON.stringify(server.current?.configuration) ===
                            JSON.stringify(latestData.current) &&
                        setStatus(
                            t(
                                'Draft saved · not active yet',
                                'Rascunho salvo · ainda não aplicado',
                            ),
                        ),
                )
                .catch((e) =>
                    setError(
                        translateUi(
                            humanError(e.message, false),
                            humanError(e.message, true),
                        ),
                    ),
                );
        }, 1800);
        return () => clearTimeout(timer);
        // persist reads the serialized server pointer, not the render's lock version.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data, open, busy, backup, pt]);
    const change = <K extends keyof Configuration>(
        key: K,
        value: Configuration[K],
    ) =>
        setData((previous) =>
            previous ? { ...previous, [key]: value } : previous,
        );
    const save = async () => {
        if (!data || active.current) return;
        active.current = true;
        setBusy(true);
        setError('');
        setStatus(t('Saving…', 'Salvando…'));
        try {
            await persist(data);
            const model = props.models.find((m) => m.selection === selection);
            const result = await api<{ activated: boolean; problem?: string }>(
                `${path}/assistant`,
                {
                    expected_version: server.current!.lock_version,
                    ...(model
                        ? {
                              provider: model.provider ?? 'openai',
                              model: model.id,
                          }
                        : {}),
                },
            );
            if (!result.activated) {
                setError(
                    translateUi(
                        humanError(result.problem ?? 'request_failed', false),
                        humanError(result.problem ?? 'request_failed', true),
                    ),
                );
                setStatus(
                    t(
                        'Draft saved. Active instructions were preserved.',
                        'Rascunho salvo. As instruções ativas foram preservadas.',
                    ),
                );
                return;
            }
            const fresh = await api<Draft>(`${path}/assistant`);
            server.current = fresh;
            setDraft(fresh);
            try {
                localStorage.removeItem(backup);
            } catch {
                /* Optional recovery only. */
            }
            setRecovery(null);
            setStatus(
                t('Changes saved and applied', 'Alterações salvas e aplicadas'),
            );
            onTest('');
            router.reload();
        } catch (e) {
            setError(
                translateUi(
                    humanError(
                        e instanceof Error ? e.message : 'request_failed',
                        false,
                    ),
                    humanError(
                        e instanceof Error ? e.message : 'request_failed',
                        true,
                    ),
                ),
            );
            setStatus(
                t('Your draft is preserved.', 'Seu rascunho foi preservado.'),
            );
        } finally {
            setBusy(false);
            active.current = false;
        }
    };
    return (
        <>
            <Button
                ref={trigger}
                variant="ghost"
                size="icon"
                aria-label={t('Configure assistant', 'Configurar assistente')}
                onClick={() => setOpen(true)}
            >
                <Settings />
            </Button>
            <Dialog
                open={open}
                onOpenChange={(value) => {
                    if (!busy) setOpen(value);
                }}
            >
                <DialogContent
                    className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl"
                    onCloseAutoFocus={(e) => {
                        e.preventDefault();
                        trigger.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('Configure assistant', 'Configurar assistente')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'Changes apply to future messages, including existing conversations. Earlier answers keep their original configuration.',
                                'As alterações valem para as próximas mensagens, inclusive em conversas existentes. Respostas anteriores mantêm sua configuração original.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {props.regulatoryGovernance && (
                        <Button asChild variant="outline" className="w-fit">
                            <a href={props.regulatoryGovernance}>
                                {t(
                                    'Regulatory Governance',
                                    'Governança regulatória',
                                )}
                            </a>
                        </Button>
                    )}
                    {error && (
                        <p role="alert" className="text-sm text-destructive">
                            {error}
                        </p>
                    )}
                    {!data && !error && (
                        <p role="status">{t('Loading…', 'Carregando…')}</p>
                    )}
                    {data && (
                        <>
                            {recovery && (
                                <div className="rounded-lg border p-3 text-sm">
                                    <p>
                                        {t(
                                            'An unsaved local draft is available.',
                                            'Há um rascunho local disponível.',
                                        )}
                                    </p>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            setData(recovery);
                                            setRecovery(null);
                                        }}
                                    >
                                        {t(
                                            'Recover draft',
                                            'Recuperar rascunho',
                                        )}
                                    </Button>
                                </div>
                            )}
                            <div className="field-stack">
                                <Label htmlFor="assistant-name">
                                    {t('Name', 'Nome')}
                                </Label>
                                <Input
                                    id="assistant-name"
                                    maxLength={100}
                                    value={data.name}
                                    disabled={busy}
                                    onChange={(e) =>
                                        change('name', e.target.value)
                                    }
                                />
                            </div>
                            <LongTextEditor
                                id="assistant-instructions"
                                label={t(
                                    'Instructions · How should this assistant work?',
                                    'Instruções · Como este assistente deve trabalhar?',
                                )}
                                value={data.instructions}
                                onChange={(v) => change('instructions', v)}
                                pt={pt}
                                disabled={busy}
                                showDiagnostics={false}
                            />
                            <Button asChild variant="outline">
                                <Link href={`${path}/knowledge`}>
                                    {t(
                                        'Project knowledge and files',
                                        'Conhecimento e arquivos do projeto',
                                    )}
                                </Link>
                            </Button>
                            <div className="flex flex-wrap items-center gap-3">
                                <Button
                                    disabled={
                                        busy ||
                                        !data.name.trim() ||
                                        !data.instructions.trim()
                                    }
                                    onClick={() => void save()}
                                >
                                    {t('Save changes', 'Salvar alterações')}
                                </Button>
                                <p
                                    role="status"
                                    className="text-sm text-muted-foreground"
                                >
                                    {status}
                                </p>
                            </div>
                            <WorkspaceInheritance path={path} />
                            <ProjectContextEditor key={path} path={path} />
                            <details className="rounded-lg border p-3">
                                <summary className="cursor-pointer text-sm font-medium">
                                    {t('History', 'Histórico')}
                                </summary>
                                <p className="my-3 text-sm text-muted-foreground">
                                    {t(
                                        'Load a previous version into the draft, then save to apply it.',
                                        'Carregue uma versão anterior no rascunho e salve para aplicá-la.',
                                    )}
                                </p>
                                <Label htmlFor="assistant-history">
                                    {t(
                                        'Previous instructions',
                                        'Instruções anteriores',
                                    )}
                                </Label>
                                <select
                                    id="assistant-history"
                                    className="mt-2 w-full rounded-lg border bg-background p-2 text-sm"
                                    defaultValue=""
                                    disabled={busy}
                                    onChange={(e) => {
                                        const id = e.target.value;
                                        if (id)
                                            void api<{
                                                configuration: Configuration;
                                            }>(
                                                `${path}/instructions/assistant?profile_id=${encodeURIComponent(id)}`,
                                            )
                                                .then((r) =>
                                                    setData(r.configuration),
                                                )
                                                .catch((e) =>
                                                    setError(
                                                        translateUi(
                                                            humanError(
                                                                e.message,
                                                                false,
                                                            ),
                                                            humanError(
                                                                e.message,
                                                                true,
                                                            ),
                                                        ),
                                                    ),
                                                );
                                    }}
                                >
                                    <option value="">
                                        {t(
                                            'Select a version',
                                            'Selecione uma versão',
                                        )}
                                    </option>
                                    {draft?.versions.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            v{v.version}
                                        </option>
                                    ))}
                                </select>
                            </details>
                            <details className="rounded-lg border p-3">
                                <summary className="cursor-pointer text-sm font-medium">
                                    {t(
                                        'Advanced settings',
                                        'Configurações avançadas',
                                    )}
                                </summary>
                                <div className="mt-4 space-y-4">
                                    <Button
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => {
                                            if (!server.current) return;
                                            const previous = data;
                                            void api<Draft>(
                                                `${path}/assistant`,
                                                {
                                                    action: 'reload_active',
                                                    expected_version:
                                                        server.current
                                                            .lock_version,
                                                },
                                            )
                                                .then((fresh) => {
                                                    server.current = fresh;
                                                    setDraft(fresh);
                                                    setData(
                                                        fresh.configuration,
                                                    );
                                                    setRecovery(previous);
                                                    setError('');
                                                    setStatus(
                                                        t(
                                                            'Current active version loaded. Your prior draft can be recovered above.',
                                                            'Versão ativa carregada. Seu rascunho anterior pode ser recuperado acima.',
                                                        ),
                                                    );
                                                })
                                                .catch((e) =>
                                                    setError(
                                                        translateUi(
                                                            humanError(
                                                                e.message,
                                                                false,
                                                            ),
                                                            humanError(
                                                                e.message,
                                                                true,
                                                            ),
                                                        ),
                                                    ),
                                                );
                                        }}
                                    >
                                        {t(
                                            'Compare with current active instructions',
                                            'Comparar com as instruções ativas atuais',
                                        )}
                                    </Button>
                                    {draft?.legacy_default_candidate && (
                                        <div className="space-y-2 text-sm">
                                            <p>
                                                {t(
                                                    'These exact generated instructions contain a legacy installation claim. You can replace that text with neutral defaults; your other settings and Core binding are preserved.',
                                                    'Estas instruções geradas contêm uma afirmação antiga sobre a instalação. Você pode substituí-las por um padrão neutro; os demais ajustes e o vínculo Core são preservados.',
                                                )}
                                            </p>
                                            <Button
                                                variant="outline"
                                                disabled={busy}
                                                onClick={() =>
                                                    change(
                                                        'instructions',
                                                        draft.neutral_default,
                                                    )
                                                }
                                            >
                                                {t(
                                                    'Use neutral default instructions',
                                                    'Usar instruções padrão neutras',
                                                )}
                                            </Button>
                                        </div>
                                    )}
                                    {draft?.legacy_acceptance_candidate && (
                                        <div className="space-y-2 text-sm">
                                            <p>
                                                {t(
                                                    'The additional context contains exact synthetic acceptance markers. Keep them in review projects only. Removing them here preserves history and Core binding.',
                                                    'O contexto adicional contém marcadores exatos de um teste sintético. Mantenha-os apenas em projetos de revisão. Removê-los aqui preserva o histórico e o vínculo Core.',
                                                )}
                                            </p>
                                            <Button
                                                variant="outline"
                                                disabled={busy}
                                                onClick={() =>
                                                    change(
                                                        'goal',
                                                        draft.acceptance_clean_goal,
                                                    )
                                                }
                                            >
                                                {t(
                                                    'Remove acceptance markers from this draft',
                                                    'Remover marcadores de aceite deste rascunho',
                                                )}
                                            </Button>
                                        </div>
                                    )}
                                    <LongTextEditor
                                        id="assistant-goal"
                                        label={t(
                                            'Additional project context',
                                            'Contexto adicional do projeto',
                                        )}
                                        value={data.goal}
                                        onChange={(v) => change('goal', v)}
                                        pt={pt}
                                        disabled={busy}
                                        showDiagnostics={false}
                                    />
                                    <Label htmlFor="assistant-tone">
                                        {t(
                                            'Response style',
                                            'Estilo de resposta',
                                        )}
                                    </Label>
                                    <select
                                        id="assistant-tone"
                                        className="w-full rounded-lg border bg-background p-2"
                                        value={data.tone}
                                        disabled={busy}
                                        onChange={(e) =>
                                            change('tone', e.target.value)
                                        }
                                    >
                                        <option value="clear">
                                            {t('Clear', 'Claro')}
                                        </option>
                                        <option value="concise">
                                            {t('Concise', 'Conciso')}
                                        </option>
                                        <option value="detailed">
                                            {t('Detailed', 'Detalhado')}
                                        </option>
                                    </select>
                                    <Label htmlFor="assistant-language">
                                        {t(
                                            'Response language',
                                            'Idioma de resposta',
                                        )}
                                    </Label>
                                    <select
                                        id="assistant-language"
                                        className="w-full rounded-lg border bg-background p-2"
                                        value={data.language}
                                        disabled={busy}
                                        onChange={(e) =>
                                            change('language', e.target.value)
                                        }
                                    >
                                        <option value="user">
                                            {t(
                                                'Follow the user',
                                                'Seguir o usuário',
                                            )}
                                        </option>
                                        <option value="pt_BR">
                                            {translateUi('Português')}
                                        </option>
                                        <option value="en">
                                            {translateUi('English')}
                                        </option>
                                    </select>
                                    <label className="flex gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={data.knowledge}
                                            disabled={busy}
                                            onChange={(e) =>
                                                change(
                                                    'knowledge',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        {t(
                                            'Allow project knowledge retrieval',
                                            'Permitir consulta ao conhecimento do projeto',
                                        )}
                                    </label>
                                    <label className="flex gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={data.web_search}
                                            disabled={busy}
                                            onChange={(e) =>
                                                change(
                                                    'web_search',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        {t(
                                            'Allow web search with supported models',
                                            'Permitir pesquisa na web com modelos compatíveis',
                                        )}
                                    </label>
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'This project is shared with authorized workspace members. Conversation histories and private document drafts retain their own access rules.',
                                            'Este projeto é compartilhado com membros autorizados do workspace. Históricos de conversa e rascunhos privados de documentos mantêm suas próprias regras de acesso.',
                                        )}
                                    </p>
                                    {props.isOperator && (
                                        <Button variant="outline" asChild>
                                            <Link href={`${path}/advanced`}>
                                                {t(
                                                    'Administrator controls',
                                                    'Controles do administrador',
                                                )}
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            </details>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
