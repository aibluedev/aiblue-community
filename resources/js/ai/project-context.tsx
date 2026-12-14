import { useT } from '@/platform/i18n';
import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Section = {
    id: string;
    title: string;
    kind: string;
    visibility: string;
    text: string;
    references: { document_id: string; revision_id: string }[];
};
type Configuration = { schema_version: number; sections: Section[] };
type Version = Configuration & {
    id: string;
    number: number;
    digest: string;
    unavailable_sections?: string[];
};
type View = {
    revision: number;
    active_version_id: string | null;
    active: Version | null;
    can_edit: boolean;
    draft: {
        id: string;
        base_revision: number;
        configuration: Configuration;
    } | null;
    versions: { id: string; number: number }[];
};
const empty: Configuration = { schema_version: 1, sections: [] };

export function ProjectFactsViewer({ path }: { path: string }) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const [open, setOpen] = useState(false);
    const [data, setData] = useState<View | null>(null);
    const [error, setError] = useState('');
    useEffect(() => {
        setData(null);
        setError('');
        if (!open) return;
        const abort = new AbortController();
        void api<View>(
            `${path}/factual-context`,
            undefined,
            undefined,
            abort.signal,
        )
            .then((result) => {
                if (!abort.signal.aborted) setData(result);
            })
            .catch(() => {
                if (!abort.signal.aborted)
                    setError(
                        t(
                            'Authorized project facts are unavailable. No historical run was changed.',
                            'Fatos autorizados do projeto indisponíveis. Nenhuma execução histórica foi alterada.',
                        ),
                    );
            });
        return () => abort.abort();
    }, [path, open, pt]);
    return (
        <details
            className="my-2 rounded-md border p-3"
            onToggle={(event) => setOpen(event.currentTarget.open)}
        >
            <summary className="cursor-pointer">
                {t('Read active project facts', 'Ler fatos ativos do projeto')}
            </summary>
            <p className="my-2 text-xs text-muted-foreground">
                {t(
                    'Current attributed configuration, not evidence of an earlier answer or independent verification.',
                    'Configuração atribuída atual; não comprova resposta anterior nem verificação independente.',
                )}
            </p>
            {error && <p role="alert">{error}</p>}
            {!!data?.active?.unavailable_sections?.length && (
                <p role="alert">
                    {t(
                        'Some source-linked facts are unavailable and have been withheld.',
                        'Alguns fatos vinculados a fontes estão indisponíveis e foram ocultados.',
                    )}
                </p>
            )}
            {open && !data && !error ? (
                <p role="status">{t('Loading…', 'Carregando…')}</p>
            ) : data?.active ? (
                data.active.sections.map((s) => (
                    <section key={s.id} className="my-3">
                        <h4 className="font-medium">{s.title}</h4>
                        <p className="whitespace-pre-wrap">{s.text}</p>
                    </section>
                ))
            ) : (
                <p>
                    {t(
                        'No active factual text loaded.',
                        'Nenhum texto factual ativo carregado.',
                    )}
                </p>
            )}
        </details>
    );
}
const kinds = [
    'purpose',
    'objectives',
    'current_state',
    'assumptions',
    'terminology',
    'constraints',
    'references',
    'open_questions',
];
const en = [
    'Purpose',
    'Objectives',
    'Current state',
    'Assumptions',
    'Terminology',
    'Constraints',
    'References',
    'Open questions',
];
const br = [
    'Propósito',
    'Objetivos',
    'Estado atual',
    'Premissas',
    'Terminologia',
    'Restrições',
    'Referências',
    'Questões abertas',
];

