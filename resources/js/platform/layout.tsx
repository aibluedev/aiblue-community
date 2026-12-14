import { Link, router, usePage } from '@inertiajs/react';
import {
    BriefcaseBusiness,
    ChevronDown,
    Cable,
    CreditCard,
    KeyRound,
    FileText,
    Folder,
    Palette,
    LayoutGrid,
    LogOut,
    MessageSquare,
    PanelLeft,
    Puzzle,
    Settings,
    ShieldCheck,
    Scale,
    BadgeCheck,
    SlidersHorizontal,
    LibraryBig,
    Users,
    UsersRound,
    Building2,
    X,
    Plus,
    Handshake,
    Languages as LanguagesIcon,
} from 'lucide-react';
import { useEffect, useState, type CSSProperties, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
    DropdownMenuSub,
    DropdownMenuSubTrigger,
    DropdownMenuSubContent,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
} from '@/components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarInset,
    SidebarMenu,
    SidebarMenuAction,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarProvider,
    useSidebar,
} from '@/components/ui/sidebar';
import { useT, useLocales, type LocaleCatalog } from '@/platform/i18n';
import { useWords } from '@/platform/words';
import { ConversationSearchTarget } from '@/ai/conversation-search-context';
import {
    connectorHref,
    choosingConnectorProject,
} from '@/connectors/navigation';
import ConversationList from '@/ai/conversation-list';
import { base, type Workspace } from '@/ai/api';
export { useWords } from '@/platform/words';

function BrandContents({ compact = false }: { compact?: boolean }) {
    const brand = usePage().props.branding;
    return (
        <>
            {brand?.logo_url ? (
                <img
                    src={brand.logo_url}
                    alt=""
                    className="size-8 shrink-0 rounded-lg object-contain"
                />
            ) : (
                <span className="flex size-8 shrink-0 items-center justify-center rounded-lg border border-brand/15 bg-brand-subtle text-brand">
                    <MessageSquare className="size-4" aria-hidden="true" />
                </span>
            )}
            <span
                className={
                    compact
                        ? 'truncate text-sm font-semibold group-data-[collapsible=icon]:hidden'
                        : ''
                }
            >
                {brand?.name || 'aiBlue Platform'}
            </span>
        </>
    );
}

export function Brand() {
    const brand = usePage().props.branding;
    return (
        <Link
            href="/chat"
            aria-label={brand?.name || 'aiBlue Platform'}
            className="inline-flex items-center gap-2.5 rounded-md text-base font-semibold tracking-tight"
        >
            <BrandContents />
        </Link>
    );
}

function localeQuery() {
    const current = new URLSearchParams(window.location.search);
    if (
        window.location.pathname === '/operator/languages' &&
        current.has('locale') &&
        !current.has('catalog_locale')
    )
        current.set('catalog_locale', current.get('locale') ?? '');
    return Object.fromEntries(
        [
            'draft',
            'project_id',
            'q',
            'operation',
            'recording',
            'catalog_locale',
            'kind',
            'document_locale',
            'page',
            'entry',
        ].flatMap((key) => {
            const value = current.get(key);
            return value ? [[key, value]] : [];
        }),
    );
}

function LocaleSelect() {
    const translateUi = useT();
    const { locale } = usePage().props;
    const languages = useLocales();
    const [changing, setChanging] = useState(false);
    return (
        <>
            <label htmlFor="locale" className="sr-only">
                {translateUi('Language', 'Idioma')}
            </label>
            <select
                id="locale"
                className="locale-select"
                value={String(locale)}
                disabled={changing}
                aria-busy={changing}
                onChange={(e) => {
                    setChanging(true);
                    router.post(
                        '/locale',
                        {
                            locale: e.target.value,
                            return_to: window.location.pathname,
                            ...localeQuery(),
                        },
                        {
                            preserveScroll: true,
                            onFinish: () => setChanging(false),
                        },
                    );
                }}
            >
                {languages.map((l) => (
                    <option key={l.locale} value={l.locale}>
                        {l.native_name}
                    </option>
                ))}
            </select>
        </>
    );
}

