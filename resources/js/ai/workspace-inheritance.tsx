import { useT } from '@/platform/i18n';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { api } from '@/ai/api';
import {
    contextError,
    emptyInheritance,
    selectContextSection,
    type ContextSelection,
    type ContextVersion,
    type ContextView,
} from '@/ai/workspace-context';
import { Button } from '@/components/ui/button';

type Inheritance = {
    profile_id: string;
    selection: ContextSelection;
    workspace_context: ContextView;
};
export default function WorkspaceInheritance({ path }: { path: string }) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const [data, setData] = useState<Inheritance | null>(null);
    const [selection, setSelection] = useState(emptyInheritance);
    const [version, setVersion] = useState<ContextVersion | null>(null);
    const [error, setError] = useState('');
    const [status, setStatus] = useState('');
    const [busy, setBusy] = useState(false);
    const pending = useRef<{ json: string; key: string } | null>(null);
    const inFlight = useRef(false);
    const workspacePath = path.slice(0, path.lastIndexOf('/projects/'));
    useEffect(() => {
        const abort = new AbortController();
        setData(null);
        setVersion(null);
        setError('');
        void api<Inheritance>(
            `${path}/workspace-inheritance`,
            undefined,
            undefined,
            abort.signal,
        )
            .then((d) => {
                if (!abort.signal.aborted) {
                    setData(d);
                    setSelection(d.selection);
                }
            })
            .catch((e) => {
                if (!abort.signal.aborted)
                    setError(contextError(e.message, pt));
            });
        return () => abort.abort();
    }, [path, pt]);
    useEffect(() => {
        setVersion(null);
        setError('');
        if (!selection.version_id) return;
        const abort = new AbortController();
        void api<ContextVersion>(
            `${workspacePath}/workspace-context/versions/${selection.version_id}`,
            undefined,
            undefined,
            abort.signal,
        )
            .then((v) => {
                if (!abort.signal.aborted) setVersion(v);
            })
            .catch((e) => {
                if (!abort.signal.aborted)
                    setError(contextError(e.message, pt));
            });
        return () => abort.abort();
    }, [selection.version_id, workspacePath, pt]);
    async function save() {
        if (!data || inFlight.current) return;
        inFlight.current = true;
        setBusy(true);
        setError('');
        setStatus('');
        const body = { expected_profile_id: data.profile_id, selection };
        const json = JSON.stringify(body);
        if (pending.current?.json !== json)
            pending.current = { json, key: crypto.randomUUID() };
        try {
            const result = await api<{ activated: boolean; problem?: string }>(
                `${path}/workspace-inheritance`,
                body,
                pending.current.key,
            );
            pending.current = null;
            if (!result.activated) {
                setError(contextError(result.problem ?? '', pt));
                return;
            }
            const fresh = await api<Inheritance>(
                `${path}/workspace-inheritance`,
            );
            setData(fresh);
            setSelection(fresh.selection);
            setStatus(
                t(
                    'Inheritance saved for subsequent messages. Earlier runs are unchanged.',
                    'Herança salva para as próximas mensagens. Execuções anteriores não foram alteradas.',
                ),
            );
            router.reload({ only: ['project'] });
        } catch (e) {
            setError(
                contextError(e instanceof Error ? e.message : String(e), pt),
            );
        } finally {
            setBusy(false);
            inFlight.current = false;
        }
    }
    return (
        <details className="rounded-xl border p-3">
            <summary className="cursor-pointer font-medium">
                {t(
                    'Workspace context inheritance',
                    'Herança de contexto do workspace',
                )}
            </summary>
            <div className="mt-3 space-y-3 text-sm">
                <p className="text-muted-foreground">
                    {t(
                        'Off by default. Select an activated version and explicit sections. Instructions and attributed facts remain separate; existing project instructions are preserved.',
                        'Desativada por padrão. Selecione uma versão ativada e seções explícitas. Instruções e fatos atribuídos permanecem separados; as instruções do projeto são preservadas.',
                    )}
                </p>
                {error && (
                    <p role="alert" className="text-destructive">
                        {error}
                    </p>
                )}
                {data ? (
                    <>
                        <p>
                            {data.selection.enabled
                                ? t(
                                      'Current inheritance: enabled',
                                      'Herança atual: ativada',
                                  )
                                : t(
                                      'Current inheritance: off',
                                      'Herança atual: desativada',
                                  )}
                        </p>
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                disabled={
                                    busy || !data.workspace_context.active
                                }
                                checked={selection.enabled}
                                onChange={(e) =>
                                    setSelection(
                                        e.target.checked
                                            ? {
                                                  ...emptyInheritance(),
                                                  enabled: true,
                                                  version_id:
                                                      data.workspace_context
                                                          .active_version_id,
                                              }
                                            : emptyInheritance(),
                                    )
                                }
                            />
                            {t(
                                'Explicitly inherit workspace context',
                                'Herdar explicitamente o contexto do workspace',
                            )}
                        </label>
                        {selection.enabled && (
                            <>
                                <label className="block">
                                    {t('Pinned version', 'Versão fixada')}
                                    <select
                                        className="mt-1 w-full rounded-lg border bg-background p-2"
                                        value={selection.version_id ?? ''}
                                        disabled={busy}
                                        onChange={(e) =>
                                            setSelection({
                                                enabled: true,
                                                version_id:
                                                    e.target.value || null,
                                                instruction_sections: [],
                                                factual_sections: [],
                                            })
                                        }
                                    >
                                        <option value="">
                                            {t(
                                                'Select a version',
                                                'Selecione uma versão',
                                            )}
                                        </option>
                                        {data.workspace_context.versions.map(
                                            (v) => (
                                                <option key={v.id} value={v.id}>
                                                    v{v.number}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </label>
                                {version?.sections.map((section) => (
                                    <label
                                        key={section.id}
                                        className="flex items-start gap-2"
                                    >
                                        <input
                                            className="mt-1"
                                            type="checkbox"
                                            disabled={busy}
                                            checked={selection[
                                                section.kind === 'instructions'
                                                    ? 'instruction_sections'
                                                    : 'factual_sections'
                                            ].includes(section.id)}
                                            onChange={(e) =>
                                                setSelection(
                                                    selectContextSection(
                                                        selection,
                                                        section,
                                                        e.target.checked,
                                                    ),
                                                )
                                            }
                                        />
                                        <span>
                                            {section.title} ·{' '}
                                            {section.kind === 'instructions'
                                                ? t(
                                                      'Instructions',
                                                      'Instruções',
                                                  )
                                                : t(
                                                      'Attributed facts',
                                                      'Fatos atribuídos',
                                                  )}
                                            <span className="block text-xs text-muted-foreground">
                                                {section.visibility ===
                                                'administrators'
                                                    ? t(
                                                          'Use restricted to tenant administrators',
                                                          'Uso restrito a administradores do tenant',
                                                      )
                                                    : t(
                                                          'Authorized workspace members',
                                                          'Membros autorizados do workspace',
                                                      )}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </>
                        )}
                        {!data.workspace_context.active && (
                            <p>
                                {t(
                                    'No active workspace context. Ask an administrator to activate it.',
                                    'Nenhum contexto ativo no workspace. Peça a ativação a um administrador.',
                                )}
                            </p>
                        )}
                        <Button
                            variant="outline"
                            disabled={
                                busy ||
                                (selection.enabled &&
                                    (!version ||
                                        selection.instruction_sections.length +
                                            selection.factual_sections
                                                .length ===
                                            0))
                            }
                            onClick={() => void save()}
                        >
                            {busy
                                ? t('Saving…', 'Salvando…')
                                : t('Save inheritance', 'Salvar herança')}
                        </Button>
                    </>
                ) : (
                    <p role="status">{t('Loading…', 'Carregando…')}</p>
                )}
                <p role="status" aria-live="polite">
                    {status}
                </p>
            </div>
        </details>
    );
}