export default function ProjectContextEditor({ path }: { path: string }) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const [view, setView] = useState<View | null>(null);
    const [config, setConfig] = useState<Configuration>(empty);
    const [history, setHistory] = useState<Version | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [status, setStatus] = useState('');
    const pending = useRef<{ json: string; key: string } | null>(null);
    const flight = useRef(false);
    useEffect(() => {
        const abort = new AbortController();
        setView(null);
        setConfig(empty);
        setHistory(null);
        setError('');
        void api<View>(
            `${path}/factual-context`,
            undefined,
            undefined,
            abort.signal,
        )
            .then((d) => {
                if (!abort.signal.aborted) {
                    setView(d);
                    setConfig(
                        d.draft?.configuration ??
                            (d.active
                                ? {
                                      schema_version: 1,
                                      sections: d.active.sections,
                                  }
                                : empty),
                    );
                }
            })
            .catch(() => {
                if (!abort.signal.aborted)
                    setError(
                        t(
                            'Project context could not be loaded.',
                            'Não foi possível carregar o contexto do projeto.',
                        ),
                    );
            });
        return () => abort.abort();
    }, [path, pt]);
    async function mutate(action: string) {
        if (!view || flight.current) return;
        flight.current = true;
        setBusy(true);
        setError('');
        setStatus('');
        const body = {
            action,
            expected_revision: view.revision,
            expected_draft: view.draft?.id ?? null,
            ...(action === 'save' ? { configuration: config } : {}),
        };
        const json = JSON.stringify(body);
        if (pending.current?.json !== json)
            pending.current = { json, key: crypto.randomUUID() };
        try {
            await api(`${path}/factual-context`, body, pending.current.key);
            const next = await api<View>(`${path}/factual-context`);
            setView(next);
            if (action === 'reload')
                setConfig(next.draft?.configuration ?? empty);
            setStatus(
                action === 'save'
                    ? t(
                          'Private draft saved. Activate explicitly to use in new runs.',
                          'Rascunho privado salvo. Ative explicitamente para usar em novas execuções.',
                      )
                    : t(
                          'Project context updated. Historical runs remain unchanged.',
                          'Contexto atualizado. Execuções históricas permanecem inalteradas.',
                      ),
            );
            pending.current = null;
        } catch (e) {
            setError(
                e instanceof Error && e.message.includes('changed')
                    ? t(
                          'Another change exists. Your text was preserved. Copy it before explicitly reloading the active version.',
                          'Existe outra alteração. Seu texto foi preservado. Copie-o antes de recarregar explicitamente a versão ativa.',
                      )
                    : t(
                          'Operation not confirmed. Your text is preserved; check permissions, references and current version before retrying.',
                          'Operação não confirmada. Seu texto foi preservado; confira permissões, referências e versão atual antes de tentar novamente.',
                      ),
            );
        } finally {
            setBusy(false);
            flight.current = false;
        }
    }
    function update(i: number, patch: Partial<Section>) {
        setConfig((c) => ({
            ...c,
            sections: c.sections.map((s, n) =>
                n === i ? { ...s, ...patch } : s,
            ),
        }));
    }
    return (
        <details className="space-y-3 rounded-lg border p-4">
            <summary className="cursor-pointer font-medium">
                {t('Project factual context', 'Contexto factual do projeto')}
            </summary>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Attributed facts, separate from project instructions and documents. Activation applies to new runs. Private drafts are not included. Different workspace facts remain unresolved rather than overwritten.',
                    'Fatos atribuídos, separados das instruções e dos documentos. A ativação vale para novas execuções. Rascunhos privados não são incluídos. Diferenças com fatos do workspace permanecem sem resolução automática.',
                )}
            </p>
            <p className="text-sm">
                {view?.active
                    ? t(
                          `Active version ${view.active.number}`,
                          `Versão ativa ${view.active.number}`,
                      )
                    : t(
                          'No active project facts',
                          'Sem fatos ativos do projeto',
                      )}
            </p>
            {!!view?.active?.unavailable_sections?.length && (
                <p role="alert" className="text-sm text-destructive">
                    {t(
                        'A referenced source is unavailable. Linked text is withheld. Remove/replace its references or deactivate project context before a new run.',
                        'Uma fonte referenciada está indisponível. O texto vinculado foi ocultado. Remova/substitua as referências ou desative o contexto antes de nova execução.',
                    )}
                </p>
            )}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {status && (
                <p role="status" className="text-sm">
                    {status}
                </p>
            )}
            {view?.can_edit && (
                <fieldset disabled={busy} className="space-y-4">
                    <legend className="sr-only">
                        {t('Private factual draft', 'Rascunho factual privado')}
                    </legend>
                    {config.sections.map((s, i) => (
                        <div
                            key={i}
                            className="space-y-2 rounded-md border p-3"
                        >
                            <label className="block text-sm">
                                {t(
                                    'Section identifier',
                                    'Identificador da seção',
                                )}
                                <Input
                                    value={s.id}
                                    onChange={(e) =>
                                        update(i, { id: e.target.value })
                                    }
                                    maxLength={60}
                                />
                            </label>
                            <label className="block text-sm">
                                {t('Title', 'Título')}
                                <Input
                                    value={s.title}
                                    onChange={(e) =>
                                        update(i, { title: e.target.value })
                                    }
                                    maxLength={120}
                                />
                            </label>
                            <label className="block text-sm">
                                {t('Type', 'Tipo')}
                                <select
                                    className="w-full rounded-md border bg-background p-2"
                                    value={s.kind}
                                    onChange={(e) =>
                                        update(i, { kind: e.target.value })
                                    }
                                >
                                    {kinds.map((k, n) => (
                                        <option value={k} key={k}>
                                            {t(en[n], br[n])}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block text-sm">
                                {t('Visibility', 'Visibilidade')}
                                <select
                                    className="w-full rounded-md border bg-background p-2"
                                    value={s.visibility}
                                    onChange={(e) =>
                                        update(i, {
                                            visibility: e.target.value,
                                        })
                                    }
                                >
                                    <option value="project_members">
                                        {t(
                                            'Authorized project readers',
                                            'Leitores autorizados do projeto',
                                        )}
                                    </option>
                                    <option value="managers">
                                        {t(
                                            'Project managers only',
                                            'Somente gestores do projeto',
                                        )}
                                    </option>
                                </select>
                            </label>
                            <label className="block text-sm">
                                {t(
                                    'Unverified factual text',
                                    'Texto factual não verificado',
                                )}
                                <textarea
                                    className="min-h-32 w-full rounded-md border bg-background p-2"
                                    value={s.text}
                                    maxLength={20000}
                                    onChange={(e) =>
                                        update(i, { text: e.target.value })
                                    }
                                />
                            </label>
                            <details>
                                <summary>
                                    {t(
                                        'Optional shared document references',
                                        'Referências opcionais a documentos compartilhados',
                                    )}
                                </summary>
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'References identify frozen revisions; they do not supply or analyze document text.',
                                        'Referências identificam revisões fixas; não fornecem nem analisam o texto documental.',
                                    )}
                                </p>
                                {s.references.map((r, n) => (
                                    <div key={n} className="space-y-2 py-2">
                                        <label className="block text-sm">
                                            {t(
                                                'Document identifier',
                                                'Identificador do documento',
                                            )}
                                            <Input
                                                value={r.document_id}
                                                onChange={(e) =>
                                                    update(i, {
                                                        references:
                                                            s.references.map(
                                                                (v, j) =>
                                                                    j === n
                                                                        ? {
                                                                              ...v,
                                                                              document_id:
                                                                                  e
                                                                                      .target
                                                                                      .value,
                                                                          }
                                                                        : v,
                                                            ),
                                                    })
                                                }
                                            />
                                        </label>
                                        <label className="block text-sm">
                                            {t(
                                                'Revision identifier',
                                                'Identificador da revisão',
                                            )}
                                            <Input
                                                value={r.revision_id}
                                                onChange={(e) =>
                                                    update(i, {
                                                        references:
                                                            s.references.map(
                                                                (v, j) =>
                                                                    j === n
                                                                        ? {
                                                                              ...v,
                                                                              revision_id:
                                                                                  e
                                                                                      .target
                                                                                      .value,
                                                                          }
                                                                        : v,
                                                            ),
                                                    })
                                                }
                                            />
                                        </label>
                                        <Button
                                            variant="ghost"
                                            onClick={() =>
                                                update(i, {
                                                    references:
                                                        s.references.filter(
                                                            (_, j) => j !== n,
                                                        ),
                                                })
                                            }
                                        >
                                            {t(
                                                'Remove reference',
                                                'Remover referência',
                                            )}
                                        </Button>
                                    </div>
                                ))}
                                <Button
                                    variant="outline"
                                    disabled={s.references.length >= 4}
                                    onClick={() =>
                                        update(i, {
                                            references: [
                                                ...s.references,
                                                {
                                                    document_id: '',
                                                    revision_id: '',
                                                },
                                            ],
                                        })
                                    }
                                >
                                    {t('Add reference', 'Adicionar referência')}
                                </Button>
                            </details>
                            <Button
                                variant="ghost"
                                onClick={() =>
                                    setConfig((c) => ({
                                        ...c,
                                        sections: c.sections.filter(
                                            (_, n) => n !== i,
                                        ),
                                    }))
                                }
                            >
                                {t('Remove from draft', 'Remover do rascunho')}
                            </Button>
                        </div>
                    ))}
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="outline"
                            disabled={config.sections.length >= 8}
                            onClick={() =>
                                setConfig((c) => ({
                                    ...c,
                                    sections: [
                                        ...c.sections,
                                        {
                                            id: `fact_${c.sections.length + 1}`,
                                            title: '',
                                            kind: 'current_state',
                                            visibility: 'project_members',
                                            text: '',
                                            references: [],
                                        },
                                    ],
                                }))
                            }
                        >
                            {t(
                                'Add factual section',
                                'Adicionar seção factual',
                            )}
                        </Button>
                        <Button onClick={() => void mutate('save')}>
                            {t('Save private draft', 'Salvar rascunho privado')}
                        </Button>
                        <Button
                            variant="outline"
                            disabled={!view.draft}
                            onClick={() => void mutate('activate')}
                        >
                            {t('Activate saved draft', 'Ativar rascunho salvo')}
                        </Button>
                        <Button
                            variant="outline"
                            onClick={() => void mutate('deactivate')}
                        >
                            {t('Deactivate', 'Desativar')}
                        </Button>
                        <Button
                            variant="ghost"
                            onClick={() => void mutate('reload')}
                        >
                            {t(
                                'Replace draft with active version',
                                'Substituir rascunho pela versão ativa',
                            )}
                        </Button>
                    </div>
                </fieldset>
            )}
            <label className="block text-sm">
                {t(
                    'Previously activated versions (read only)',
                    'Versões anteriormente ativas (somente leitura)',
                )}
                <select
                    className="w-full rounded-md border bg-background p-2"
                    value={history?.id ?? ''}
                    disabled={busy}
                    onChange={(e) => {
                        const id = e.target.value;
                        if (!id) {
                            setHistory(null);
                            return;
                        }
                        setBusy(true);
                        void api<Version>(`${path}/factual-context/${id}`)
                            .then(setHistory)
                            .catch(() =>
                                setError(
                                    t(
                                        'Version unavailable.',
                                        'Versão indisponível.',
                                    ),
                                ),
                            )
                            .finally(() => setBusy(false));
                    }}
                >
                    <option value="">
                        {t('Choose a version', 'Escolha uma versão')}
                    </option>
                    {view?.versions.map((v) => (
                        <option value={v.id} key={v.id}>
                            v{v.number}
                        </option>
                    ))}
                </select>
            </label>
            {(history ?? (!view?.can_edit ? view?.active : null))?.sections.map(
                (s) => (
                    <section key={s.id}>
                        <h4 className="font-medium">{s.title}</h4>
                        <p className="text-sm whitespace-pre-wrap">{s.text}</p>
                    </section>
                ),
            )}
        </details>
    );
}
