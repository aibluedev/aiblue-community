import { useT } from '@/platform/i18n';
import { useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { api, ApiError, base, humanError, type Workspace } from './api';
import LongTextEditor from './long-text-editor';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Configuration = {
    goal: string;
    instructions?: string;
    tone: string;
    language: string;
    knowledge: boolean;
    web_search: boolean;
    [key: string]: unknown;
};
type DraftState = {
    lock_version: number;
    profile_id: string;
    profile_version: number;
    configuration: Configuration;
    versions: { id: string; version: number; digest: string }[];
};
function instructionTabId(): string {
    try {
        const key = 'aiblue-instruction-tab';
        let id = sessionStorage.getItem(key);
        if (!id) {
            id = crypto.randomUUID();
            sessionStorage.setItem(key, id);
        }
        return id;
    } catch {
        return crypto.randomUUID();
    }
}
export default function InstructionEditor({
    workspace,
    project,
    pt,
    kind = 'advanced',
    onSaved,
}: {
    workspace: Workspace;
    project: { id: string };
    pt: boolean;
    kind?: 'guided' | 'advanced';
    onSaved?: (profile: string) => void;
}) {
    const translateUi = useT();
    const tab = useRef(instructionTabId());
    const t = translateUi,
        actor = usePage().props.auth.user.id;
    const path = `${base(workspace)}/projects/${project.id}/instructions/${kind}`,
        draftPrefix = `aiblue-instruction-draft:${actor}:${project.id}:${kind}:`,
        draftKey = draftPrefix + tab.current;
    const [server, setServer] = useState<DraftState | null>(null),
        [configuration, setConfiguration] = useState<Configuration | null>(
            null,
        ),
        [error, setError] = useState(''),
        [saving, setSaving] = useState(false),
        [dirty, setDirty] = useState(false),
        [conflict, setConflict] = useState(false),
        [recovery, setRecovery] = useState<{
            configuration: Configuration;
            base_version: number;
        } | null>(null),
        [localUnavailable, setLocalUnavailable] = useState(false),
        [jsonError, setJsonError] = useState(''),
        [json, setJson] = useState(''),
        [version, setVersion] = useState('');
    const latest = useRef<Configuration | null>(null),
        accepted = useRef(''),
        expected = useRef(1),
        inflight = useRef<Promise<boolean> | null>(null),
        pending = useRef<{
            configuration: Configuration;
            expected_version: number;
            key: string;
        } | null>(null),
        mutation = useRef(false);
    const remember = () => {
        try {
            if (latest.current)
                localStorage.setItem(
                    draftKey,
                    JSON.stringify({
                        configuration: latest.current,
                        base_version: expected.current,
                        updated_at: Date.now(),
                    }),
                );
        } catch {
            setLocalUnavailable(true);
        }
    };
    const apply = (c: Configuration) => {
        latest.current = c;
        setConfiguration(c);
        setDirty(JSON.stringify(c) !== accepted.current);
        setJson(JSON.stringify(c, null, 2));
        remember();
    };
    const accept = (d: DraftState) => {
        setServer(d);
        expected.current = d.lock_version;
        accepted.current = JSON.stringify(d.configuration);
        latest.current = d.configuration;
        setConfiguration(d.configuration);
        setJson(JSON.stringify(d.configuration, null, 2));
        setDirty(false);
        setConflict(false);
        setError('');
        pending.current = null;
    };
    useEffect(() => {
        let stop = false;
        void api<DraftState>(path)
            .then((d) => {
                if (stop) return;
                accept(d);
                try {
                    const candidates = Object.keys(localStorage)
                        .filter((key) => key.startsWith(draftPrefix))
                        .map((key) => {
                            try {
                                return JSON.parse(
                                    localStorage.getItem(key) ?? 'null',
                                );
                            } catch {
                                return null;
                            }
                        })
                        .filter(
                            (r) =>
                                r &&
                                typeof r.base_version === 'number' &&
                                r.configuration &&
                                typeof r.configuration.goal === 'string' &&
                                (kind !== 'advanced' ||
                                    typeof r.configuration.instructions ===
                                        'string') &&
                                JSON.stringify(r.configuration) !==
                                    accepted.current,
                        )
                        .sort(
                            (a, b) => (b.updated_at ?? 0) - (a.updated_at ?? 0),
                        );
                    if (candidates[0]) setRecovery(candidates[0]);
                } catch {
                    setLocalUnavailable(true);
                }
            })
            .catch((e) => {
                if (!stop)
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
                    );
            });
        return () => {
            stop = true;
        };
    }, [path, draftKey, draftPrefix, kind]);
    useEffect(() => {
        const handler = (e: BeforeUnloadEvent) => {
            if (
                latest.current &&
                JSON.stringify(latest.current) !== accepted.current
            ) {
                e.preventDefault();
                e.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', handler);
        return () => window.removeEventListener('beforeunload', handler);
    }, []);
    const save = (): Promise<boolean> => {
        if (inflight.current) return inflight.current;
        if (!latest.current) return Promise.resolve(false);
        if (
            [latest.current.goal, latest.current.instructions ?? ''].some(
                (value) => Array.from(value).length > 500000,
            )
        ) {
            setError(
                t(
                    'Each long text field accepts up to 500,000 Unicode characters. Preserve your draft and split or reduce the oversized field.',
                    'Cada campo longo aceita até 500.000 caracteres Unicode. Preserve o rascunho e divida ou reduza o campo excedido.',
                ),
            );
            remember();
            return Promise.resolve(false);
        }
        if (
            !pending.current &&
            JSON.stringify(latest.current) === accepted.current
        )
            return Promise.resolve(true);
        const request = pending.current ?? {
            configuration: latest.current,
            expected_version: expected.current,
            key: crypto.randomUUID(),
        };
        pending.current = request;
        setSaving(true);
        setError('');
        const task = (async () => {
            try {
                const d = await api<DraftState>(
                    path,
                    {
                        configuration: request.configuration,
                        expected_version: request.expected_version,
                    },
                    request.key,
                );
                setServer(d);
                expected.current = d.lock_version;
                accepted.current = JSON.stringify(request.configuration);
                pending.current = null;
                const more =
                    JSON.stringify(latest.current) !== accepted.current;
                setDirty(more);
                onSaved?.(d.profile_id);
                if (more) remember();
                else {
                    try {
                        localStorage.removeItem(draftKey);
                    } catch {
                        setLocalUnavailable(true);
                    }
                }
                return true;
            } catch (e) {
                setError(
                    e instanceof ApiError && e.status === 409
                        ? t(
                              'Another tab changed this draft. Your text is preserved; compare the saved version or explicitly save your copy as a new version.',
                              'Outra aba alterou o rascunho. Seu texto foi preservado; compare a versão salva ou salve explicitamente sua cópia como nova versão.',
                          )
                        : translateUi(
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
                );
                if (e instanceof ApiError && e.status === 409)
                    setConflict(true);
                remember();
                return false;
            } finally {
                inflight.current = null;
                setSaving(false);
            }
        })();
        inflight.current = task;
        return task;
    };
    useEffect(() => {
        if (!dirty || saving || error || conflict || recovery || jsonError)
            return;
        const timer = setTimeout(() => void save(), 1800);
        return () => clearTimeout(timer);
    });
    const recoverCopy = async () => {
        if (mutation.current) return;
        mutation.current = true;
        remember();
        try {
            const d = await api<DraftState>(path);
            expected.current = d.lock_version;
            pending.current = null;
            setConflict(false);
            setRecovery(null);
            if (recovery) apply(recovery.configuration);
            await save();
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
        } finally {
            mutation.current = false;
        }
    };
    return (
        <section
            className="surface space-y-5 p-5"
            aria-label={t(
                'Versioned instruction draft',
                'Rascunho versionado de instruções',
            )}
        >
            <h2 className="font-medium">
                {kind === 'advanced'
                    ? t(
                          'Project instructions · protected Core remains separate',
                          'Instruções do projeto · Core protegido permanece separado',
                      )
                    : t(
                          'Guided project instructions',
                          'Instruções guiadas do projeto',
                      )}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Up to 500,000 Unicode characters per long field. Autosave creates immutable administrative working revisions on the server; it does not activate a profile or change Core. An incompatible draft may be saved. Check the complete context before publishing.',
                    'Até 500.000 caracteres Unicode por campo longo. O salvamento automático cria revisões administrativas imutáveis do rascunho no servidor; não ativa perfil nem altera Core. Rascunhos incompatíveis podem ser salvos. Confira o contexto integral antes de publicar.',
                )}
            </p>
            <p role="status" className="text-sm text-muted-foreground">
                {saving
                    ? t('Saving draft…', 'Salvando rascunho…')
                    : error
                      ? t('Save unconfirmed', 'Salvamento não confirmado')
                      : dirty
                        ? t('Unsaved changes', 'Alterações não salvas')
                        : server
                          ? `${t('Saved on server · profile version', 'Salvo no servidor · versão do perfil')} ${server.profile_version}`
                          : t(
                                'Loading saved draft…',
                                'Carregando rascunho salvo…',
                            )}
            </p>
            {error && (
                <div
                    role="alert"
                    className="space-y-3 text-sm text-destructive"
                >
                    <p>{error}</p>
                    <div className="flex flex-wrap gap-2">
                        {!conflict && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={saving}
                                onClick={() => void save()}
                            >
                                {t('Retry save', 'Tentar salvar')}
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            disabled={saving}
                            onClick={() =>
                                void api<DraftState>(path)
                                    .then((d) => {
                                        remember();
                                        accept(d);
                                        setRecovery(null);
                                    })
                                    .catch((e) =>
                                        setError(
                                            translateUi(
                                                humanError(e.message, false),
                                                humanError(e.message, true),
                                            ),
                                        ),
                                    )
                            }
                        >
                            {t('Load saved draft', 'Carregar rascunho salvo')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={saving}
                            onClick={() => void recoverCopy()}
                        >
                            {t(
                                'Save my copy as a new version',
                                'Salvar minha cópia como nova versão',
                            )}
                        </Button>
                    </div>
                </div>
            )}
            {localUnavailable && (
                <p role="alert" className="text-sm">
                    {t(
                        'Local recovery storage is unavailable. Keep this page open until server saving is confirmed.',
                        'A recuperação local está indisponível. Mantenha esta página aberta até o servidor confirmar o salvamento.',
                    )}
                </p>
            )}
            {recovery && (
                <div className="space-y-2 rounded-xl border p-3 text-sm">
                    <p>
                        {t(
                            'A local unsent draft was found. The server is not overwritten automatically.',
                            'Foi encontrado um rascunho local não enviado. O servidor não será sobrescrito automaticamente.',
                        )}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            onClick={() => {
                                const r = recovery;
                                setRecovery(null);
                                apply(r.configuration);
                                if (r.base_version !== expected.current) {
                                    setConflict(true);
                                    setError(
                                        t(
                                            'This recovered copy is based on another server version.',
                                            'Esta cópia recuperada parte de outra versão do servidor.',
                                        ),
                                    );
                                }
                            }}
                        >
                            {t('Recover text', 'Recuperar texto')}
                        </Button>
                        <Button
                            variant="outline"
                            type="button"
                            onClick={() => setRecovery(null)}
                        >
                            {t('Keep server text', 'Manter texto do servidor')}
                        </Button>
                    </div>
                </div>
            )}
            {configuration && (
                <>
                    <LongTextEditor
                        id={`${kind}-goal`}
                        label={t(
                            'Project goal and user instructions',
                            'Objetivo do projeto e instruções do usuário',
                        )}
                        value={configuration.goal}
                        onChange={(goal) => apply({ ...configuration, goal })}
                        pt={pt}
                    />
                    {kind === 'guided' && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="field-stack">
                                <Label htmlFor="guided-tone">
                                    {t('Response style', 'Estilo de resposta')}
                                </Label>
                                <select
                                    id="guided-tone"
                                    className="rounded-lg border bg-background p-2"
                                    value={configuration.tone}
                                    onChange={(e) =>
                                        apply({
                                            ...configuration,
                                            tone: e.target.value,
                                        })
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
                            </div>
                            <div className="field-stack">
                                <Label htmlFor="guided-language">
                                    {t(
                                        'Response language',
                                        'Idioma da resposta',
                                    )}
                                </Label>
                                <select
                                    id="guided-language"
                                    className="rounded-lg border bg-background p-2"
                                    value={configuration.language}
                                    onChange={(e) =>
                                        apply({
                                            ...configuration,
                                            language: e.target.value,
                                        })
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
                            </div>
                            <label className="flex gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={configuration.knowledge}
                                    onChange={(e) =>
                                        apply({
                                            ...configuration,
                                            knowledge: e.target.checked,
                                        })
                                    }
                                />
                                {t(
                                    'Use published project knowledge',
                                    'Usar conhecimento publicado do projeto',
                                )}
                            </label>
                            <label className="flex gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={configuration.web_search}
                                    onChange={(e) =>
                                        apply({
                                            ...configuration,
                                            web_search: e.target.checked,
                                        })
                                    }
                                />
                                {t(
                                    'Allow explicit web search',
                                    'Permitir pesquisa web explícita',
                                )}
                            </label>
                        </div>
                    )}
                    {kind === 'advanced' && (
                        <LongTextEditor
                            id="advanced-instructions"
                            label={t(
                                'Project system instructions (subordinate to Core and host policy)',
                                'Instruções de sistema do projeto (subordinadas ao Core e à política do host)',
                            )}
                            value={configuration.instructions ?? ''}
                            onChange={(instructions) =>
                                apply({ ...configuration, instructions })
                            }
                            pt={pt}
                        />
                    )}
                    <Button
                        type="button"
                        variant="outline"
                        disabled={saving || !!jsonError || !dirty}
                        onClick={() => void save()}
                    >
                        {t('Save draft now', 'Salvar rascunho agora')}
                    </Button>
                    {kind === 'advanced' && (
                        <details className="space-y-3">
                            <summary className="cursor-pointer text-sm">
                                {t(
                                    'Administrator JSON controls',
                                    'Controles JSON do administrador',
                                )}
                            </summary>
                            <Label className="sr-only" htmlFor="profile-json">
                                {t(
                                    'Advanced profile JSON',
                                    'JSON avançado do perfil',
                                )}
                            </Label>
                            <textarea
                                id="profile-json"
                                className="min-h-64 w-full rounded-xl border bg-background p-3 font-mono text-xs"
                                value={json}
                                onChange={(e) => {
                                    setJson(e.target.value);
                                    setJsonError(
                                        t(
                                            'Apply the JSON explicitly to validate and include it in autosave.',
                                            'Aplique o JSON explicitamente para validar e incluí-lo no salvamento automático.',
                                        ),
                                    );
                                }}
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    try {
                                        const c = JSON.parse(json);
                                        if (
                                            !c ||
                                            typeof c.goal !== 'string' ||
                                            typeof c.instructions !== 'string'
                                        )
                                            throw Error('invalid');
                                        apply(c);
                                        setJsonError('');
                                    } catch {
                                        setJsonError(
                                            t(
                                                'Enter a valid profile JSON object with complete text fields.',
                                                'Informe um objeto JSON de perfil válido com os campos de texto completos.',
                                            ),
                                        );
                                    }
                                }}
                            >
                                {t(
                                    'Apply JSON to draft',
                                    'Aplicar JSON ao rascunho',
                                )}
                            </Button>
                            {jsonError && (
                                <p role="alert" className="text-sm">
                                    {jsonError}
                                </p>
                            )}
                        </details>
                    )}
                    <details className="space-y-3">
                        <summary className="cursor-pointer text-sm">
                            {t(
                                'Instruction version history',
                                'Histórico de versões das instruções',
                            )}
                        </summary>
                        <Label htmlFor="instruction-history">
                            {t(
                                'Select profile version',
                                'Selecionar versão do perfil',
                            )}
                        </Label>
                        <select
                            id="instruction-history"
                            className="w-full rounded-lg border bg-background p-2"
                            value={version}
                            onChange={(e) => setVersion(e.target.value)}
                        >
                            <option value="">
                                {t('Choose a version', 'Escolha uma versão')}
                            </option>
                            {server?.versions.map((v) => (
                                <option key={v.id} value={v.id}>
                                    v{v.version} · {v.digest.slice(0, 12)}
                                </option>
                            ))}
                        </select>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={!version || saving || dirty || !!error}
                            onClick={() =>
                                void api<{ configuration: Configuration }>(
                                    `${path}?profile_id=${version}`,
                                )
                                    .then((r) => apply(r.configuration))
                                    .catch((e) =>
                                        setError(
                                            translateUi(
                                                humanError(e.message, false),
                                                humanError(e.message, true),
                                            ),
                                        ),
                                    )
                            }
                        >
                            {t(
                                'Restore selected content into a new draft version',
                                'Restaurar conteúdo selecionado em nova versão de rascunho',
                            )}
                        </Button>
                    </details>
                </>
            )}
        </section>
    );
}
