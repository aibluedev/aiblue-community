import { useT, useLocale } from '@/platform/i18n';
import { useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import {
    Bold,
    Code,
    Heading1,
    Heading2,
    Link as LinkIcon,
    List,
    ListOrdered,
    Save,
    Square,
    X,
} from 'lucide-react';
import { api, ApiError, base, type Workspace } from '@/ai/api';
import SafeMarkdown from '@/ai/markdown';
import SourceCoverageDetails from '@/ai/source-coverage';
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
import { Spinner } from '@/components/ui/spinner';
import {
    decodeDraft,
    folderPath,
    formatSelection,
    plainPaste,
    sameText,
    type Draft,
} from './editing';
import { documentError } from './errors';
import FolderSelect from './folder-select';
import {
    documentsPath,
    type DocumentView,
    type Folder,
    type Listing,
    type Project,
} from './types';

function tabIdentity(): string {
    try {
        let id = sessionStorage.getItem('aiblue-canvas-tab');
        if (!id) {
            id = crypto.randomUUID();
            sessionStorage.setItem('aiblue-canvas-tab', id);
        }
        return id;
    } catch {
        return crypto.randomUUID();
    }
}
export default function Canvas({
    workspace,
    project,
    document: initial,
    pt,
    canPublish = false,
    conversations = [],
    defaultConversation,
    onClose,
    onChanged,
    onEditingChange,
    stream,
    onStop,
    stopping = false,
    generating = false,
}: {
    workspace: Workspace;
    project: Project;
    document: DocumentView;
    pt: boolean;
    canPublish?: boolean;
    conversations?: { id: string; title: string }[];
    defaultConversation?: string;
    onClose?: () => void;
    onChanged?: (d: DocumentView) => void;
    onEditingChange?: (editing: boolean) => void;
    stream?: { text: string; active: boolean; completed: boolean };
    onStop?: () => void;
    stopping?: boolean;
    generating?: boolean;
}) {
    const translateUi = useT();
    const locale = useLocale();
    const t = translateUi,
        root = documentsPath(workspace, project),
        path = `${root}/${initial.id}`;
    const actor = usePage().props.auth.user.id;
    const [doc, setDoc] = useState(initial),
        [title, setTitle] = useState(initial.title),
        [content, setContent] = useState(initial.content ?? '');
    const [dirty, setDirty] = useState(false),
        [saving, setSaving] = useState(false),
        [mutating, setMutating] = useState(false),
        [error, setError] = useState(''),
        [generationError, setGenerationError] = useState(''),
        [finalizing, setFinalizing] = useState(false),
        [exportError, setExportError] = useState(''),
        [exporting, setExporting] = useState(false),
        [notice, setNotice] = useState(''),
        [conflict, setConflict] = useState(false);
    const [preview, setPreview] = useState(false),
        [historical, setHistorical] = useState<DocumentView | null>(null),
        [folders, setFolders] = useState<Folder[]>([]);
    const [recovery, setRecovery] = useState<Draft | null>(null),
        [localWarning, setLocalWarning] = useState(false),
        [closeWarning, setCloseWarning] = useState(false);
    const [share, setShare] = useState(false),
        [destination, setDestination] = useState<string | null>(
            initial.folder_id,
        ),
        [expose, setExpose] = useState<'attachment' | 'knowledge' | null>(null),
        [conversation, setConversation] = useState(
            defaultConversation ?? initial.origin?.conversation_id ?? '',
        ),
        [newConversation, setNewConversation] = useState(false);
    const [link, setLink] = useState(false),
        [linkUrl, setLinkUrl] = useState('https://'),
        [retryAt, setRetryAt] = useState(0);
    useEffect(() => {
        onEditingChange?.(
            dirty || saving || mutating || recovery !== null || conflict,
        );
        return () => onEditingChange?.(false);
    }, [dirty, saving, mutating, recovery, conflict, onEditingChange]);
    const textarea = useRef<HTMLTextAreaElement>(null),
        titleInput = useRef<HTMLInputElement>(null);
    const latest = useRef({
            title: initial.title,
            content: initial.content ?? '',
        }),
        accepted = useRef({ ...latest.current }),
        version = useRef(initial.lock_version);
    const mutationGuard = useRef(false);
    const writer = useRef(crypto.randomUUID()),
        tab = useRef(tabIdentity());
    const prefix = `aiblue-canvas:${actor}:${project.id}:${initial.id}:`,
        draftKey = prefix + tab.current;
    const pending = useRef<{
            payload: {
                title: string;
                content: string;
                expected_version: number;
            };
            key: string;
        } | null>(null),
        inflight = useRef<Promise<boolean> | null>(null);
    const readonly = doc.kind !== 'editable' || !!historical || finalizing;
    const persist = () => {
        try {
            localStorage.setItem(
                draftKey,
                JSON.stringify({
                    ...latest.current,
                    base_version: version.current,
                    updated_at: Date.now(),
                    writer: writer.current,
                }),
            );
        } catch {
            setLocalWarning(true);
        }
    };
    const removeOwnDraft = () => {
        try {
            const draft = decodeDraft(localStorage.getItem(draftKey));
            if (
                draft?.writer === writer.current &&
                sameText(draft, accepted.current)
            )
                localStorage.removeItem(draftKey);
        } catch {
            setLocalWarning(true);
        }
    };
    useEffect(() => {
        if (
            doc.kind !== 'upload' ||
            !['quarantined', 'processing'].includes(doc.upload?.status ?? '')
        )
            return;
        let live = true,
            attempts = 0;
        let timer: ReturnType<typeof setTimeout>;
        const refreshPreparation = async () => {
            try {
                const next = await api<DocumentView>(path);
                if (!live) return;
                setDoc((current) => ({ ...current, upload: next.upload }));
                if (
                    ['quarantined', 'processing'].includes(
                        next.upload?.status ?? '',
                    ) &&
                    ++attempts < 80
                ) {
                    timer = setTimeout(refreshPreparation, 3000);
                } else if (attempts >= 80) {
                    setError(
                        t(
                            'Preparation is still pending. The original is preserved; reopen this document to check again.',
                            'A preparação ainda está pendente. O original foi preservado; reabra este documento para consultar novamente.',
                        ),
                    );
                }
            } catch (e) {
                if (live)
                    setError(
                        translateUi(
                            documentError(e, false),
                            documentError(e, true),
                        ),
                    );
            }
        };
        timer = setTimeout(refreshPreparation, 3000);
        return () => {
            live = false;
            clearTimeout(timer);
        };
    }, [path, doc.kind, doc.upload?.status, pt]);
    const detachedFromStream = useRef(!initial.following_run);
    const update = (next: { title: string; content: string }) => {
        detachedFromStream.current = true;
        latest.current = next;
        setTitle(next.title);
        setContent(next.content);
        setDirty(!sameText(next, accepted.current));
        persist();
    };
    useEffect(() => {
        if (!stream || detachedFromStream.current) return;
        const next = { title: latest.current.title, content: stream.text };
        latest.current = next;
        setContent(next.content);
    }, [stream?.text]);
    useEffect(() => {
        try {
            const candidates = Object.keys(localStorage)
                .filter((k) => k.startsWith(prefix))
                .map((k) => decodeDraft(localStorage.getItem(k)))
                .filter(
                    (d): d is Draft => !!d && !sameText(d, accepted.current),
                )
                .sort((a, b) => b.updated_at - a.updated_at);
            if (candidates[0]) setRecovery(candidates[0]);
        } catch {
            setLocalWarning(true);
        }
        void api<Listing>(root)
            .then((r) => setFolders(r.folders))
            .catch(() => {});
        titleInput.current?.focus();
        return () => {
            if (
                detachedFromStream.current &&
                !sameText(latest.current, accepted.current)
            ) {
                try {
                    localStorage.setItem(
                        draftKey,
                        JSON.stringify({
                            ...latest.current,
                            base_version: version.current,
                            updated_at: Date.now(),
                            writer: writer.current,
                        }),
                    );
                } catch {
                    /* The editor already exposes unavailable local draft storage. */
                }
            }
        };
    }, [prefix, draftKey, root]);
    useEffect(() => {
        const before = (e: BeforeUnloadEvent) => {
            if (
                detachedFromStream.current &&
                !sameText(latest.current, accepted.current)
            ) {
                e.preventDefault();
                e.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', before);
        return () => window.removeEventListener('beforeunload', before);
    }, []);
    const accept = (next: DocumentView, replace: boolean) => {
        version.current = next.lock_version;
        setDoc(next);
        onChanged?.(next);
        if (replace) {
            const value = { title: next.title, content: next.content ?? '' };
            accepted.current = value;
            latest.current = value;
            setTitle(value.title);
            setContent(value.content);
            setDirty(false);
            pending.current = null;
            setConflict(false);
            setError('');
            removeOwnDraft();
        }
    };
    const finalize = async () => {
        const run = doc.origin_run_id;
        if (!run || !doc.following_run || detachedFromStream.current) return;
        setFinalizing(true);
        setGenerationError('');
        try {
            const next = await api<DocumentView>(
                `${root}/from-run`,
                { run_id: run },
                `canvas-run-${run}`,
            );
            if (next.following_run)
                throw new Error('document_generation_incomplete');
            const preserveEdits = detachedFromStream.current;
            detachedFromStream.current = true;
            if (preserveEdits) {
                accepted.current = {
                    title: next.title,
                    content: next.content ?? '',
                };
            }
            accept(next, !preserveEdits);
            if (preserveEdits) persist();
        } catch (e) {
            setGenerationError(
                t(documentError(e, false), documentError(e, true)),
            );
        } finally {
            setFinalizing(false);
        }
    };
    useEffect(() => {
        if (stream?.completed && doc.following_run) void finalize();
    }, [stream?.completed, doc.following_run]);
    const save = (): Promise<boolean> => {
        if (inflight.current) return inflight.current;
        if (doc.following_run && !detachedFromStream.current)
            return Promise.resolve(false);
        if (
            doc.kind !== 'editable' ||
            historical ||
            (!pending.current && sameText(latest.current, accepted.current))
        )
            return Promise.resolve(true);
        const request = pending.current ?? {
            payload: { ...latest.current, expected_version: version.current },
            key: crypto.randomUUID(),
        };
        pending.current = request;
        setSaving(true);
        setError('');
        const task = (async () => {
            try {
                const next = await api<DocumentView>(
                    `${path}/save`,
                    request.payload,
                    request.key,
                );
                accepted.current = {
                    title: request.payload.title,
                    content: request.payload.content,
                };
                version.current = next.lock_version;
                setDoc(next);
                onChanged?.(next);
                pending.current = null;
                setConflict(false);
                const more = !sameText(latest.current, accepted.current);
                setDirty(more);
                if (more) persist();
                else removeOwnDraft();
                return true;
            } catch (e) {
                setError(
                    translateUi(
                        documentError(e, false),
                        documentError(e, true),
                    ),
                );
                if (e instanceof ApiError && e.status === 409)
                    setConflict(true);
                if (e instanceof ApiError && e.retryAfter)
                    setRetryAt(Date.now() + e.retryAfter * 1000);
                persist();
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
        if (
            (stream?.active && !detachedFromStream.current) ||
            !dirty ||
            saving ||
            mutating ||
            error ||
            conflict ||
            readonly ||
            recovery
        )
            return;
        const timer = window.setTimeout(() => void save(), 1200);
        return () => clearTimeout(timer);
    });
    const flush = async () => {
        if (doc.following_run && !detachedFromStream.current) return true;
        for (let i = 0; i < 3; i++) {
            if (inflight.current && !(await inflight.current)) return false;
            if (!pending.current && sameText(latest.current, accepted.current))
                return true;
            if (!(await save())) return false;
        }
        return sameText(latest.current, accepted.current);
    };
    useEffect(() => {
        if (!retryAt) return;
        const timer = window.setTimeout(
            () => setRetryAt(0),
            Math.max(0, retryAt - Date.now()),
        );
        return () => clearTimeout(timer);
    }, [retryAt]);
    const perform = async (fn: () => Promise<void>) => {
        if (mutationGuard.current) return;
        mutationGuard.current = true;
        setMutating(true);
        setNotice('');
        setError('');
        try {
            await fn();
        } catch (e) {
            setError(
                translateUi(documentError(e, false), documentError(e, true)),
            );
            if (e instanceof ApiError && e.status === 409) setConflict(true);
            persist();
        } finally {
            mutationGuard.current = false;
            setMutating(false);
        }
    };
    const applyFormat = (kind: string, url?: string) => {
        if (!textarea.current) return;
        try {
            const f = formatSelection(
                content,
                textarea.current.selectionStart,
                textarea.current.selectionEnd,
                kind,
                t('text', 'texto'),
                url,
            );
            update({ title, content: f.text });
            requestAnimationFrame(() => {
                textarea.current?.focus();
                textarea.current?.setSelectionRange(f.start, f.end);
            });
        } catch (e) {
            setError(
                translateUi(documentError(e, false), documentError(e, true)),
            );
        }
    };
    const recoverAsCopy = () =>
        void perform(async () => {
            const source = recovery ?? { ...latest.current };
            const next = await api<DocumentView>(
                root,
                {
                    title: `${source.title} (${t('recovered', 'recuperado')})`.slice(
                        0,
                        160,
                    ),
                    content: source.content,
                },
                crypto.randomUUID(),
            );
            setNotice(
                t(
                    'A separate recovery document was saved.',
                    'Um documento separado de recuperação foi salvo.',
                ),
            );
            window.location.assign(`${root}/${next.id}`);
        });
    const selected = historical ?? doc,
        selectedId = selected.selected_revision.id;
    const isPreviewRevision = (reason?: string) =>
        !!doc.origin_run_id &&
        ['created', 'generated_preview'].includes(reason ?? '');
    const download = async (format: 'pdf' | 'docx') => {
        setExporting(true);
        setExportError('');
        try {
            const response = await fetch(
                `${path}/revisions/${selectedId}/export?format=${format}`,
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                },
            );
            if (!response.ok) {
                const error = (await response.json().catch(() => ({}))) as {
                    message?: string;
                };
                throw new ApiError(
                    error.message ?? 'document_export_failed',
                    response.status,
                );
            }
            const file = await response.blob();
            if (
                file.type !==
                (format === 'pdf'
                    ? 'application/pdf'
                    : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
            )
                throw new Error('document_export_failed');
            const url = URL.createObjectURL(file);
            const link = document.createElement('a');
            link.href = url;
            link.download =
                (selected.selected_revision.title ?? selected.title).replace(
                    /[/\\]/g,
                    '-',
                ) +
                '.' +
                format;
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch (e) {
            setExportError(t(documentError(e, false), documentError(e, true)));
        } finally {
            setExporting(false);
        }
    };
    const location =
        folderPath(folders, doc.folder_id) ||
        doc.location.map((f) => f.name).join(' / ') ||
        t('Project root', 'Raiz do projeto');
    return (
        <section
            className="flex h-full min-h-0 flex-col bg-background"
            aria-label={translateUi('Canvas')}
            onKeyDown={(e) => {
                if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 's') {
                    e.preventDefault();
                    void save();
                }
            }}
        >
            <header className="space-y-3 border-b p-4">
                <div className="flex items-center justify-between gap-3">
                    <h2 className="text-sm font-medium">Canvas</h2>
                    {generating && onStop && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={stopping}
                            onClick={onStop}
                        >
                            <Square className="size-3.5" />
                            {stopping
                                ? t('Stopping…', 'Interrompendo…')
                                : t('Stop generating', 'Parar geração')}
                        </Button>
                    )}
                    {onClose && (
                        <Button
                            variant="ghost"
                            size="icon"
                            id="canvas-close"
                            aria-label={t(
                                'Back to chat · Close Canvas',
                                'Voltar ao chat · Fechar Canvas',
                            )}
                            onClick={() => {
                                if (dirty && (error || conflict)) {
                                    setCloseWarning(true);
                                    return;
                                }
                                void flush().then((ok) =>
                                    ok ? onClose() : setCloseWarning(true),
                                );
                            }}
                        >
                            <X />
                        </Button>
                    )}
                </div>
                <Label className="sr-only" htmlFor={`canvas-title-${doc.id}`}>
                    {t('Document title', 'Título do documento')}
                </Label>
                <Input
                    ref={titleInput}
                    id={`canvas-title-${doc.id}`}
                    dir="auto"
                    value={
                        historical?.versions.find((v) => v.id === selectedId)
                            ?.title ?? title
                    }
                    readOnly={readonly}
                    disabled={mutating}
                    onChange={(e) => update({ title: e.target.value, content })}
                    maxLength={160}
                />
                <p className="text-xs text-muted-foreground">
                    {project.name} / {location} ·{' '}
                    {doc.working_copy
                        ? t(
                              'Canvas working copy · not in Documents',
                              'Rascunho Canvas · fora de Documentos',
                          )
                        : doc.visibility === 'private'
                          ? t('Private draft', 'Rascunho privado')
                          : t(
                                'Shared project document',
                                'Documento compartilhado no projeto',
                            )}
                </p>
                <div className="flex flex-wrap items-center gap-2 text-xs">
                    <span role="status">
                        {saving
                            ? t('Saving…', 'Salvando…')
                            : error
                              ? t(
                                    'Save unconfirmed',
                                    'Salvamento não confirmado',
                                )
                              : dirty
                                ? t('Unsaved draft', 'Rascunho não salvo')
                                : t(
                                      doc.working_copy
                                          ? 'Working copy recovered on server'
                                          : 'Saved on the server',
                                      doc.working_copy
                                          ? 'Rascunho recuperável no servidor'
                                          : 'Salvo no servidor',
                                  )}{' '}
                        · v{selected.selected_revision.number}
                    </span>
                    {doc.working_copy &&
                        !readonly &&
                        (!doc.following_run || dirty) && (
                            <Button
                                size="sm"
                                disabled={saving || mutating}
                                onClick={() =>
                                    void perform(async () => {
                                        if (!(await flush())) return;
                                        const result = await api<{
                                            lock_version: number;
                                        }>(`${path}/organize`, {
                                            expected_version: version.current,
                                            save_to_documents: true,
                                        });
                                        version.current = result.lock_version;
                                        const next = {
                                            ...doc,
                                            working_copy: false,
                                            lock_version: result.lock_version,
                                        };
                                        setDoc(next);
                                        onChanged?.(next);
                                        setNotice(
                                            t(
                                                'Saved privately in Documents. Sharing and knowledge are unchanged.',
                                                'Salvo em Documentos como privado. Compartilhamento e conhecimento não foram alterados.',
                                            ),
                                        );
                                    })
                                }
                            >
                                {t('Save to Documents', 'Salvar em Documentos')}
                            </Button>
                        )}
                    {!doc.working_copy &&
                        doc.visibility === 'private' &&
                        !readonly && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={mutating}
                                onClick={() => setShare(true)}
                            >
                                {t('Save to project', 'Salvar no projeto')}
                            </Button>
                        )}
                </div>
            </header>
            <div className="min-h-0 flex-1 space-y-4 overflow-auto p-4">
                {doc.following_run && !stream?.active && !generationError && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {detachedFromStream.current
                            ? t(
                                  'Your edits are independent of the generated response.',
                                  'Suas edições são independentes da resposta gerada.',
                              )
                            : stream?.completed
                              ? t(
                                    'Saving the complete document to Canvas.',
                                    'Salvando o documento completo no Canvas.',
                                )
                              : t(
                                    'This is a draft from an incomplete generation. The response remains in Chat.',
                                    'Este é um rascunho de uma geração incompleta. A resposta permanece no Chat.',
                                )}
                    </p>
                )}
                {generationError && (
                    <div role="alert" className="space-y-2 text-sm">
                        <p>{generationError}</p>
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={finalizing}
                            onClick={() => void finalize()}
                        >
                            {t('Retry finalizing', 'Tentar concluir')}
                        </Button>
                    </div>
                )}
                {stream?.active && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {detachedFromStream.current
                            ? t(
                                  'Your edits are independent. Generation continues in Chat; it will not overwrite this draft.',
                                  'Suas edições são independentes. A geração continua no Chat e não sobrescreverá este rascunho.',
                              )
                            : t(
                                  'Following generated text. Editing makes this an independent draft. Closing Canvas does not stop the response.',
                                  'Acompanhando o texto gerado. Ao editar, este rascunho fica independente. Fechar o Canvas não interrompe a resposta.',
                              )}
                    </p>
                )}
                {error && (
                    <div
                        role="alert"
                        className="space-y-2 rounded-xl border border-destructive/30 p-3 text-sm"
                    >
                        <p>{error}</p>
                        <div className="flex flex-wrap gap-2">
                            {!conflict && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={saving || Date.now() < retryAt}
                                    onClick={() => void save()}
                                >
                                    {t('Retry save', 'Tentar salvar')}
                                </Button>
                            )}
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    void perform(async () => {
                                        persist();
                                        const next =
                                            await api<DocumentView>(path);
                                        accept(next, true);
                                        setRecovery(null);
                                    })
                                }
                            >
                                {t(
                                    'Load server version',
                                    'Carregar versão do servidor',
                                )}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={recoverAsCopy}
                            >
                                {t(
                                    'Save draft as a new document',
                                    'Salvar rascunho como novo documento',
                                )}
                            </Button>
                        </div>
                    </div>
                )}
                {notice && (
                    <p role="status" className="status-message">
                        {notice}
                    </p>
                )}
                {localWarning && (
                    <p role="alert" className="text-sm text-destructive">
                        {t(
                            'Local draft storage is unavailable. Keep this editor open until the server confirms saving.',
                            'O armazenamento local de rascunhos está indisponível. Mantenha o editor aberto até a confirmação do servidor.',
                        )}
                    </p>
                )}
                {recovery && (
                    <div className="space-y-2 rounded-xl border p-3 text-sm">
                        <p>
                            {t(
                                'A recoverable local draft was found. It will not overwrite the server automatically.',
                                'Foi encontrado um rascunho local recuperável. Ele não sobrescreverá o servidor automaticamente.',
                            )}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                onClick={() => {
                                    const recovered = recovery;
                                    setRecovery(null);
                                    if (
                                        recovered.base_version !==
                                        version.current
                                    ) {
                                        setConflict(true);
                                        setError(
                                            t(
                                                'This draft is based on another server version. Save a separate copy or explicitly load the server.',
                                                'Este rascunho parte de outra versão do servidor. Salve uma cópia separada ou carregue o servidor explicitamente.',
                                            ),
                                        );
                                    }
                                    update({
                                        title: recovered.title,
                                        content: recovered.content,
                                    });
                                }}
                            >
                                {t('Recover draft', 'Recuperar rascunho')}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={recoverAsCopy}
                            >
                                {t(
                                    'Recover as a separate document',
                                    'Recuperar como documento separado',
                                )}
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setRecovery(null)}
                            >
                                {t(
                                    'Keep server version',
                                    'Manter versão do servidor',
                                )}
                            </Button>
                        </div>
                    </div>
                )}
                {doc.kind === 'upload' ? (
                    <div className="space-y-4">
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Uploaded original · read only. PDFs and binary files are not editable text.',
                                'Original enviado · somente leitura. PDFs e binários não são texto editável.',
                            )}
                        </p>
                        {doc.upload && (
                            <>
                                <p role="status" className="text-sm">
                                    {['quarantined', 'processing'].includes(
                                        doc.upload.status,
                                    )
                                        ? t(
                                              'Preparing original…',
                                              'Preparando original…',
                                          )
                                        : doc.upload.status === 'ready'
                                          ? t(
                                                'Prepared; not yet analyzed',
                                                'Preparado; ainda não analisado',
                                            )
                                          : t(
                                                'Preparation incomplete or failed',
                                                'Preparação incompleta ou falhou',
                                            )}
                                </p>
                                <SourceCoverageDetails
                                    coverage={doc.upload.coverage}
                                    pt={pt}
                                />
                            </>
                        )}
                        {doc.content !== null && (
                            <pre className="overflow-auto rounded-xl border p-4 text-sm whitespace-pre-wrap">
                                {doc.content}
                            </pre>
                        )}
                        <Button asChild variant="outline">
                            <a
                                href={`${path}/revisions/${doc.revision.id}/export?format=original`}
                            >
                                {t('Download original', 'Baixar original')}
                            </a>
                        </Button>
                    </div>
                ) : (
                    <>
                        <div
                            className="flex flex-wrap gap-1"
                            aria-label={t('Formatting', 'Formatação')}
                        >
                            {[
                                {
                                    kind: 'h1',
                                    label: t('Heading', 'Título'),
                                    Icon: Heading1,
                                },
                                {
                                    kind: 'h2',
                                    label: t('Subheading', 'Subtítulo'),
                                    Icon: Heading2,
                                },
                                {
                                    kind: 'bold',
                                    label: t('Bold', 'Negrito'),
                                    Icon: Bold,
                                },
                                {
                                    kind: 'list',
                                    label: t('Bullet list', 'Lista'),
                                    Icon: List,
                                },
                                {
                                    kind: 'numbered',
                                    label: t('Numbered list', 'Lista numerada'),
                                    Icon: ListOrdered,
                                },
                                {
                                    kind: 'code',
                                    label: t('Code block', 'Bloco de código'),
                                    Icon: Code,
                                },
                            ].map(({ kind, label, Icon }) => (
                                <Button
                                    key={kind}
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    title={label}
                                    aria-label={label}
                                    disabled={readonly || preview || mutating}
                                    onClick={() => applyFormat(kind)}
                                >
                                    <Icon />
                                </Button>
                            ))}
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                aria-label={t('Insert link', 'Inserir link')}
                                disabled={readonly || preview || mutating}
                                onClick={() => setLink(true)}
                            >
                                <LinkIcon />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setPreview(!preview)}
                            >
                                {preview
                                    ? t('Edit text', 'Editar texto')
                                    : t('Preview', 'Prévia')}
                            </Button>
                            {!readonly && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    disabled={
                                        saving ||
                                        mutating ||
                                        (doc.following_run && !dirty)
                                    }
                                    onClick={() => void save()}
                                >
                                    <Save />
                                    {doc.working_copy
                                        ? t(
                                              'Save working copy',
                                              'Salvar rascunho',
                                          )
                                        : t('Save', 'Salvar')}
                                </Button>
                            )}
                        </div>
                        {historical && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Historical revision · read only. Restoring creates a new current version.',
                                    'Versão histórica · somente leitura. Restaurar cria uma nova versão atual.',
                                )}
                            </p>
                        )}
                        {preview ? (
                            <SafeMarkdown>
                                {historical?.content ?? content}
                            </SafeMarkdown>
                        ) : (
                            <>
                                <Label
                                    className="sr-only"
                                    htmlFor={`canvas-content-${doc.id}`}
                                >
                                    {t('Document text', 'Texto do documento')}
                                </Label>
                                <textarea
                                    ref={textarea}
                                    id={`canvas-content-${doc.id}`}
                                    dir="auto"
                                    className="min-h-[50dvh] w-full resize-y rounded-xl border bg-background p-4 font-sans text-sm leading-7 focus-visible:outline-2 focus-visible:outline-ring"
                                    value={historical?.content ?? content}
                                    readOnly={readonly}
                                    disabled={mutating}
                                    onChange={(e) =>
                                        update({
                                            title,
                                            content: e.target.value,
                                        })
                                    }
                                    onPaste={(e) => {
                                        if (readonly) return;
                                        e.preventDefault();
                                        const field = e.currentTarget,
                                            start = field.selectionStart,
                                            end = field.selectionEnd,
                                            paste = plainPaste(
                                                e.clipboardData.getData(
                                                    'text/plain',
                                                ),
                                            );
                                        update({
                                            title,
                                            content:
                                                content.slice(0, start) +
                                                paste +
                                                content.slice(end),
                                        });
                                        requestAnimationFrame(() =>
                                            field.setSelectionRange(
                                                start + paste.length,
                                                start + paste.length,
                                            ),
                                        );
                                    }}
                                />
                            </>
                        )}
                        <p className="text-xs text-muted-foreground">
                            {new TextEncoder()
                                .encode(historical?.content ?? content)
                                .length.toLocaleString(locale)}{' '}
                            / {(128000).toLocaleString(locale)} bytes ·{' '}
                            {t(
                                'Markdown text. Pasted rich HTML is handled as plain text.',
                                'Texto Markdown. HTML rico colado é tratado como texto simples.',
                            )}
                        </p>
                    </>
                )}
                <details className="rounded-xl border p-3">
                    <summary className="cursor-pointer text-sm font-medium">
                        {t('Version history', 'Histórico de versões')}
                    </summary>
                    <div className="mt-3 space-y-2">
                        {doc.versions
                            .filter((v) => !isPreviewRevision(v.reason))
                            .map((v) => (
                                <div
                                    key={v.id}
                                    className="flex flex-wrap items-center gap-2 text-sm"
                                >
                                    <span>
                                        v{v.number} · {v.created_at}
                                    </span>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        disabled={
                                            saving ||
                                            mutating ||
                                            dirty ||
                                            !!error ||
                                            conflict
                                        }
                                        onClick={() =>
                                            void perform(async () => {
                                                if (v.id === doc.revision.id) {
                                                    setHistorical(null);
                                                    return;
                                                }
                                                setHistorical(
                                                    await api<DocumentView>(
                                                        `${path}?revision=${v.id}`,
                                                    ),
                                                );
                                            })
                                        }
                                    >
                                        {t('Open', 'Abrir')}
                                    </Button>
                                    {doc.kind === 'editable' &&
                                        v.id !== doc.revision.id && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    saving ||
                                                    mutating ||
                                                    dirty ||
                                                    !!error ||
                                                    conflict
                                                }
                                                onClick={() =>
                                                    void perform(async () => {
                                                        const next =
                                                            await api<DocumentView>(
                                                                `${path}/restore-version`,
                                                                {
                                                                    revision_id:
                                                                        v.id,
                                                                    expected_version:
                                                                        version.current,
                                                                },
                                                                crypto.randomUUID(),
                                                            );
                                                        setHistorical(null);
                                                        accept(next, true);
                                                        setNotice(
                                                            t(
                                                                'A new version was created from the selected revision.',
                                                                'Uma nova versão foi criada a partir da revisão escolhida.',
                                                            ),
                                                        );
                                                    })
                                                }
                                            >
                                                {t(
                                                    'Restore as a new version',
                                                    'Restaurar como nova versão',
                                                )}
                                            </Button>
                                        )}
                                </div>
                            ))}
                        {dirty && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Save or resolve the current draft before opening history.',
                                    'Salve ou resolva o rascunho atual antes de abrir o histórico.',
                                )}
                            </p>
                        )}
                    </div>
                </details>
                <div className="flex flex-wrap gap-2">
                    {doc.kind === 'editable' &&
                        !dirty &&
                        !saving &&
                        !doc.following_run &&
                        !isPreviewRevision(
                            selected.selected_revision.reason,
                        ) && (
                            <>
                                <Button asChild size="sm" variant="outline">
                                    <a
                                        href={`${path}/revisions/${selectedId}/export?format=md`}
                                    >
                                        {t(
                                            'Export Markdown',
                                            'Exportar Markdown',
                                        )}
                                    </a>
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={exporting}
                                    onClick={() => void download('pdf')}
                                >
                                    {t('Export PDF', 'Exportar PDF')}
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={exporting}
                                    onClick={() => void download('docx')}
                                >
                                    {t('Export Word', 'Exportar Word')}
                                </Button>
                                <Button asChild size="sm" variant="outline">
                                    <a
                                        href={`${path}/revisions/${selectedId}/export?format=txt`}
                                    >
                                        {t(
                                            'Export plain text',
                                            'Exportar texto simples',
                                        )}
                                    </a>
                                </Button>
                            </>
                        )}
                    {exporting && (
                        <Spinner
                            aria-label={t(
                                'Converting revision',
                                'Convertendo versão',
                            )}
                        />
                    )}
                    {exportError && (
                        <p role="alert" className="text-sm text-destructive">
                            {exportError}
                        </p>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={
                            !!doc.working_copy || dirty || saving || mutating
                        }
                        onClick={() => setExpose('attachment')}
                    >
                        {t(
                            'Attach selected version to chat',
                            'Anexar versão selecionada ao chat',
                        )}
                    </Button>
                    {canPublish && doc.visibility === 'project' && (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={
                                !!doc.working_copy ||
                                dirty ||
                                saving ||
                                mutating
                            }
                            onClick={() => setExpose('knowledge')}
                        >
                            {t(
                                'Publish selected version as knowledge',
                                'Publicar versão selecionada como conhecimento',
                            )}
                        </Button>
                    )}
                </div>
                {doc.origin && (
                    <a
                        className="text-xs text-muted-foreground underline"
                        href={`${base(workspace)}/projects/${project.id}/chat/${doc.origin.conversation_id}`}
                    >
                        {t(
                            'Originating conversation (original transcript preserved)',
                            'Conversa de origem (transcrição original preservada)',
                        )}
                    </a>
                )}
            </div>
            <Dialog open={share} onOpenChange={setShare}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('Save to project', 'Salvar no projeto')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'Authorized project members can read and edit the document. Saving does not publish knowledge.',
                                'Os membros autorizados do projeto poderão ler e editar o documento. Salvar não publica conhecimento.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void perform(async () => {
                                if (!(await flush())) return;
                                const result = await api<{
                                    lock_version: number;
                                }>(`${path}/organize`, {
                                    expected_version: version.current,
                                    title: latest.current.title,
                                    folder_id: destination,
                                    share_to_project: true,
                                });
                                version.current = result.lock_version;
                                const next = {
                                    ...doc,
                                    title: latest.current.title,
                                    folder_id: destination,
                                    visibility: 'project' as const,
                                    working_copy: false,
                                    lock_version: result.lock_version,
                                };
                                setDoc(next);
                                onChanged?.(next);
                                setShare(false);
                                setNotice(
                                    t(
                                        'Saved and shared in this project. Knowledge is unchanged.',
                                        'Salvo e compartilhado neste projeto. O conhecimento não foi alterado.',
                                    ),
                                );
                            });
                        }}
                    >
                        <div className="field-stack">
                            <Label htmlFor="canvas-share-title">
                                {t('Title', 'Título')}
                            </Label>
                            <Input
                                id="canvas-share-title"
                                value={title}
                                onChange={(e) =>
                                    update({ title: e.target.value, content })
                                }
                                maxLength={160}
                                required
                            />
                        </div>
                        <div className="field-stack">
                            <Label htmlFor="canvas-share-folder">
                                {t('Folder (optional)', 'Pasta (opcional)')}
                            </Label>
                            <FolderSelect
                                id="canvas-share-folder"
                                folders={folders}
                                value={destination}
                                onChange={setDestination}
                                pt={pt}
                            />
                        </div>
                        <Button disabled={mutating || saving}>
                            {mutating && <Spinner />}
                            {t('Save to project', 'Salvar no projeto')}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog
                open={!!expose}
                onOpenChange={(open) => {
                    if (!open) setExpose(null);
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {expose === 'knowledge'
                                ? t(
                                      'Publish knowledge',
                                      'Publicar conhecimento',
                                  )
                                : t(
                                      'Attach saved version',
                                      'Anexar versão salva',
                                  )}
                        </DialogTitle>
                        <DialogDescription>
                            {expose === 'knowledge'
                                ? t(
                                      'This exact saved revision becomes reusable project knowledge after bounded extraction/indexing. Future edits do not update it automatically.',
                                      'Esta revisão salva passa a ser conhecimento reutilizável do projeto após extração/indexação limitada. Edições futuras não a atualizam automaticamente.',
                                  )
                                : t(
                                      'Only the chosen conversation receives a copy of this saved revision. Later edits do not change that evidence.',
                                      'Somente a conversa escolhida recebe uma cópia desta revisão salva. Edições posteriores não alteram essa evidência.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void perform(async () => {
                                let target = conversation;
                                if (
                                    expose === 'attachment' &&
                                    newConversation
                                ) {
                                    const c = await api<{ id: string }>(
                                        `${base(workspace)}/projects/${project.id}/conversations`,
                                        { title: doc.title.slice(0, 100) },
                                    );
                                    target = c.id;
                                    setConversation(target);
                                    setNewConversation(false);
                                }
                                await api(`${path}/expose`, {
                                    kind: expose,
                                    revision_id: selectedId,
                                    ...(expose === 'attachment'
                                        ? { conversation_id: target }
                                        : {}),
                                });
                                setExpose(null);
                                setNotice(
                                    t(
                                        'Saved revision sent for bounded text preparation. No AI request was made.',
                                        'Versão salva enviada à preparação limitada do texto. Nenhuma chamada de IA foi feita.',
                                    ),
                                );
                            });
                        }}
                    >
                        <p className="text-sm">
                            {doc.title} · v{selected.selected_revision.number}
                        </p>
                        {expose === 'attachment' && (
                            <>
                                <Label htmlFor="canvas-conversation">
                                    {t('Conversation', 'Conversa')}
                                </Label>
                                <select
                                    id="canvas-conversation"
                                    className="w-full rounded-lg border bg-background p-2"
                                    value={
                                        newConversation ? '__new' : conversation
                                    }
                                    onChange={(e) => {
                                        setNewConversation(
                                            e.target.value === '__new',
                                        );
                                        if (e.target.value !== '__new')
                                            setConversation(e.target.value);
                                    }}
                                    required
                                >
                                    <option value="" disabled>
                                        {t(
                                            'Choose a conversation',
                                            'Escolha uma conversa',
                                        )}
                                    </option>
                                    {conversations.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.title}
                                        </option>
                                    ))}
                                    <option value="__new">
                                        {t(
                                            'New private conversation',
                                            'Nova conversa privada',
                                        )}
                                    </option>
                                </select>
                            </>
                        )}
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Existing PDF/page/text/source limits apply. Prepared text is not proof of model analysis.',
                                'Os limites existentes de PDF/páginas/texto/fontes se aplicam. Texto preparado não comprova análise pelo modelo.',
                            )}
                        </p>
                        <Button
                            disabled={
                                mutating ||
                                (expose === 'attachment' &&
                                    !conversation &&
                                    !newConversation)
                            }
                        >
                            {mutating && <Spinner />}
                            {expose === 'knowledge'
                                ? t(
                                      'Publish this version',
                                      'Publicar esta versão',
                                  )
                                : t(
                                      'Attach this version',
                                      'Anexar esta versão',
                                  )}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog open={link} onOpenChange={setLink}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('Insert link', 'Inserir link')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'Links open outside the editor. Use an http or https destination.',
                                'Links abrem fora do editor. Use um destino http ou https.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            applyFormat('link', linkUrl);
                            setLink(false);
                        }}
                    >
                        <Label htmlFor="canvas-link-url">URL</Label>
                        <Input
                            id="canvas-link-url"
                            type="url"
                            value={linkUrl}
                            onChange={(e) => setLinkUrl(e.target.value)}
                            required
                        />
                        <Button>{t('Insert', 'Inserir')}</Button>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog open={closeWarning} onOpenChange={setCloseWarning}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t(
                                'Keep the recoverable draft?',
                                'Manter o rascunho recuperável?',
                            )}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'The latest changes are not confirmed on the server. They remain in this browser if local storage is available; the previous saved version stays on the server.',
                                'As alterações mais recentes não foram confirmadas no servidor. Elas ficam neste navegador se o armazenamento local estiver disponível; a versão salva anterior permanece no servidor.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <Button
                        variant="outline"
                        onClick={() => setCloseWarning(false)}
                    >
                        {t('Keep editing', 'Continuar editando')}
                    </Button>
                    <Button
                        onClick={() => {
                            persist();
                            onClose?.();
                        }}
                    >
                        {t('Keep draft and close', 'Manter rascunho e fechar')}
                    </Button>
                </DialogContent>
            </Dialog>
        </section>
    );
}
