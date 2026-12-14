import { useT } from '@/platform/i18n';
import { Link, router, usePage } from '@inertiajs/react';
import {
    MoreHorizontal,
    Pin,
    Trash2,
    Search,
    X,
    ChevronRight,
} from 'lucide-react';
import { useContext, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ConversationSearchTarget } from './conversation-search-context';
import { api, base, humanError, type Workspace } from './api';
import { useConversationPage } from './use-conversation-page';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleTrigger,
    CollapsibleContent,
} from '@/components/ui/collapsible';
import {
    historyIsOpen,
    historyPreferenceKey,
    recentConversations,
} from './history-presentation';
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
import {
    SidebarMenu,
    SidebarMenuItem,
    SidebarMenuButton,
} from '@/components/ui/sidebar';
export type ConversationItem = {
    id: string;
    title: string;
    project_id?: string;
    project_name?: string;
    pinned?: boolean;
    trashed_at?: string | null;
};
export default function ConversationList({
    workspace,
    project,
    projectName,
    refreshToken,
    path,
    onNavigate,
    compact = false,
    activeConversation,
    initialQuery = '',
}: {
    workspace: Workspace;
    project?: string;
    projectName?: string;
    refreshToken?: string;
    pt: boolean;
    path: string;
    onNavigate: () => void;
    compact?: boolean;
    activeConversation?: ConversationItem;
    initialQuery?: string;
}) {
    const translateUi = useT();
    const t = translateUi,
        root = base(workspace);
    const [action, setAction] = useState<{
            kind: 'rename' | 'trash';
            conversation: ConversationItem;
        } | null>(null),
        [title, setTitle] = useState(''),
        [busy, setBusy] = useState(false),
        [error, setError] = useState(''),
        [notice, setNotice] = useState(''),
        [trash, setTrash] = useState(false);
    const collection = useConversationPage(
        workspace,
        project,
        false,
        true,
        refreshToken,
        initialQuery,
    );
    const trashCollection = useConversationPage(
        workspace,
        project,
        true,
        trash,
    );
    const actor = usePage().props.auth.user.id;
    const preferenceKey = historyPreferenceKey(
        actor,
        workspace.tenant_id,
        workspace.id,
        project ?? 'all',
    );
    const [expanded, setExpanded] = useState(() => {
        try {
            return localStorage.getItem(preferenceKey) === 'true';
        } catch {
            return false;
        }
    });
    const searching = collection.draft.trim() !== '';
    const active =
        collection.items.find((item) => path.endsWith(`/chat/${item.id}`)) ??
        activeConversation;
    const items =
        compact && !searching
            ? recentConversations(collection.items, active)
            : collection.items;
    const expandedHistory = historyIsOpen(expanded, collection.draft);
    const changeExpanded = (next: boolean) => {
        if (searching) return;
        setExpanded(next);
        try {
            localStorage.setItem(preferenceKey, String(next));
        } catch {
            /* Preference storage is optional. */
        }
    };
    const mounted = useRef(true);
    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);
    const guard = useRef(false);
    const menuTrigger = useRef<HTMLButtonElement | null>(null);
    const perform = async (fn: () => Promise<void>) => {
        if (guard.current) return;
        guard.current = true;
        setBusy(true);
        setError('');
        try {
            await fn();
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
            guard.current = false;
            setBusy(false);
        }
    };
    const manage = (c: ConversationItem, data: Record<string, unknown>) =>
        api(`${root}/conversations/${c.id}/manage`, data);
    const refresh = () => {
        if (mounted.current) {
            collection.refresh();
            trashCollection.refresh();
        }
    };
    const searchTarget = useContext(ConversationSearchTarget);
    const searchField = (data: typeof collection) => (
        <form
            className="relative"
            role="search"
            onSubmit={(e) => {
                e.preventDefault();
                data.search();
            }}
        >
            <Search
                aria-hidden="true"
                className="pointer-events-none absolute top-2 left-2.5 size-4 text-muted-foreground"
            />
            <Input
                aria-label={
                    project
                        ? t('Search this project', 'Pesquisar neste projeto')
                        : t(
                              'Search all chats',
                              'Pesquisar em todas as conversas',
                          )
                }
                placeholder={
                    project
                        ? t('Search this project', 'Pesquisar neste projeto')
                        : t(
                              'Search all chats',
                              'Pesquisar em todas as conversas',
                          )
                }
                value={data.draft}
                maxLength={120}
                className="h-8 pr-8 pl-8 text-xs"
                onChange={(e) => data.setDraft(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Escape' && data.draft) {
                        e.preventDefault();
                        e.stopPropagation();
                        data.clear();
                    }
                }}
            />
            {data.draft && (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="absolute top-0 right-0 size-8"
                    aria-label={t('Clear search', 'Limpar pesquisa')}
                    onClick={data.clear}
                >
                    <X className="size-3" />
                </Button>
            )}
        </form>
    );
    const controls = (data: typeof collection) => (
        <div className="space-y-2 px-2">
            {data === trashCollection && searchField(data)}
            <p role="status" className="text-xs text-muted-foreground">
                {data.loading
                    ? t('Loading conversations…', 'Carregando conversas…')
                    : `${data.total} ${t('conversations', 'conversas')} · ${data.pinned} ${t('pinned', 'fixadas')}`}
            </p>
            {data.error && (
                <p role="alert" className="text-xs text-destructive">
                    {translateUi(
                        humanError(data.error, false),
                        humanError(data.error, true),
                    )}{' '}
                    <Button variant="link" size="sm" onClick={data.refresh}>
                        {t('Try again', 'Tentar novamente')}
                    </Button>
                </p>
            )}
            {data.lastPage > 1 && (!compact || data === trashCollection) && (
                <div className="flex items-center justify-between gap-1">
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={data.loading || data.page <= 1}
                        onClick={data.previous}
                    >
                        {t('Previous', 'Anterior')}
                    </Button>
                    <span className="text-xs">
                        {data.page} / {data.lastPage}
                    </span>
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={data.loading || data.page >= data.lastPage}
                        onClick={data.next}
                    >
                        {t('Next', 'Próxima')}
                    </Button>
                </div>
            )}
        </div>
    );
    const groups = [
        { label: t('Pinned', 'Fixadas'), list: items.filter((c) => c.pinned) },
        {
            label: t('Conversations', 'Conversas'),
            list: items.filter((c) => !c.pinned),
        },
    ];
    return (
        <div className="space-y-4 group-data-[collapsible=icon]:hidden">
            {searchTarget &&
                createPortal(searchField(collection), searchTarget)}
            <Collapsible
                open={!compact || expandedHistory}
                onOpenChange={changeExpanded}
            >
                {compact ? (
                    <>
                        <CollapsibleTrigger asChild>
                            <button
                                type="button"
                                disabled={searching}
                                className="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-100"
                                title={projectName}
                            >
                                <ChevronRight
                                    aria-hidden="true"
                                    className={`size-4 shrink-0 transition-transform ${expandedHistory ? 'rotate-90' : ''}`}
                                />
                                <span className="min-w-0 flex-1 truncate">
                                    <span className="block text-xs font-normal text-muted-foreground">
                                        {t(
                                            'Conversations in this project',
                                            'Conversas neste projeto',
                                        )}
                                    </span>
                                    <span className="block truncate">
                                        {projectName}
                                    </span>
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {collection.loading
                                        ? '…'
                                        : collection.total}
                                </span>
                            </button>
                        </CollapsibleTrigger>
                        {searching && (
                            <p
                                role="status"
                                className="px-3 text-xs text-muted-foreground"
                            >
                                {t(
                                    'Search results are expanded',
                                    'Resultados da pesquisa expandidos',
                                )}
                            </p>
                        )}
                        {!expandedHistory && active && (
                            <p
                                className="truncate px-3 text-xs text-muted-foreground"
                                title={active.title}
                            >
                                {t('Current', 'Atual')}: {active.title}
                            </p>
                        )}
                    </>
                ) : (
                    <h2
                        className="truncate px-3 text-sm font-medium"
                        title={projectName}
                    >
                        {project
                            ? `${t('Project', 'Projeto')}: ${projectName}`
                            : t('All chats', 'Todas as conversas')}
                    </h2>
                )}
                <CollapsibleContent className="space-y-3">
                    {controls(collection)}
                    {!collection.loading &&
                        !collection.error &&
                        items.length === 0 && (
                            <p className="px-3 text-sm text-muted-foreground">
                                {project
                                    ? t(
                                          collection.draft
                                              ? 'No conversations in this project match this search.'
                                              : 'No started conversations in this project yet.',
                                          collection.draft
                                              ? 'Nenhuma conversa neste projeto corresponde à busca.'
                                              : 'Ainda não há conversas iniciadas neste projeto.',
                                      )
                                    : t(
                                          'No accessible conversations match this search.',
                                          'Nenhuma conversa acessível corresponde à busca.',
                                      )}
                            </p>
                        )}
                    {groups
                        .filter((g) => g.list.length)
                        .map((g) => (
                            <div key={g.label}>
                                <p className="mb-2 px-3 text-xs text-muted-foreground">
                                    {g.label}
                                </p>
                                <SidebarMenu>
                                    {g.list.map((c) => (
                                        <SidebarMenuItem
                                            key={c.id}
                                            className="flex min-w-0 items-center"
                                        >
                                            <SidebarMenuButton
                                                asChild
                                                isActive={path.endsWith(
                                                    `/chat/${c.id}`,
                                                )}
                                                className="min-w-0 flex-1"
                                            >
                                                <Link
                                                    href={`${root}/projects/${c.project_id ?? project}/chat/${c.id}`}
                                                    aria-current={
                                                        path.endsWith(
                                                            `/chat/${c.id}`,
                                                        )
                                                            ? 'page'
                                                            : undefined
                                                    }
                                                    onClick={onNavigate}
                                                >
                                                    {c.pinned && (
                                                        <Pin className="size-3" />
                                                    )}
                                                    <span className="truncate">
                                                        {c.title}
                                                        {!project && (
                                                            <span className="block truncate text-xs text-muted-foreground">
                                                                {c.project_name}
                                                            </span>
                                                        )}
                                                    </span>
                                                </Link>
                                            </SidebarMenuButton>
                                            <DropdownMenu>
                                                <DropdownMenuTrigger asChild>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-9 shrink-0"
                                                        disabled={busy}
                                                        onClick={(e) => {
                                                            menuTrigger.current =
                                                                e.currentTarget;
                                                        }}
                                                        aria-label={`${t('Conversation actions', 'Ações da conversa')}: ${c.title}`}
                                                    >
                                                        <MoreHorizontal />
                                                    </Button>
                                                </DropdownMenuTrigger>
                                                <DropdownMenuContent align="end">
                                                    <DropdownMenuItem
                                                        onSelect={() =>
                                                            void perform(
                                                                async () => {
                                                                    await manage(
                                                                        c,
                                                                        {
                                                                            action: 'pin',
                                                                            pinned: !c.pinned,
                                                                        },
                                                                    );
                                                                    if (
                                                                        !mounted.current
                                                                    )
                                                                        return;
                                                                    setNotice(
                                                                        c.pinned
                                                                            ? t(
                                                                                  'Conversation unpinned.',
                                                                                  'Conversa desafixada.',
                                                                              )
                                                                            : t(
                                                                                  'Conversation pinned.',
                                                                                  'Conversa fixada.',
                                                                              ),
                                                                    );
                                                                    refresh();
                                                                },
                                                            )
                                                        }
                                                    >
                                                        {c.pinned
                                                            ? t(
                                                                  'Unpin',
                                                                  'Desafixar',
                                                              )
                                                            : t('Pin', 'Fixar')}
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem
                                                        onSelect={() => {
                                                            setAction({
                                                                kind: 'rename',
                                                                conversation: c,
                                                            });
                                                            setTitle(c.title);
                                                            setError('');
                                                        }}
                                                    >
                                                        {t(
                                                            'Rename',
                                                            'Renomear',
                                                        )}
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem
                                                        onSelect={() => {
                                                            setAction({
                                                                kind: 'trash',
                                                                conversation: c,
                                                            });
                                                            setError('');
                                                        }}
                                                    >
                                                        {t(
                                                            'Move to trash',
                                                            'Mover à lixeira',
                                                        )}
                                                    </DropdownMenuItem>
                                                </DropdownMenuContent>
                                            </DropdownMenu>
                                        </SidebarMenuItem>
                                    ))}
                                </SidebarMenu>
                            </div>
                        ))}
                    {compact && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="w-full justify-start"
                            asChild
                        >
                            <Link
                                href={`${root}/chats?${new URLSearchParams({ ...(project ? { project_id: project } : {}), ...(collection.draft.trim() ? { q: collection.draft.trim() } : {}) })}`}
                                onClick={onNavigate}
                            >
                                {t('View all', 'Ver todas')}
                            </Link>
                        </Button>
                    )}
                    <Button
                        variant="ghost"
                        size="sm"
                        className="w-full justify-start text-muted-foreground"
                        onClick={() => setTrash(true)}
                    >
                        <Trash2 />
                        {t('Conversation trash', 'Lixeira de conversas')}
                    </Button>
                </CollapsibleContent>
            </Collapsible>
            {notice && (
                <p role="status" className="px-3 text-xs text-muted-foreground">
                    {notice}
                </p>
            )}
            {error && !action && !trash && (
                <p role="alert" className="px-3 text-xs text-destructive">
                    {error}
                </p>
            )}
            <Dialog
                open={!!action}
                onOpenChange={(open) => {
                    if (!open && !busy) setAction(null);
                }}
            >
                <DialogContent
                    onCloseAutoFocus={(e) => {
                        e.preventDefault();
                        if (menuTrigger.current?.isConnected)
                            menuTrigger.current.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {action?.kind === 'rename'
                                ? t('Rename conversation', 'Renomear conversa')
                                : t(
                                      'Move conversation to trash?',
                                      'Mover conversa à lixeira?',
                                  )}
                        </DialogTitle>
                        <DialogDescription>
                            {action?.kind === 'rename'
                                ? t(
                                      'The title changes; messages and saved documents stay intact.',
                                      'O título muda; mensagens e documentos salvos ficam intactos.',
                                  )
                                : t(
                                      'This is recoverable. Existing attachments and execution/usage records are retained. New sends stop and accepted work is interrupted at its next check; uncertain paid outcomes keep their reservation. Projects, independent documents and published knowledge are preserved. Origin links are hidden until restore.',
                                      'Esta ação é recuperável. Anexos e registros de execução/uso são preservados. Novos envios param e o trabalho aceito é interrompido na próxima conferência; resultados pagos incertos mantêm a reserva. Projetos, documentos independentes e conhecimento publicado são preservados. Links de origem ficam ocultos até restaurar.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void perform(async () => {
                                if (!action) return;
                                const c = action.conversation;
                                await manage(
                                    c,
                                    action.kind === 'rename'
                                        ? { action: 'rename', title }
                                        : { action: 'trash', confirmed: true },
                                );
                                if (!mounted.current) return;
                                setAction(null);
                                setNotice(
                                    t(
                                        'Conversation updated.',
                                        'Conversa atualizada.',
                                    ),
                                );
                                if (
                                    action.kind === 'trash' &&
                                    path.endsWith(`/chat/${c.id}`)
                                ) {
                                    onNavigate();
                                    router.visit(
                                        `${root}/projects/${c.project_id ?? project}`,
                                    );
                                } else refresh();
                            });
                        }}
                    >
                        {action?.kind === 'rename' && (
                            <>
                                <Label htmlFor="conversation-name">
                                    {t(
                                        'Conversation title',
                                        'Título da conversa',
                                    )}
                                </Label>
                                <Input
                                    id="conversation-name"
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    maxLength={100}
                                    required
                                />
                            </>
                        )}
                        {error && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {error}
                            </p>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy}
                                onClick={() => setAction(null)}
                            >
                                {t('Cancel', 'Cancelar')}
                            </Button>
                            <Button disabled={busy}>
                                {busy
                                    ? t('Saving…', 'Salvando…')
                                    : action?.kind === 'rename'
                                      ? t('Save title', 'Salvar título')
                                      : t('Move to trash', 'Mover à lixeira')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog
                open={trash}
                onOpenChange={(open) => {
                    if (!open && !busy) setTrash(false);
                }}
            >
                <DialogContent className="max-h-[85dvh] overflow-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {t('Conversation trash', 'Lixeira de conversas')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'Restore your conversations here. Content is retained; interrupted runs are not restarted or resent. There is no permanent-delete control.',
                                'Restaure suas conversas aqui. O conteúdo é preservado; execuções interrompidas não são reiniciadas nem reenviadas. Não há controle de exclusão permanente.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {controls(trashCollection)}
                    {error && (
                        <p role="alert" className="text-sm text-destructive">
                            {error}
                        </p>
                    )}
                    <ul className="space-y-3">
                        {trashCollection.items.map((c) => (
                            <li
                                key={c.id}
                                className="flex min-w-0 items-center gap-3"
                            >
                                <span className="min-w-0 flex-1 truncate">
                                    {c.title}
                                </span>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={busy}
                                    onClick={() =>
                                        void perform(async () => {
                                            await manage(c, {
                                                action: 'restore',
                                            });
                                            if (!mounted.current) return;
                                            setNotice(
                                                t(
                                                    'Conversation restored. No request was resent.',
                                                    'Conversa restaurada. Nenhuma solicitação foi reenviada.',
                                                ),
                                            );
                                            refresh();
                                        })
                                    }
                                >
                                    {t('Restore', 'Restaurar')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                    {!trashCollection.loading &&
                        !trashCollection.error &&
                        !trashCollection.items.length && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'No conversations in trash.',
                                    'Nenhuma conversa na lixeira.',
                                )}
                            </p>
                        )}
                </DialogContent>
            </Dialog>
        </div>
    );
}
