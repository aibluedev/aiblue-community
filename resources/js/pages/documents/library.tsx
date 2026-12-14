import { useLocale, useT } from '@/platform/i18n';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    sourceFileLimit,
    sourceLimitsText,
    type SourceLimits,
} from '@/ai/source-limits';
import {
    AudioLines,
    FilePlus,
    FileText,
    FolderPlus,
    Folder as FolderIcon,
    MoreHorizontal,
    Search,
    Upload,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { api, ApiError, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { folderPath } from '@/documents/editing';
import { documentError } from '@/documents/errors';
import FolderSelect from '@/documents/folder-select';
import {
    documentsPath,
    type DocumentRow,
    type DocumentView,
    type Folder,
    type Listing,
    type Project,
} from '@/documents/types';
import PlatformLayout from '@/platform/layout';

type Action = {
    kind: 'new' | 'folder' | 'organize' | 'duplicate' | 'folder-edit';
    doc?: DocumentRow;
    folder?: Folder;
};
export default function Library({
    workspace,
    project,
    library,
    sourceLimits,
}: {
    workspace: Workspace;
    project: Project;
    library: Listing;
    sourceLimits: SourceLimits;
}) {
    const translateUi = useT();
    const uiLocale = useLocale();
    const pt = usePage().props.locale === 'pt_BR',
        t = translateUi,
        root = documentsPath(workspace, project);
    const [data, setData] = useState(library),
        [query, setQuery] = useState(library.query),
        [error, setError] = useState(''),
        [notice, setNotice] = useState(''),
        [busy, setBusy] = useState(false);
    const [action, setAction] = useState<Action | null>(null),
        [title, setTitle] = useState(''),
        [folder, setFolder] = useState<string | null>(library.folder_id);
    const guard = useRef(false),
        fileInput = useRef<HTMLInputElement>(null),
        pendingKey = useRef(crypto.randomUUID());
    const listPath = (folderId: string | null, q: string, trash: boolean) =>
        `${root}?${new URLSearchParams({ ...(folderId ? { folder: folderId } : {}), ...(q ? { q } : {}), ...(trash ? { trash: '1' } : {}) })}`;
    const refresh = async (
        folderId = data.folder_id,
        q = data.query,
        trash = data.trash,
    ) => {
        const next = await api<Listing>(listPath(folderId, q, trash));
        setData(next);
        return next;
    };
    const perform = async (fn: () => Promise<void>) => {
        if (guard.current) return;
        guard.current = true;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await fn();
        } catch (e) {
            setError(
                translateUi(documentError(e, false), documentError(e, true)),
            );
        } finally {
            guard.current = false;
            setBusy(false);
        }
    };
    useEffect(() => {
        if (
            !data.documents.some(
                (d) =>
                    d.upload &&
                    ['quarantined', 'processing'].includes(d.upload.status),
            )
        )
            return;
        let stopped = false;
        const abort = new AbortController();
        let timer: ReturnType<typeof setTimeout>;
        const poll = async () => {
            try {
                const next = await api<Listing>(
                    listPath(data.folder_id, data.query, data.trash),
                    undefined,
                    undefined,
                    abort.signal,
                );
                if (stopped) return;
                setData(next);
                if (
                    next.documents.some(
                        (d) =>
                            d.upload &&
                            ['quarantined', 'processing'].includes(
                                d.upload.status,
                            ),
                    )
                )
                    timer = setTimeout(() => void poll(), 5000);
            } catch (e) {
                if (stopped) return;
                if (
                    e instanceof ApiError &&
                    [401, 403, 404, 419].includes(e.status)
                ) {
                    setError(
                        translateUi(
                            documentError(e, false),
                            documentError(e, true),
                        ),
                    );
                    return;
                }
                setError(
                    t(
                        'File preparation status could not be loaded. Reopen Documents to check saved progress. No file will be resent.',
                        'Não foi possível carregar a preparação. Reabra Documentos para conferir o progresso salvo. Nenhum arquivo será reenviado.',
                    ),
                );
            }
        };
        timer = setTimeout(() => void poll(), 3000);
        return () => {
            stopped = true;
            abort.abort();
            clearTimeout(timer);
        };
    }, [
        data.folder_id,
        data.query,
        data.trash,
        data.documents.some(
            (d) =>
                d.upload &&
                ['quarantined', 'processing'].includes(d.upload.status),
        ),
        root,
        pt,
    ]);
    const open = (a: Action) => {
        setAction(a);
        setTitle(
            a.doc?.title ??
                a.folder?.name ??
                (a.kind === 'new'
                    ? t('Untitled document', 'Documento sem título')
                    : ''),
        );
        setFolder(
            a.folder
                ? a.folder.parent_id
                : (a.doc?.folder_id ?? data.folder_id),
        );
        pendingKey.current = crypto.randomUUID();
    };
    const activeFolders = data.folders.filter((f) => !f.trashed_at);
    const children = data.folders.filter((f) =>
        data.trash
            ? !!f.trashed_at
            : !f.trashed_at && f.parent_id === data.folder_id,
    );
    const folderNotice = t(
        'Restoring a folder also makes its untrashed contents visible. Restore parent folders first.',
        'Restaurar uma pasta também torna visível seu conteúdo que não está na lixeira. Restaure primeiro as pastas superiores.',
    );
    const status = (s: string) =>
        ({
            ready: t('Text prepared', 'Texto preparado'),
            partial: t(
                'Partially extracted · check coverage',
                'Extração parcial · confira a cobertura',
            ),
            failed: t(
                'Preparation failed · replace with readable text',
                'Falha na preparação · substitua por texto legível',
            ),
            quarantined: t('Preparing…', 'Preparando…'),
            processing: t('Preparing…', 'Preparando…'),
        })[s] ?? t('Saved original', 'Original salvo');
    return (
        <PlatformLayout>
            <Head title={t('Documents', 'Documentos')} />
            <main className="mx-auto w-full max-w-6xl space-y-6 p-4 sm:p-8">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold">
                            {t('Documents', 'Documentos')}
                        </h1>
                        <p className="mt-2 text-sm text-muted-foreground">
                            {project.name} ·{' '}
                            {t(
                                'Private drafts, shared documents and original uploads. Knowledge is published separately.',
                                'Rascunhos privados, documentos compartilhados e originais enviados. Conhecimento é publicado separadamente.',
                            )}
                        </p>
                    </div>
                    <Link
                        className="rounded-lg border px-3 py-2 text-sm"
                        href={root.replace(/\/documents$/, '')}
                    >
                        {t('Back to chat', 'Voltar ao chat')}
                    </Link>
                </header>
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" asChild>
                        <Link
                            href={`${root.replace(/\/documents$/, '')}/transcriptions`}
                        >
                            <AudioLines />
                            {t('Audio transcription', 'Transcrição de áudio')}
                        </Link>
                    </Button>
                    <Button
                        disabled={busy || data.trash}
                        onClick={() => open({ kind: 'new' })}
                    >
                        <FilePlus />
                        {t('New document', 'Novo documento')}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy || data.trash}
                        onClick={() => open({ kind: 'folder' })}
                    >
                        <FolderPlus />
                        {t('New folder', 'Nova pasta')}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy || data.trash}
                        onClick={() => fileInput.current?.click()}
                    >
                        <Upload />
                        {t('Add original file', 'Adicionar original')}
                    </Button>
                    <input
                        ref={fileInput}
                        type="file"
                        accept=".pdf,.doc,.docx,.txt,.md,.jpg,.jpeg,.png,.webp"
                        className="sr-only"
                        aria-label={t(
                            'Choose original file',
                            'Escolher arquivo original',
                        )}
                        disabled={busy}
                        onChange={(e) => {
                            const f = e.target.files?.[0];
                            if (!f) return;
                            if (
                                !/\.(pdf|doc|docx|txt|md|jpg|jpeg|png|webp)$/i.test(
                                    f.name,
                                ) ||
                                f.size > sourceFileLimit(f.name, sourceLimits)
                            ) {
                                setError(
                                    sourceLimitsText(
                                        sourceLimits,
                                        pt,
                                        translateUi,
                                        uiLocale,
                                    ),
                                );
                                e.currentTarget.value = '';
                                return;
                            }
                            const body = new FormData();
                            body.append('file', f);
                            if (data.folder_id)
                                body.append('folder_id', data.folder_id);
                            void perform(async () => {
                                await api(
                                    `${root}/upload`,
                                    body,
                                    crypto.randomUUID(),
                                );
                                await refresh();
                                setNotice(
                                    t(
                                        'Original saved privately. Text preparation runs separately. This does not publish knowledge.',
                                        'Original salvo em armazenamento privado. A preparação de texto é separada. Isto não publica conhecimento.',
                                    ),
                                );
                            }).finally(() => {
                                if (fileInput.current)
                                    fileInput.current.value = '';
                            });
                        }}
                    />
                    <Button
                        variant={data.trash ? 'secondary' : 'ghost'}
                        disabled={busy}
                        onClick={() =>
                            void perform(async () => {
                                await refresh(null, '', !data.trash);
                                setQuery('');
                            })
                        }
                    >
                        {data.trash
                            ? t('Active documents', 'Documentos ativos')
                            : t('Trash', 'Lixeira')}
                    </Button>
                </div>
                <form
                    className="flex gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        void perform(async () => {
                            await refresh(data.folder_id, query, data.trash);
                        });
                    }}
                >
                    <Label className="sr-only" htmlFor="documents-search">
                        {t(
                            'Search titles and document text',
                            'Buscar títulos e texto dos documentos',
                        )}
                    </Label>
                    <Input
                        id="documents-search"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        maxLength={200}
                        placeholder={t(
                            'Search titles and text across this project',
                            'Buscar títulos e texto neste projeto',
                        )}
                    />
                    <Button variant="outline" disabled={busy}>
                        <Search />
                        <span className="sr-only">{t('Search', 'Buscar')}</span>
                    </Button>
                </form>
                {error && (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                )}
                {notice && (
                    <p role="status" className="status-message">
                        {notice}
                    </p>
                )}
                {busy && (
                    <p role="status" className="flex gap-2 text-sm">
                        <Spinner />
                        {t('Saving or loading…', 'Salvando ou carregando…')}
                    </p>
                )}
                <nav
                    aria-label={t(
                        'Document location',
                        'Localização dos documentos',
                    )}
                    className="flex flex-wrap items-center gap-2 text-sm"
                >
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={busy}
                        onClick={() =>
                            void perform(async () => {
                                await refresh(null, '', false);
                                setQuery('');
                            })
                        }
                    >
                        {t('Project root', 'Raiz do projeto')}
                    </Button>
                    {data.folder_id && (
                        <>
                            <span>/</span>
                            <span>
                                {folderPath(data.folders, data.folder_id)}
                            </span>
                            <Button
                                variant="ghost"
                                size="sm"
                                disabled={busy}
                                onClick={() =>
                                    void perform(async () => {
                                        await refresh(
                                            data.folders.find(
                                                (f) => f.id === data.folder_id,
                                            )?.parent_id ?? null,
                                            '',
                                            false,
                                        );
                                        setQuery('');
                                    })
                                }
                            >
                                {t('Up one folder', 'Pasta superior')}
                            </Button>
                        </>
                    )}
                    {data.trash && <span>· {t('Trash', 'Lixeira')}</span>}
                    {data.query && (
                        <span>
                            ·{' '}
                            {t(
                                'Project-wide search',
                                'Busca em todo o projeto',
                            )}
                        </span>
                    )}
                </nav>
                {data.trash && (
                    <p className="text-sm text-muted-foreground">
                        {folderNotice}
                    </p>
                )}
                <ul className="divide-y rounded-xl border">
                    {!data.query &&
                        children.map((f) => (
                            <li
                                key={f.id}
                                className="flex min-w-0 items-center gap-3 p-3"
                            >
                                <FolderIcon className="size-5 shrink-0 text-muted-foreground" />
                                {data.trash ? (
                                    <span className="min-w-0 flex-1 truncate">
                                        {f.name}
                                    </span>
                                ) : (
                                    <button
                                        className="min-w-0 flex-1 truncate text-left underline-offset-4 hover:underline"
                                        disabled={busy}
                                        onClick={() =>
                                            void perform(async () => {
                                                await refresh(f.id, '', false);
                                                setQuery('');
                                            })
                                        }
                                    >
                                        {f.name}
                                    </button>
                                )}
                                {data.trash ? (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            void perform(async () => {
                                                await api(
                                                    `${root}/folders/${f.id}`,
                                                    { trash: false },
                                                );
                                                await refresh();
                                                setNotice(folderNotice);
                                            })
                                        }
                                    >
                                        {t('Restore folder', 'Restaurar pasta')}
                                    </Button>
                                ) : (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`${t('Folder actions', 'Ações da pasta')}: ${f.name}`}
                                            >
                                                <MoreHorizontal />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent>
                                            <DropdownMenuItem
                                                onSelect={() =>
                                                    open({
                                                        kind: 'folder-edit',
                                                        folder: f,
                                                    })
                                                }
                                            >
                                                {t(
                                                    'Rename or move',
                                                    'Renomear ou mover',
                                                )}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                onSelect={() =>
                                                    void perform(async () => {
                                                        await api(
                                                            `${root}/folders/${f.id}`,
                                                            { trash: true },
                                                        );
                                                        await refresh();
                                                        setNotice(
                                                            t(
                                                                'Folder moved to trash. Existing contents were retained.',
                                                                'Pasta movida à lixeira. O conteúdo existente foi preservado.',
                                                            ),
                                                        );
                                                    })
                                                }
                                            >
                                                {t(
                                                    'Move folder to trash',
                                                    'Mover pasta à lixeira',
                                                )}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                )}
                            </li>
                        ))}
                    {data.documents.map((d) => (
                        <li
                            key={d.id}
                            className="flex min-w-0 items-center gap-3 p-3"
                        >
                            <FileText className="size-5 shrink-0 text-muted-foreground" />
                            <div className="min-w-0 flex-1">
                                {data.trash ? (
                                    <p className="truncate">{d.title}</p>
                                ) : (
                                    <Link
                                        className="block truncate font-medium hover:underline"
                                        href={`${root}/${d.id}`}
                                    >
                                        {d.title}
                                    </Link>
                                )}
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {d.kind === 'upload'
                                        ? t(
                                              'Uploaded original · read only',
                                              'Original enviado · somente leitura',
                                          )
                                        : t(
                                              'Editable document',
                                              'Documento editável',
                                          )}{' '}
                                    ·{' '}
                                    {d.visibility === 'private'
                                        ? t('Private draft', 'Rascunho privado')
                                        : t(
                                              'Shared in project',
                                              'Compartilhado no projeto',
                                          )}
                                    {d.revision && ` · v${d.revision.number}`}
                                    {d.upload &&
                                        ` · ${status(d.upload.status)}`}
                                </p>
                            </div>
                            {data.trash ? (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={busy}
                                    onClick={() =>
                                        void perform(async () => {
                                            await api(
                                                `${root}/${d.id}/organize`,
                                                {
                                                    expected_version:
                                                        d.lock_version,
                                                    trash: false,
                                                    folder_id: null,
                                                },
                                            );
                                            await refresh();
                                            setNotice(
                                                t(
                                                    'Document restored to the project root.',
                                                    'Documento restaurado à raiz do projeto.',
                                                ),
                                            );
                                        })
                                    }
                                >
                                    {t('Restore', 'Restaurar')}
                                </Button>
                            ) : (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            disabled={busy}
                                            aria-label={`${t('Document actions', 'Ações do documento')}: ${d.title}`}
                                        >
                                            <MoreHorizontal />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent>
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                open({
                                                    kind: 'organize',
                                                    doc: d,
                                                })
                                            }
                                        >
                                            {t(
                                                'Rename or move',
                                                'Renomear ou mover',
                                            )}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                open({
                                                    kind: 'duplicate',
                                                    doc: d,
                                                })
                                            }
                                        >
                                            {t('Duplicate', 'Duplicar')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                void perform(async () => {
                                                    await api(
                                                        `${root}/${d.id}/organize`,
                                                        {
                                                            expected_version:
                                                                d.lock_version,
                                                            trash: true,
                                                        },
                                                    );
                                                    await refresh();
                                                    setNotice(
                                                        t(
                                                            'Moved to trash. Versions and originals were retained.',
                                                            'Movido à lixeira. Versões e originais foram preservados.',
                                                        ),
                                                    );
                                                })
                                            }
                                        >
                                            {t(
                                                'Move to trash',
                                                'Mover à lixeira',
                                            )}
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </li>
                    ))}
                    {!children.length && !data.documents.length && (
                        <li className="p-8 text-center text-sm text-muted-foreground">
                            {t(
                                'No documents here yet.',
                                'Nenhum documento aqui por enquanto.',
                            )}
                        </li>
                    )}
                </ul>
                <details className="text-xs text-muted-foreground">
                    <summary className="cursor-pointer">
                        {t(
                            'Storage and preparation limits',
                            'Limites de armazenamento e preparação',
                        )}
                    </summary>
                    <p className="mt-2 leading-6">
                        {(data.used_bytes / 1048576).toFixed(2)} /{' '}
                        {data.limits.project_bytes / 1048576}{' '}
                        {translateUi('MiB ·')} {data.limits.documents}{' '}
                        {t(
                            'documents including trash',
                            'documentos incluindo lixeira',
                        )}{' '}
                        · {data.limits.revisions}{' '}
                        {t('versions/document', 'versões/documento')} ·{' '}
                        {data.limits.folders} {t('folders', 'pastas')}.{' '}
                        {t(
                            'Editable UTF-8: 128 KB. Originals stay intact. PDFs/images use bounded extraction and local OCR; no visual interpretation.',
                            'UTF-8 editável: 128 KB. Originais ficam intactos. PDFs/imagens usam extração limitada e OCR local, sem interpretação visual.',
                        )}{' '}
                        {sourceLimitsText(
                            sourceLimits,
                            pt,
                            translateUi,
                            uiLocale,
                        )}
                    </p>
                </details>
                <Dialog
                    open={!!action}
                    onOpenChange={(open) => {
                        if (!open && !busy) setAction(null);
                    }}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {action?.kind === 'new'
                                    ? t('New document', 'Novo documento')
                                    : action?.kind === 'folder'
                                      ? t('New folder', 'Nova pasta')
                                      : action?.kind === 'duplicate'
                                        ? t(
                                              'Duplicate document',
                                              'Duplicar documento',
                                          )
                                        : t(
                                              'Rename or move',
                                              'Renomear ou mover',
                                          )}
                            </DialogTitle>
                            <DialogDescription>
                                {t(
                                    'This project is the destination. Documents are available to authorized project members; knowledge publication is separate.',
                                    'Este projeto é o destino. Os documentos ficam disponíveis aos membros autorizados do projeto; publicar conhecimento é uma ação separada.',
                                )}
                            </DialogDescription>
                        </DialogHeader>
                        <form
                            className="space-y-4"
                            onSubmit={(e) => {
                                e.preventDefault();
                                void perform(async () => {
                                    if (!action) return;
                                    if (action.kind === 'new') {
                                        const doc = await api<DocumentView>(
                                            root,
                                            {
                                                title,
                                                content: '',
                                                folder_id: folder,
                                            },
                                            pendingKey.current,
                                        );
                                        window.location.assign(
                                            `${root}/${doc.id}`,
                                        );
                                        return;
                                    }
                                    if (
                                        action.kind === 'folder' ||
                                        action.kind === 'folder-edit'
                                    )
                                        await api(
                                            `${root}/folders${action.folder ? `/${action.folder.id}` : ''}`,
                                            { name: title, parent_id: folder },
                                        );
                                    else if (action.doc)
                                        await api(
                                            `${root}/${action.doc.id}/${action.kind === 'duplicate' ? 'duplicate' : 'organize'}`,
                                            {
                                                title,
                                                folder_id: folder,
                                                ...(action.kind === 'organize'
                                                    ? {
                                                          expected_version:
                                                              action.doc
                                                                  .lock_version,
                                                      }
                                                    : {}),
                                            },
                                            action.kind === 'duplicate'
                                                ? pendingKey.current
                                                : undefined,
                                        );
                                    setAction(null);
                                    await refresh();
                                    setNotice(t('Saved.', 'Salvo.'));
                                });
                            }}
                        >
                            <div className="field-stack">
                                <Label htmlFor="library-item-title">
                                    {t('Name', 'Nome')}
                                </Label>
                                <Input
                                    id="library-item-title"
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    required
                                    maxLength={160}
                                />
                            </div>
                            <div className="field-stack">
                                <Label htmlFor="library-item-folder">
                                    {t('Folder (optional)', 'Pasta (opcional)')}
                                </Label>
                                <FolderSelect
                                    id="library-item-folder"
                                    folders={activeFolders.filter(
                                        (f) => f.id !== action?.folder?.id,
                                    )}
                                    value={folder}
                                    onChange={setFolder}
                                    pt={pt}
                                />
                            </div>
                            {error && (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {error}
                                </p>
                            )}
                            <Button disabled={busy}>
                                {busy && <Spinner />}
                                {t('Save', 'Salvar')}
                            </Button>
                        </form>
                    </DialogContent>
                </Dialog>
            </main>
        </PlatformLayout>
    );
}