function NavigationToggle() {
    const { toggleSidebar, isMobile, openMobile, open } = useSidebar();
    const t = useT();
    return (
        <Button
            variant="ghost"
            size="icon"
            className="size-10 text-muted-foreground"
            onClick={toggleSidebar}
            aria-label={t(
                isMobile
                    ? openMobile
                        ? 'Close navigation'
                        : 'Open navigation'
                    : open
                      ? 'Collapse sidebar'
                      : 'Expand sidebar',
            )}
            data-sidebar="trigger"
            aria-expanded={isMobile ? openMobile : open}
            aria-controls={isMobile ? undefined : 'platform-navigation'}
        >
            {isMobile && openMobile ? <X /> : <PanelLeft />}
        </Button>
    );
}

function NewProjectChat({
    workspace,
    project,
    onNavigate,
}: {
    workspace: Workspace;
    project: string;
    pt: boolean;
    onNavigate: () => void;
}) {
    const translateUi = useT();
    const label = translateUi(
        'New conversation in this project',
        'Nova conversa neste projeto',
    );
    return (
        <SidebarMenuItem>
            <SidebarMenuButton
                tooltip={label}
                onClick={() => {
                    onNavigate();
                    // A blank UI draft has no server record. Storage is allocated only on send/attach.
                    router.visit(
                        `${base(workspace)}/projects/${project}?draft=${crypto.randomUUID()}`,
                    );
                }}
            >
                <Plus />
                <span>{label}</span>
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}

function WorkspaceNavigation({
    searchTarget,
}: {
    searchTarget: (node: HTMLDivElement | null) => void;
}) {
    const translateUi = useT();
    const t = useWords();
    const tr = useT();
    const languages = useLocales();
    const initials = useInitials();
    const page = usePage<{
        auth: {
            user: {
                name: string;
                email: string;
                is_operator: boolean;
                avatar?: string | null;
            };
        };
        workspace?: { id: string; tenant_id: string };
        activeWorkspace?: { id: string; tenant_id: string };
        project?: { id: string; name: string };
        canAdminister?: boolean;
        administrationWorkspaceName?: string;
        canManageUsers?: boolean;
        tenantExtensionAccess?: string | null;
        extensionNavigation?: {
            id: string;
            label: string;
            href: string;
            icon: string;
            children: { label: string; href: string }[];
        }[];
        installationExtensions?: string | null;
        overview?: unknown;
        coreApiOperations?: string | null;
        skillsNavigation?: string | null;
        counselNavigation?: string | null;
        commerceNavigation?: {
            plans: string | null;
        };
        conversations?: unknown[];
        activeConversation?: {
            id: string;
            title: string;
            project_id: string;
            pinned: boolean;
        } | null;
    }>();
    const { setOpenMobile, isMobile } = useSidebar();
    const extensionsHref =
        page.props.installationExtensions || page.props.tenantExtensionAccess;
    const path = page.url.split('?')[0];
    const personalAnalytics =
        path === '/dashboard' && Boolean(page.props.overview);
    const workspace = page.props.workspace ?? page.props.activeWorkspace;
    const links = [
        {
            label: 'Chat',
            href: workspace
                ? `${base(workspace)}/${page.props.project ? `projects/${page.props.project.id}` : 'chat'}`
                : '/chat',
            icon: MessageSquare,
            active: page.component === 'ai/project',
        },
        ...(page.props.auth.user.is_operator
            ? [
                  {
                      label: tr('Overview', 'Visão geral'),
                      href: '/operator/overview',
                      icon: LayoutGrid,
                      active: path === '/operator/overview',
                  },
                  {
                      label: tr('Workspaces', 'Workspaces'),
                      href: '/operator/workspaces',
                      icon: Building2,
                      active: path.startsWith('/operator/workspaces'),
                  },
                  {
                      label: tr(
                          'Languages and Translations',
                          'Idiomas e traduções',
                      ),
                      href: '/operator/languages',
                      icon: LanguagesIcon,
                      active: path.startsWith('/operator/languages'),
                  },
                  {
                      label: tr('Legal and privacy', 'Jurídico e privacidade'),
                      href: '/operator/legal',
                      icon: Scale,
                      active: path.startsWith('/operator/legal'),
                  },
                  {
                      label: t.administration,
                      href: '/operator',
                      icon: ShieldCheck,
                      active:
                          path === '/operator' ||
                          page.component === 'platform/billing-payments',
                  },
              ]
            : []),
        ...(page.props.auth.user.is_operator
            ? [
                  {
                      label: tr('Installation users'),
                      href: '/operator/users',
                      icon: Users,
                      active: path.startsWith('/operator/users'),
                  },
              ]
            : []),
        ...(page.props.auth.user.is_operator
            ? [
                  {
                      label: tr('Installation affiliate program'),
                      href: '/operator/affiliates',
                      icon: Handshake,
                      active: path.startsWith('/operator/affiliates'),
                  },
              ]
            : []),
    ];
    return (
        <Sidebar
            collapsible="icon"
            id="platform-navigation"
            aria-label={tr('Main navigation')}
        >
            <SidebarHeader className="gap-3 px-3 pt-4 pb-1 group-data-[collapsible=icon]:px-2">
                <Link
                    href="/chat"
                    aria-label={page.props.branding?.name || 'aiBlue Platform'}
                    className="flex items-center gap-2.5 rounded-lg p-1"
                >
                    <BrandContents compact />
                </Link>
                <div className="absolute top-3 right-3 md:hidden">
                    <NavigationToggle />
                </div>
                <div
                    ref={searchTarget}
                    className="group-data-[collapsible=icon]:hidden"
                />
            </SidebarHeader>
            <SidebarContent
                className="gap-4 px-2 py-3"
                tabIndex={0}
                aria-label={tr('Main navigation')}
            >
                <p className="px-3 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden">
                    {translateUi('Main', 'Principal')}
                </p>
                <SidebarMenu>
                    {page.props.extensionNavigation?.map((entry) => {
                        const Icon =
                            entry.icon === 'briefcase'
                                ? BriefcaseBusiness
                                : Puzzle;
                        return (
                            <SidebarMenuItem key={entry.id}>
                                <SidebarMenuButton
                                    asChild
                                    tooltip={entry.label}
                                    className={
                                        entry.children.length
                                            ? 'min-h-11 pr-10'
                                            : 'min-h-11'
                                    }
                                >
                                    <a
                                        href={entry.href}
                                        onClick={() => setOpenMobile(false)}
                                    >
                                        <Icon aria-hidden="true" />
                                        <span>{entry.label}</span>
                                    </a>
                                </SidebarMenuButton>
                                {!!entry.children.length && (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <SidebarMenuAction
                                                aria-label={
                                                    translateUi(
                                                        'More destinations',
                                                        'Mais destinos',
                                                    ) +
                                                    ' · ' +
                                                    entry.label
                                                }
                                            >
                                                <ChevronDown aria-hidden="true" />
                                            </SidebarMenuAction>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            side="right"
                                            align="start"
                                        >
                                            {entry.children.map((child) => (
                                                <DropdownMenuItem
                                                    key={child.href}
                                                    asChild
                                                >
                                                    <a
                                                        href={child.href}
                                                        onClick={() =>
                                                            setOpenMobile(false)
                                                        }
                                                    >
                                                        {child.label}
                                                    </a>
                                                </DropdownMenuItem>
                                            ))}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                )}
                            </SidebarMenuItem>
                        );
                    })}
                    {links.slice(0, 1).map((item) => (
                        <SidebarMenuItem key={item.href}>
                            <SidebarMenuButton
                                asChild
                                isActive={item.active}
                                tooltip={item.label}
                                className="h-auto min-h-11 rounded-lg px-3"
                            >
                                <Link
                                    href={item.href}
                                    aria-current={
                                        item.active ? 'page' : undefined
                                    }
                                    onClick={() => setOpenMobile(false)}
                                >
                                    <item.icon />
                                    <span>{item.label}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    ))}
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            isActive={personalAnalytics}
                            tooltip={tr('Analytics', 'Análises')}
                            className="h-auto min-h-11 rounded-lg px-3"
                        >
                            <Link
                                href="/dashboard"
                                aria-current={
                                    personalAnalytics ? 'page' : undefined
                                }
                                onClick={() => setOpenMobile(false)}
                            >
                                <LayoutGrid />
                                <span>{tr('Analytics', 'Análises')}</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    {workspace && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                asChild
                                isActive={
                                    path.includes('/projects') &&
                                    page.component !== 'ai/project' &&
                                    !page.component.startsWith('documents/') &&
                                    !page.component.startsWith('connectors/') &&
                                    !choosingConnectorProject(page.url)
                                }
                                tooltip={tr('Projects')}
                                className="h-auto min-h-11 rounded-lg px-3"
                            >
                                <Link
                                    href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/projects`}
                                    onClick={() => setOpenMobile(false)}
                                >
                                    <Folder />
                                    <span>{tr('Projects')}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            isActive={page.component.startsWith('documents/')}
                            tooltip={translateUi('Documents', 'Documentos')}
                            className="h-auto min-h-11 rounded-lg px-3"
                        >
                            <Link
                                href={
                                    workspace
                                        ? `/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/${page.props.project ? `projects/${page.props.project.id}/` : ''}documents`
                                        : '/documents'
                                }
                                onClick={() => setOpenMobile(false)}
                            >
                                <FileText />
                                <span>
                                    {translateUi('Documents', 'Documentos')}
                                </span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            isActive={
                                page.component.startsWith('connectors/') ||
                                choosingConnectorProject(page.url)
                            }
                            tooltip={tr('connectors.title')}
                            className="h-auto min-h-11 rounded-lg px-3"
                        >
                            <Link
                                href={connectorHref(
                                    workspace,
                                    page.props.project,
                                )}
                                onClick={() => setOpenMobile(false)}
                            >
                                <Cable aria-hidden="true" />
                                <span>{tr('connectors.title')}</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    {page.props.counselNavigation && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                asChild
                                isActive={
                                    page.component === 'extensions/counsel'
                                }
                                tooltip="AI Counsel"
                                className="h-auto min-h-11 rounded-lg px-3"
                            >
                                <Link
                                    href={
                                        workspace
                                            ? `${base(workspace)}${page.props.project?.id ? `/projects/${page.props.project.id}` : ''}/ai-counsel`
                                            : page.props.counselNavigation
                                    }
                                    aria-current={
                                        page.component === 'extensions/counsel'
                                            ? 'page'
                                            : undefined
                                    }
                                    onClick={() => setOpenMobile(false)}
                                >
                                    <Scale aria-hidden="true" />
                                    <span>AI Counsel</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                    {extensionsHref && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                asChild
                                isActive={page.component.startsWith(
                                    'extensions/',
                                )}
                                tooltip={tr('extensions.title')}
                                className="h-auto min-h-11 rounded-lg px-3"
                            >
                                <Link
                                    href={extensionsHref}
                                    aria-current={
                                        page.component.startsWith('extensions/')
                                            ? 'page'
                                            : undefined
                                    }
                                    onClick={() => setOpenMobile(false)}
                                >
                                    <Puzzle aria-hidden="true" />
                                    <span>{tr('extensions.title')}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                    {page.props.coreApiOperations && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                asChild
                                tooltip={tr('Core API')}
                                className="h-auto min-h-11 rounded-lg px-3"
                            >
                                <a
                                    href={page.props.coreApiOperations}
                                    onClick={() => setOpenMobile(false)}
                                >
                                    <KeyRound aria-hidden="true" />
                                    <span>{tr('Core API')}</span>
                                </a>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                </SidebarMenu>
                {page.props.skillsNavigation && (
                    <div className="space-y-1">
                        <p className="px-3 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden">
                            {translateUi('Personalization', 'Personalização')}
                        </p>
                        <SidebarMenu>
                            <SidebarMenuItem>
                                <SidebarMenuButton
                                    asChild
                                    tooltip="Skills"
                                    isActive={
                                        page.component === 'skills/personal'
                                    }
                                    className="h-auto min-h-11 rounded-lg px-3"
                                >
                                    <Link
                                        href={
                                            workspace
                                                ? base(workspace) + '/skills'
                                                : page.props.skillsNavigation
                                        }
                                        aria-current={
                                            page.component === 'skills/personal'
                                                ? 'page'
                                                : undefined
                                        }
                                        onClick={() => setOpenMobile(false)}
                                    >
                                        <MessageSquare />
                                        <span>Skills</span>
                                    </Link>
                                </SidebarMenuButton>
                            </SidebarMenuItem>
                        </SidebarMenu>
                    </div>
                )}
                {workspace && (
                    <>
                        <SidebarMenu>
                            {page.props.project ? (
                                <NewProjectChat
                                    key={`${workspace.id}:${page.props.project.id}`}
                                    workspace={workspace}
                                    project={page.props.project.id}
                                    pt={page.props.locale === 'pt_BR'}
                                    onNavigate={() => setOpenMobile(false)}
                                />
                            ) : (
                                <SidebarMenuItem>
                                    <SidebarMenuButton
                                        asChild
                                        tooltip={translateUi(
                                            'New chat',
                                            'Nova conversa',
                                        )}
                                    >
                                        <Link
                                            href={`${base(workspace)}/chat`}
                                            onClick={() => setOpenMobile(false)}
                                        >
                                            <Plus />
                                            <span>
                                                {translateUi(
                                                    'New chat',
                                                    'Nova conversa',
                                                )}
                                            </span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            )}
                            <SidebarMenuItem>
                                <SidebarMenuButton
                                    asChild
                                    isActive={
                                        page.component === 'ai/conversations'
                                    }
                                    tooltip={translateUi(
                                        'All chats',
                                        'Todas as conversas',
                                    )}
                                >
                                    <Link
                                        href={`${base(workspace)}/chats`}
                                        onClick={() => setOpenMobile(false)}
                                    >
                                        <MessageSquare />
                                        <span>
                                            {translateUi(
                                                'All chats',
                                                'Todas as conversas',
                                            )}
                                        </span>
                                    </Link>
                                </SidebarMenuButton>
                            </SidebarMenuItem>
                        </SidebarMenu>
                        {page.props.project &&
                            page.component !== 'ai/conversations' && (
                                <ConversationList
                                    key={`${workspace.tenant_id}:${workspace.id}:${page.props.project.id}`}
                                    workspace={workspace}
                                    project={page.props.project?.id}
                                    projectName={page.props.project.name}
                                    refreshToken={JSON.stringify(
                                        page.props.conversations ?? [],
                                    )}
                                    pt={page.props.locale === 'pt_BR'}
                                    path={path}
                                    onNavigate={() => setOpenMobile(false)}
                                    compact
                                    activeConversation={
                                        page.props.activeConversation ??
                                        undefined
                                    }
                                />
                            )}
                        {(page.props.canAdminister ||
                            page.props.canManageUsers) && (
                            <p className="px-3 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden">
                                {translateUi(
                                    'Workspace administration',
                                    'Administração do workspace',
                                )}
                                {page.props.administrationWorkspaceName && (
                                    <span className="mt-1 block font-normal">
                                        {page.props.administrationWorkspaceName}
                                    </span>
                                )}
                            </p>
                        )}
                        <SidebarMenu>
                            <SidebarMenuItem>
                                <SidebarMenuButton
                                    asChild
                                    tooltip={t.workspace}
                                >
                                    <Link
                                        href={
                                            page.props.canManageUsers
                                                ? `${base(workspace)}/administration/users`
                                                : '/dashboard?entry=workspaces'
                                        }
                                        onClick={() => setOpenMobile(false)}
                                    >
                                        <LayoutGrid />
                                        <span>
                                            {page.props.canManageUsers
                                                ? translateUi(
                                                      'Users and roles',
                                                      'Usuários e funções',
                                                  )
                                                : t.workspace}
                                        </span>
                                    </Link>
                                </SidebarMenuButton>
                            </SidebarMenuItem>
                            {page.props.auth.user.is_operator &&
                                page.props.canAdminister === true && (
                                    <SidebarMenuItem>
                                        <SidebarMenuButton
                                            asChild
                                            tooltip={translateUi(
                                                'API Integrations',
                                                'Integrações de API',
                                            )}
                                        >
                                            <Link
                                                href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/integrations`}
                                                onClick={() =>
                                                    setOpenMobile(false)
                                                }
                                            >
                                                <Puzzle />
                                                <span>
                                                    {page.props.locale ===
                                                    'pt_BR'
                                                        ? 'Integrações de API'
                                                        : 'API Integrations'}
                                                </span>
                                            </Link>
                                        </SidebarMenuButton>
                                    </SidebarMenuItem>
                                )}
                            {page.props.auth.user.is_operator &&
                                page.props.canAdminister === true && (
                                    <SidebarMenuItem>
                                        <SidebarMenuButton
                                            asChild
                                            tooltip={translateUi(
                                                'Core rights and workspace',
                                                'Direitos Core e workspace',
                                            )}
                                        >
                                            <Link
                                                href={`${base(workspace)}/core-rights`}
                                                onClick={() =>
                                                    setOpenMobile(false)
                                                }
                                            >
                                                <BadgeCheck />
                                                <span>
                                                    {page.props.locale ===
                                                    'pt_BR'
                                                        ? 'Direitos Core e workspace'
                                                        : 'Core rights and workspace'}
                                                </span>
                                            </Link>
                                        </SidebarMenuButton>
                                    </SidebarMenuItem>
                                )}
                            {page.props.auth.user.is_operator &&
                                page.props.canAdminister === true && (
                                    <SidebarMenuItem>
                                        <SidebarMenuButton
                                            asChild
                                            tooltip={translateUi(
                                                'Workspace context',
                                                'Contexto do workspace',
                                            )}
                                        >
                                            <Link
                                                href={`${base(workspace)}/workspace-context/manage`}
                                                onClick={() =>
                                                    setOpenMobile(false)
                                                }
                                            >
                                                <LibraryBig />
                                                <span>
                                                    {page.props.locale ===
                                                    'pt_BR'
                                                        ? 'Contexto do workspace'
                                                        : 'Workspace context'}
                                                </span>
                                            </Link>
                                        </SidebarMenuButton>
                                    </SidebarMenuItem>
                                )}
                            {page.props.canAdminister && page.props.project && (
                                <SidebarMenuItem>
                                    <SidebarMenuButton
                                        asChild
                                        tooltip={translateUi(
                                            'Project policy and diagnostics',
                                            'Políticas do projeto e diagnósticos',
                                        )}
                                    >
                                        <Link
                                            href={`${base(workspace)}/projects/${page.props.project.id}/advanced`}
                                            onClick={() => setOpenMobile(false)}
                                        >
                                            <SlidersHorizontal />
                                            <span>
                                                {translateUi(
                                                    'Project policy and diagnostics',
                                                    'Políticas do projeto e diagnósticos',
                                                )}
                                            </span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            )}
                            {page.props.canManageUsers && (
                                <SidebarMenuItem>
                                    <SidebarMenuButton
                                        asChild
                                        tooltip={tr(
                                            'Project teams',
                                            'Equipes de projetos',
                                        )}
                                        isActive={path.includes(
                                            '/administration/teams',
                                        )}
                                    >
                                        <Link
                                            href={`${base(workspace)}/administration/teams`}
                                            onClick={() => setOpenMobile(false)}
                                        >
                                            <UsersRound />
                                            <span>
                                                {tr(
                                                    'Project teams',
                                                    'Equipes de projetos',
                                                )}
                                            </span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            )}
                            {page.props.canManageUsers && (
                                <SidebarMenuItem>
                                    <SidebarMenuButton
                                        asChild
                                        tooltip={tr('Workspace affiliates')}
                                        isActive={path.includes(
                                            '/administration/affiliates',
                                        )}
                                    >
                                        <Link
                                            href={`${base(workspace)}/administration/affiliates`}
                                            onClick={() => setOpenMobile(false)}
                                        >
                                            <Handshake />
                                            <span>
                                                {tr('Workspace affiliates')}
                                            </span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            )}
                        </SidebarMenu>
                    </>
                )}
                {links.length > 1 && (
                    <p className="mt-auto px-3 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden">
                        {translateUi(
                            'Installation administration',
                            'Administração da instalação',
                        )}
                    </p>
                )}
                <SidebarMenu>
                    {links.slice(1).map((item) => (
                        <SidebarMenuItem key={item.href}>
                            <SidebarMenuButton
                                asChild
                                isActive={item.active}
                                tooltip={item.label}
                                className="h-auto min-h-10 px-3"
                            >
                                <Link
                                    href={item.href}
                                    aria-current={
                                        item.active ? 'page' : undefined
                                    }
                                    onClick={() => setOpenMobile(false)}
                                >
                                    <item.icon />
                                    <span>{item.label}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    ))}
                </SidebarMenu>
            </SidebarContent>
            <SidebarFooter className="border-t p-2">
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton
                            className="h-12 px-2"
                            tooltip={page.props.auth.user.name}
                        >
                            <Avatar className="size-8 shrink-0">
                                <AvatarImage
                                    src={
                                        page.props.auth.user.avatar ?? undefined
                                    }
                                    alt=""
                                />
                                <AvatarFallback className="bg-accent text-sm font-medium">
                                    {initials(page.props.auth.user.name)}
                                </AvatarFallback>
                            </Avatar>
                            <span className="min-w-0 flex-1 truncate text-sm">
                                {page.props.auth.user.name}
                            </span>
                            <ChevronDown className="size-4 group-data-[collapsible=icon]:hidden" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="start"
                        side={isMobile ? 'top' : 'right'}
                        className="w-60"
                    >
                        <DropdownMenuLabel className="truncate">
                            {page.props.auth.user.name}
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link
                                href="/settings/profile"
                                onClick={() => setOpenMobile(false)}
                            >
                                <Settings />
                                {tr('Settings')}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <a
                                href={
                                    page.props.commerceNavigation?.plans ??
                                    '/settings/usage'
                                }
                                onClick={() => setOpenMobile(false)}
                            >
                                <CreditCard />
                                {translateUi(
                                    'Plans and credits',
                                    'Planos e créditos',
                                )}
                            </a>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <Link
                                href="/settings/appearance"
                                onClick={() => setOpenMobile(false)}
                            >
                                <Palette />
                                {tr('Appearance')}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <Link
                                href="/affiliation"
                                onClick={() => setOpenMobile(false)}
                            >
                                <Handshake />
                                {tr('My affiliate activity')}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuSub>
                            <DropdownMenuSubTrigger>
                                {translateUi('Language', 'Idioma')}
                            </DropdownMenuSubTrigger>
                            <DropdownMenuSubContent>
                                <DropdownMenuRadioGroup
                                    value={String(page.props.locale)}
                                    onValueChange={(locale) => {
                                        router.post(
                                            '/locale',
                                            {
                                                locale,
                                                return_to:
                                                    window.location.pathname,
                                                ...localeQuery(),
                                            },
                                            { preserveScroll: true },
                                        );
                                    }}
                                >
                                    {languages.map((l) => (
                                        <DropdownMenuRadioItem
                                            key={l.locale}
                                            value={l.locale}
                                        >
                                            <bdi>{l.native_name}</bdi>
                                        </DropdownMenuRadioItem>
                                    ))}
                                </DropdownMenuRadioGroup>
                            </DropdownMenuSubContent>
                        </DropdownMenuSub>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            onSelect={() => router.post('/logout')}
                        >
                            <LogOut />
                            {t.logout}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarFooter>
        </Sidebar>
    );
}

