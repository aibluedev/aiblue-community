import { useT } from '@/platform/i18n';
import { useEffect, useRef, useState } from 'react';
import { FilePenLine, FileText, MoreHorizontal } from 'lucide-react';
import { api, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
} from '@/components/ui/dropdown-menu';
import CopyMessage from '@/ai/copy-message';
import { documentTitle } from './presentation';
import ResponsePreview from './response-preview';
import { documentError } from './errors';
import {
    documentsPath,
    type Project,
    type Folder,
    type DocumentView,
} from './types';

export default function ResponseActions({
    workspace,
    project,
    conversation,
    message,
    pt,
    onCanvas,
    restricted = false,
    documentIntent,
    autoOpen = false,
    onReuseQuestion,
}: {
    workspace: Workspace;
    project: Project;
    conversation: string;
    message: { id: string; content: string };
    folders: Folder[];
    pt: boolean;
    onCanvas: (d: DocumentView) => void;
    restricted?: boolean;
    autoOpen?: boolean;
    onReuseQuestion?: () => void;
    documentIntent?: { title: string; source: string } | null;
}) {
    const translateUi = useT();
    const t = translateUi;
    const canvasLabel = t('Open in Canvas', 'Abrir no Canvas');
    const title = documentIntent
        ? documentTitle(message.content, documentIntent.title)
        : undefined;
    const [busy, setBusy] = useState(false),
        [status, setStatus] = useState(''),
        [error, setError] = useState('');
    const guard = useRef(false),
        selected = useRef('');
    const perform = async (fn: () => Promise<void>) => {
        if (guard.current) return;
        guard.current = true;
        setBusy(true);
        setError('');
        setStatus('');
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
    const open = async (selection = '', save = false) => {
        const hash = Array.from(
            new Uint8Array(
                await crypto.subtle.digest(
                    'SHA-256',
                    new TextEncoder().encode(selection),
                ),
            ),
        )
            .map((v) => v.toString(16).padStart(2, '0'))
            .join('');
        const doc = await api<DocumentView>(
            `${documentsPath(workspace, project)}/from-response`,
            {
                conversation_id: conversation,
                message_id: message.id,
                draft: true,
                ...(documentIntent ? { title } : {}),
                ...(selection ? { selection } : {}),
            },
            `canvas-${message.id}-${hash.slice(0, 24)}`,
        );
        if (save && doc.working_copy) {
            const result = await api<{ lock_version: number }>(
                `${documentsPath(workspace, project)}/${doc.id}/organize`,
                { expected_version: doc.lock_version, save_to_documents: true },
            );
            doc.working_copy = false;
            doc.lock_version = result.lock_version;
        }
        onCanvas(doc);
    };
    const openedAutomatically = useRef(false);
    useEffect(() => {
        if (autoOpen && !restricted && !openedAutomatically.current) {
            openedAutomatically.current = true;
            void perform(() => open());
        }
    }, [autoOpen, restricted]);
    const captureSelection = () => {
        const selection = window.getSelection(),
            article = document.getElementById(`response-${message.id}`);
        selected.current =
            selection &&
            article?.contains(selection.anchorNode) &&
            article.contains(selection.focusNode)
                ? selection.toString()
                : '';
    };
    return (
        <div className="mt-2 space-y-2">
            {documentIntent && !restricted && (
                <section
                    aria-label={t('Requested document', 'Documento solicitado')}
                    className="bg-surface max-w-xl rounded-xl border p-4"
                >
                    <div className="mb-2 flex items-center gap-2">
                        <FileText className="size-4 shrink-0 text-muted-foreground" />
                        <h3 className="truncate text-sm font-medium">
                            {title}
                        </h3>
                    </div>
                    <ResponsePreview content={message.content} />
                    <p className="mt-2 text-xs text-muted-foreground">
                        {t(
                            'Canvas working copy. Save to Documents explicitly; it stays private until you share.',
                            'Rascunho Canvas. Salve em Documentos explicitamente; fica privado até você compartilhar.',
                        )}
                    </p>
                </section>
            )}
            <div
                className="flex items-center gap-1"
                aria-label={t('Response actions', 'Ações da resposta')}
            >
                <CopyMessage
                    content={message.content}
                    pt={pt}
                    loadContent={
                        restricted || !message.content.includes('aiblue-rich')
                            ? undefined
                            : async () => {
                                  const query = new URLSearchParams({
                                      conversation_id: conversation,
                                      message_id: message.id,
                                  });
                                  return (
                                      await api<{ content: string }>(
                                          `${documentsPath(workspace, project)}/response-projection?${query}`,
                                      )
                                  ).content;
                              }
                    }
                />
                <Tooltip>
                    <TooltipTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-8 shrink-0 text-muted-foreground"
                            disabled={busy || restricted}
                            aria-label={canvasLabel}
                            onClick={() => void perform(() => open())}
                        >
                            <FilePenLine
                                aria-hidden="true"
                                className="size-4"
                            />
                        </Button>
                    </TooltipTrigger>
                    <TooltipContent>{canvasLabel}</TooltipContent>
                </Tooltip>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-8 text-muted-foreground"
                            disabled={busy}
                            aria-label={t(
                                'More response actions',
                                'Mais ações da resposta',
                            )}
                            title={t(
                                'More response actions',
                                'Mais ações da resposta',
                            )}
                            onFocus={captureSelection}
                            onPointerDown={captureSelection}
                        >
                            <MoreHorizontal className="size-4" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent>
                        {onReuseQuestion && (
                            <DropdownMenuItem onSelect={onReuseQuestion}>
                                {t(
                                    'Reuse question in composer',
                                    'Reutilizar pergunta no compositor',
                                )}
                            </DropdownMenuItem>
                        )}
                        <DropdownMenuItem
                            disabled={restricted}
                            onSelect={() => void perform(() => open('', true))}
                        >
                            {t('Save as document', 'Salvar como documento')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => {
                                document
                                    .getElementById(`response-${message.id}`)
                                    ?.scrollIntoView({ block: 'center' });
                                setStatus(
                                    t(
                                        'Use the run details below this response to inspect sources and coverage.',
                                        'Use os detalhes desta resposta para conferir fontes e cobertura.',
                                    ),
                                );
                            }}
                        >
                            {t(
                                'Inspect sources and coverage',
                                'Conferir fontes e cobertura',
                            )}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            disabled={restricted}
                            onSelect={() =>
                                void perform(() => open(selected.current))
                            }
                        >
                            {selected.current
                                ? t(
                                      'Convert selected text to document',
                                      'Converter seleção em documento',
                                  )
                                : t(
                                      'Convert to document',
                                      'Converter em documento',
                                  )}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            {status && (
                <p role="status" className="text-xs text-muted-foreground">
                    {status}
                </p>
            )}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
