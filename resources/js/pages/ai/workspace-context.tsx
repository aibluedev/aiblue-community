import { useT } from '@/platform/i18n';
import { Head, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { api, base, type Workspace } from '@/ai/api';
import LongTextEditor from '@/ai/long-text-editor';
import {
    contextError,
    type ContextSection,
    type ContextView,
    type ContextVersion,
} from '@/ai/workspace-context';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import PlatformLayout from '@/platform/layout';

export default function WorkspaceContextPage({
    workspace,
    context,
}: {
    workspace: Workspace;
    context: ContextView;
}) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const [sections, setSections] = useState<ContextSection[]>(
        context.draft?.configuration.sections ?? [],
    );
    const [busy, setBusy] = useState(false);
    const pending = useRef<{ json: string; key: string } | null>(null);
    const sending = useRef(false);
    const [error, setError] = useState('');
    const [status, setStatus] = useState('');
    const [dirty, setDirty] = useState(false);
    const [preview, setPreview] = useState<ContextVersion | null>(null);
    const change = (i: number, patch: Partial<ContextSection>) => {
        setSections((previous) =>
            previous.map((section, index) =>
                index === i ? { ...section, ...patch } : section,
            ),
        );
        setDirty(true);
        setStatus(
            t(
                'Draft changes · not active',
                'Alterações no rascunho · ainda não ativas',
            ),
        );
    };
    async function act(action: 'save' | 'activate' | 'deactivate' | 'reload') {
        if (sending.current || !context.draft) return;
        sending.current = true;
        setBusy(true);
        setError('');
        setStatus('');
        try {
            const current =
                action === 'reload'
                    ? await api<ContextView>(
                          `${base(workspace)}/workspace-context/editor-data`,
                      )
                    : context;
            const body = {
                action,
                expected_revision: current.revision,
                expected_draft: current.draft!.lock_version,
                ...(action === 'save'
                    ? { configuration: { schema_version: 1, sections } }
                    : {}),
            };
            const json = JSON.stringify(body);
            if (pending.current?.json !== json)
                pending.current = { json, key: crypto.randomUUID() };
            await api(
                `${base(workspace)}/workspace-context`,
                body,
                pending.current.key,
            );
            pending.current = null;
            if (action === 'reload') {
                const fresh = await api<ContextView>(
                    `${base(workspace)}/workspace-context/editor-data`,
                );
                setSections(fresh.draft?.configuration.sections ?? []);
            }
            setDirty(false);
            setStatus(
                action === 'activate'
                    ? t(
                          'Version activated. Projects must opt in explicitly.',
                          'Versão ativada. Os projetos precisam optar explicitamente pela herança.',
                      )
                    : action === 'deactivate'
                      ? t(
                            'Deactivated. New inherited executions are blocked; history is preserved.',
                            'Desativado. Novas execuções com herança estão bloqueadas; o histórico foi preservado.',
                        )
                      : t(
                            'Draft saved · not activated',
                            'Rascunho salvo · ainda não ativado',
                        ),
            );
            router.reload({ only: ['context'] });
        } catch (e) {
            setError(
                contextError(e instanceof Error ? e.message : String(e), pt),
            );
        } finally {
            setBusy(false);
            sending.current = false;
        }
    }
    return (
        <PlatformLayout>
            <Head title={t('Workspace context', 'Contexto do workspace')} />
            <section
                aria-labelledby="workspace-context-heading"
                className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 sm:p-6"
            >
                <h1
                    id="workspace-context-heading"
                    className="text-xl font-semibold"
                >
                    {t('Workspace context', 'Contexto do workspace')}
                </h1>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Operating instructions and attributed facts are separate. Only projects that explicitly select a published version inherit it. No Core text is edited here.',
                        'Instruções operacionais e fatos atribuídos são separados. Somente projetos que selecionarem explicitamente uma versão publicada vão herdá-la. Esta tela não edita o Core.',
                    )}
                </p>
                <p>
                    {context.active
                        ? t(
                              `Active version: ${context.active.number}`,
                              `Versão ativa: ${context.active.number}`,
                          )
                        : t('No active context', 'Nenhum contexto ativo')}
                </p>
                {error && (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                )}
                <p role="status" aria-live="polite" className="text-sm">
                    {status}
                </p>
                {sections.map((section, i) => (
                    <fieldset
                        key={i}
                        className="space-y-3 rounded-xl border p-4"
                        disabled={busy}
                    >
                        <legend className="px-1 font-medium">
                            {t(`Section ${i + 1}`, `Seção ${i + 1}`)}
                        </legend>
                        <label className="block text-sm">
                            {t(
                                'Stable section identifier',
                                'Identificador estável da seção',
                            )}
                            <Input
                                value={section.id}
                                onChange={(e) =>
                                    change(i, { id: e.target.value })
                                }
                                maxLength={60}
                            />
                        </label>
                        <label className="block text-sm">
                            {t('Title', 'Título')}
                            <Input
                                value={section.title}
                                onChange={(e) =>
                                    change(i, { title: e.target.value })
                                }
                                maxLength={120}
                            />
                        </label>
                        <label className="block text-sm">
                            {t('Category', 'Categoria')}
                            <select
                                className="mt-1 w-full rounded-lg border bg-background p-2"
                                value={section.kind}
                                onChange={(e) =>
                                    change(i, {
                                        kind: e.target
                                            .value as ContextSection['kind'],
                                    })
                                }
                            >
                                <option value="instructions">
                                    {t(
                                        'Workspace instructions',
                                        'Instruções do workspace',
                                    )}
                                </option>
                                <option value="factual">
                                    {t(
                                        'Factual context · not independently verified',
                                        'Contexto factual · sem verificação independente',
                                    )}
                                </option>
                            </select>
                        </label>
                        <label className="block text-sm">
                            {t('Visibility and use', 'Visibilidade e uso')}
                            <select
                                className="mt-1 w-full rounded-lg border bg-background p-2"
                                value={section.visibility}
                                onChange={(e) =>
                                    change(i, {
                                        visibility: e.target
                                            .value as ContextSection['visibility'],
                                    })
                                }
                            >
                                <option value="workspace_members">
                                    {t(
                                        'Authorized workspace members',
                                        'Membros autorizados do workspace',
                                    )}
                                </option>
                                <option value="administrators">
                                    {t(
                                        'Tenant administrators only',
                                        'Somente administradores do tenant',
                                    )}
                                </option>
                            </select>
                        </label>
                        <LongTextEditor
                            id={`workspace-context-${i}`}
                            label={t(
                                'Section text (up to 50,000 characters)',
                                'Texto da seção (até 50.000 caracteres)',
                            )}
                            value={section.text}
                            onChange={(text) => change(i, { text })}
                            pt={pt}
                            showDiagnostics={false}
                            maxCharacters={50000}
                        />
                        <Button
                            variant="ghost"
                            onClick={() => {
                                setSections(
                                    sections.filter((_, index) => index !== i),
                                );
                                setDirty(true);
                            }}
                        >
                            {t('Remove from draft', 'Remover do rascunho')}
                        </Button>
                    </fieldset>
                ))}
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        disabled={busy || sections.length >= 8}
                        onClick={() => {
                            setSections([
                                ...sections,
                                {
                                    id: `section-${crypto.randomUUID().slice(0, 8)}`,
                                    title: '',
                                    kind: 'instructions',
                                    visibility: 'workspace_members',
                                    text: '',
                                },
                            ]);
                            setDirty(true);
                        }}
                    >
                        {t('Add section', 'Adicionar seção')}
                    </Button>
                    <Button disabled={busy} onClick={() => void act('save')}>
                        {busy
                            ? t('Working…', 'Processando…')
                            : t(
                                  'Save private draft',
                                  'Salvar rascunho privado',
                              )}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy || dirty || !context.draft?.version_id}
                        onClick={() => void act('activate')}
                    >
                        {t('Activate saved version', 'Ativar versão salva')}
                    </Button>
                </div>
                <details className="rounded-xl border p-4">
                    <summary className="cursor-pointer font-medium">
                        {t(
                            'History and lifecycle',
                            'Histórico e ciclo de vida',
                        )}
                    </summary>
                    <ul className="my-3 space-y-1 text-sm">
                        {context.versions.map((version) => (
                            <li key={version.id}>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    disabled={busy}
                                    onClick={() => {
                                        setError('');
                                        void api<ContextVersion>(
                                            `${base(workspace)}/workspace-context/versions/${version.id}`,
                                        )
                                            .then(setPreview)
                                            .catch((e) =>
                                                setError(
                                                    contextError(e.message, pt),
                                                ),
                                            );
                                    }}
                                >
                                    {t(
                                        'Read activated version',
                                        'Ler versão ativada',
                                    )}{' '}
                                    {version.number}
                                    {version.id === context.active_version_id
                                        ? t(' · current', ' · atual')
                                        : ''}
                                </Button>
                            </li>
                        ))}
                    </ul>
                    {preview && (
                        <section
                            aria-label={t(
                                'Read-only version',
                                'Versão somente leitura',
                            )}
                            className="my-3 space-y-3 rounded-lg border p-3"
                        >
                            <h2>
                                {t('Version', 'Versão')} {preview.number}
                            </h2>
                            {preview.sections.map((section) => (
                                <div key={section.id}>
                                    <h3 className="font-medium">
                                        {section.title}
                                    </h3>
                                    <p className="text-sm break-words whitespace-pre-wrap">
                                        {section.text}
                                    </p>
                                </div>
                            ))}
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => {
                                    setSections(preview.sections);
                                    setDirty(true);
                                    setPreview(null);
                                }}
                            >
                                {t(
                                    'Use as private draft · save before activation',
                                    'Usar como rascunho privado · salvar antes de ativar',
                                )}
                            </Button>
                        </section>
                    )}
                    <p className="mb-3 text-sm text-muted-foreground">
                        {t(
                            'Project selections are pinned. Activating a newer version does not substitute older selections. Deactivation blocks all inherited use until reactivation.',
                            'A seleção do projeto é fixada. Ativar uma versão nova não substitui seleções antigas. A desativação bloqueia todo uso herdado até a reativação.',
                        )}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => void act('reload')}
                        >
                            {t(
                                'Explicitly reload current version into draft',
                                'Recarregar explicitamente a versão atual no rascunho',
                            )}
                        </Button>
                        <Button
                            variant="outline"
                            disabled={busy || !context.active_version_id}
                            onClick={() => void act('deactivate')}
                        >
                            {t(
                                'Deactivate workspace context',
                                'Desativar contexto do workspace',
                            )}
                        </Button>
                    </div>
                </details>
            </section>
        </PlatformLayout>
    );
}