export default function PlatformLayout({
    children,
    authMode = false,
    authCoverMode = false,
    chatMode = false,
    publicMode = false,
    analyticsMode = false,
}: {
    children: ReactNode;
    authMode?: boolean;
    authCoverMode?: boolean;
    chatMode?: boolean;
    publicMode?: boolean;
    analyticsMode?: boolean;
}) {
    const [searchTarget, setSearchTarget] = useState<HTMLDivElement | null>(
        null,
    );
    const page = usePage<{
        auth: { user: { name: string; is_operator: boolean } | null };
        locale: string;
        sidebarOpen: boolean;
        localization?: LocaleCatalog;
    }>();
    const t = useWords();
    const tr = useT();
    useEffect(() => {
        document.documentElement.lang = page.props.locale.replaceAll('_', '-');
        document.documentElement.dir =
            page.props.localization?.direction ?? 'ltr';
    }, [page.props.locale, page.props.localization?.direction]);
    const authenticated = Boolean(page.props.auth.user) && !authMode;
    const Content = analyticsMode ? 'div' : 'main';
    const content = (
        <>
            <header
                className={`flex min-h-16 shrink-0 items-center justify-between gap-3 px-4 sm:px-6 ${analyticsMode ? 'analytics-topbar' : ''}`}
            >
                {authenticated ? (
                    <div className="flex min-w-0 items-center gap-2">
                        <NavigationToggle />
                        <span className="truncate text-sm font-medium">
                            {analyticsMode
                                ? tr(
                                      'Analytics / Personal',
                                      'Análises / Pessoal',
                                  )
                                : page.url.startsWith('/settings')
                                  ? t.settings
                                  : page.url.startsWith('/operator')
                                    ? t.administration
                                    : chatMode
                                      ? 'Chat'
                                      : t.workspace}
                        </span>
                    </div>
                ) : (
                    <Brand />
                )}
                <div className="flex items-center gap-2">
                    <LocaleSelect />
                    {!authenticated && page.props.auth.user && (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => router.post('/logout')}
                        >
                            {t.logout}
                        </Button>
                    )}
                </div>
            </header>
            <Content
                id="main"
                tabIndex={-1}
                className={
                    chatMode
                        ? 'flex min-h-0 min-w-0 flex-1 flex-col'
                        : authenticated
                          ? analyticsMode
                              ? 'min-w-0 flex-1 px-5 pt-6 pb-12 sm:px-8 sm:pt-10 lg:px-10'
                              : 'min-w-0 flex-1 px-5 pt-6 pb-12 sm:px-8 sm:pt-10 lg:px-12'
                          : authMode && authCoverMode
                            ? 'flex min-w-0 flex-1 items-center px-4 py-6 sm:px-6 sm:py-10'
                            : 'flex flex-1 items-center px-6 py-12 sm:py-20'
                }
            >
                <div
                    className={
                        chatMode
                            ? 'flex min-h-0 flex-1 flex-col'
                            : authenticated
                              ? analyticsMode
                                  ? 'w-full'
                                  : 'content-width'
                              : publicMode
                                ? 'mx-auto w-full max-w-3xl'
                                : authMode && authCoverMode
                                  ? 'mx-auto w-full max-w-6xl'
                                  : 'auth-content'
                    }
                >
                    {children}
                </div>
            </Content>
            {!authenticated && (
                <footer className="flex items-center justify-center gap-2 px-6 pb-8 text-xs text-muted-foreground">
                    <ShieldCheck className="size-3.5" />
                    <span>
                        {publicMode
                            ? tr(
                                  'Public legal information',
                                  'Informações jurídicas públicas',
                              )
                            : tr('Account access', 'Acesso à conta')}
                    </span>
                </footer>
            )}
        </>
    );
    if (!authenticated)
        return (
            <div className="flex min-h-svh flex-col bg-background text-foreground">
                <a href="#main" className="skip-link">
                    {t.skip}
                </a>
                {content}
            </div>
        );
    return (
        <ConversationSearchTarget.Provider value={searchTarget}>
            <SidebarProvider
                className={analyticsMode ? 'analytics-shell' : undefined}
                defaultOpen={page.props.sidebarOpen}
                style={
                    {
                        '--sidebar-width': analyticsMode
                            ? '224px'
                            : 'var(--navigation-width)',
                        '--sidebar-width-icon':
                            'var(--navigation-collapsed-width)',
                    } as CSSProperties
                }
            >
                <a href="#main" className="skip-link">
                    {t.skip}
                </a>
                <WorkspaceNavigation searchTarget={setSearchTarget} />
                <SidebarInset
                    className={
                        analyticsMode
                            ? 'analytics-inset min-w-0'
                            : chatMode
                              ? 'h-svh min-w-0 overflow-hidden'
                              : 'min-w-0'
                    }
                >
                    {content}
                </SidebarInset>
            </SidebarProvider>
        </ConversationSearchTarget.Provider>
    );
}
