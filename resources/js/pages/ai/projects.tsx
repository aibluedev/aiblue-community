import { useLocale, useT } from '@/platform/i18n';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { choosingConnectorProject } from '@/connectors/navigation';
import {
    ArrowLeft,
    ArrowRight,
    BookOpen,
    MessageSquare,
    Plus,
} from 'lucide-react';
import { useState } from 'react';
import { api, base, humanError, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PlatformLayout from '@/platform/layout';

type Project = {
    id: string;
    name: string;
    archived_at: string | null;
    can_archive: boolean;
};

export default function Projects({
    workspace,
    projects,
    canManage,
    archived,
    search,
    archivePage,
}: {
    workspace: Workspace;
    projects: Project[];
    archived: boolean;
    search: string;
    archivePage: { current: number; last: number } | null;
    canManage: boolean;
}) {
    const translateUi = useT();
    const t = translateUi;
    const locale = useLocale();
    const forConnectors = choosingConnectorProject(usePage().url);
    const [name, setName] = useState('');
    const [template, setTemplate] = useState('writing');
    const [busy, setBusy] = useState(false);
    const [selected, setSelected] = useState<Project | null>(null);
    const [archiving, setArchiving] = useState(false);
    const [notice, setNotice] = useState('');
    const [archiveError, setArchiveError] = useState('');
    const [error, setError] = useState('');
    const projectsUrl = `${base(workspace)}/projects`;
    const archiveUrl = `${projectsUrl}?view=archived`;
    const date = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeZone: 'UTC',
    });

    function listUrl(query: string, page = 1) {
        const params = new URLSearchParams();
        if (archived) params.set('view', 'archived');
        if (forConnectors) params.set('entry', 'connectors');
        if (query) params.set('q', query);
        if (page > 1) params.set('page', String(page));
        return params.size ? `${projectsUrl}?${params}` : projectsUrl;
    }

    function changeArchiveStatus() {
        if (!selected) return;
        const isArchive = selected.archived_at === null;
        setArchiving(true);
        setArchiveError('');
        void api(`${projectsUrl}/${selected.id}/archive`, {
            archived: isArchive,
        })
            .then(() => {
                setSelected(null);
                setNotice(
                    t(
                        isArchive
                            ? 'projects.archive.success'
                            : 'projects.archive.restored',
                    ),
                );
                const page = archivePage?.current ?? 1;
                router.get(
                    listUrl(
                        search,
                        projects.length === 1 ? Math.max(1, page - 1) : page,
                    ),
                    {},
                    {
                        preserveState: true,
                        preserveScroll: true,
                        replace: true,
                    },
                );
            })
            .catch((e: Error) => {
                setArchiveError(
                    t(
                        humanError(e.message, false),
                        humanError(e.message, true),
                    ),
                );
            })
            .finally(() => setArchiving(false));
    }

    return (
        <PlatformLayout>
            <Head
                title={
                    forConnectors
                        ? t('connectors.choose_project')
                        : archived
                          ? t('projects.archive.title')
                          : t('Projects', 'Projetos')
                }
            >
                <meta name="robots" content="noindex,nofollow" />
            </Head>
            <div className="reading-width">
                <Button variant="ghost" asChild>
                    <Link href={base(workspace)}>
                        <ArrowLeft />
                        {t('Workspace', 'Workspace')}
                    </Link>
                </Button>
                <header className="my-8 space-y-3">
                    <p className="text-xs text-muted-foreground">
                        {t('PRIVATE WORKSPACE', 'WORKSPACE PRIVADO')}
                    </p>
                    <h1 className="page-title">
                        {forConnectors
                            ? t('connectors.choose_project')
                            : archived
                              ? t('projects.archive.title')
                              : t('Your projects', 'Seus projetos')}
                    </h1>
                    <p className="page-description">
                        {forConnectors
                            ? t('connectors.project_scope_notice')
                            : archived
                              ? t('projects.archive.description')
                              : t(
                                    'A purpose, published intelligence and a private conversation history for each project.',
                                    'Um propósito, inteligência publicada e histórico privado para cada projeto.',
                                )}
                    </p>
                </header>
                {!forConnectors && (
                    <nav
                        className="mb-4 flex flex-wrap gap-2"
                        aria-label={t('Projects', 'Projetos')}
                    >
                        <Button
                            variant={archived ? 'outline' : 'secondary'}
                            asChild
                        >
                            <Link
                                href={projectsUrl}
                                aria-current={archived ? undefined : 'page'}
                            >
                                {t('projects.archive.active')}
                            </Link>
                        </Button>
                        <Button
                            variant={archived ? 'secondary' : 'outline'}
                            asChild
                        >
                            <Link
                                href={archiveUrl}
                                aria-current={archived ? 'page' : undefined}
                            >
                                {t('projects.archive.title')}
                            </Link>
                        </Button>
                    </nav>
                )}
                <form
                    className="mb-4 flex flex-wrap gap-2"
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const value = new FormData(event.currentTarget).get(
                            'q',
                        );
                        const query =
                            typeof value === 'string' ? value.trim() : '';
                        router.get(listUrl(query));
                    }}
                >
                    <Input
                        key={search}
                        type="search"
                        name="q"
                        maxLength={120}
                        className="min-w-0 flex-1"
                        aria-label={t('projects.archive.search_label')}
                        defaultValue={search}
                    />
                    <Button type="submit" variant="outline">
                        {t('Search', 'Buscar')}
                    </Button>
                </form>
                <p className="mb-2 text-sm text-muted-foreground" role="status">
                    {notice}
                </p>
                <div className="grid gap-3">
                    {projects.map((project) => (
                        <div
                            key={project.id}
                            className="surface flex flex-wrap items-center gap-3 p-4"
                        >
                            <Link
                                href={`${projectsUrl}/${project.id}${forConnectors ? '/connectors' : ''}`}
                                className="flex min-w-0 flex-1 items-center gap-3 rounded p-1 hover:text-brand focus-visible:ring-2"
                            >
                                <MessageSquare className="size-5 shrink-0 text-brand" />
                                <span className="min-w-0 flex-1 break-words">
                                    <span className="font-medium">
                                        {project.name}
                                    </span>
                                    {project.archived_at && (
                                        <time
                                            dateTime={project.archived_at.slice(
                                                0,
                                                10,
                                            )}
                                            className="block text-xs text-muted-foreground"
                                        >
                                            {t(
                                                'projects.archive.date',
                                                undefined,
                                                {
                                                    date: date.format(
                                                        new Date(
                                                            project.archived_at.slice(
                                                                0,
                                                                10,
                                                            ),
                                                        ),
                                                    ),
                                                },
                                            )}
                                        </time>
                                    )}
                                </span>
                                <ArrowRight className="size-4 shrink-0" />
                            </Link>
                            {project.can_archive && !forConnectors && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={archiving}
                                    onClick={() => {
                                        setArchiveError('');
                                        setSelected(project);
                                    }}
                                >
                                    {archived
                                        ? t('projects.archive.restore')
                                        : t('projects.archive.archive')}
                                </Button>
                            )}
                        </div>
                    ))}
                    {projects.length === 0 && (
                        <p className="surface p-7 text-muted-foreground">
                            {search
                                ? t('projects.archive.no_results')
                                : archived
                                  ? t('projects.archive.empty')
                                  : t('projects.archive.no_active')}
                        </p>
                    )}
                </div>
                {archivePage &&
                    (archivePage.last > 1 || archivePage.current > 1) && (
                        <nav
                            className="mt-4 flex flex-wrap items-center gap-2"
                            aria-label={t('projects.archive.pagination')}
                        >
                            {archivePage.current > 1 && (
                                <Button variant="outline" asChild>
                                    <Link
                                        href={listUrl(
                                            search,
                                            Math.min(
                                                archivePage.current - 1,
                                                archivePage.last,
                                            ),
                                        )}
                                    >
                                        {t('projects.archive.previous')}
                                    </Link>
                                </Button>
                            )}
                            {archivePage.current < archivePage.last && (
                                <Button variant="outline" asChild>
                                    <Link
                                        href={listUrl(
                                            search,
                                            archivePage.current + 1,
                                        )}
                                    >
                                        {t('projects.archive.next')}
                                    </Link>
                                </Button>
                            )}
                        </nav>
                    )}
                <Dialog
                    open={selected !== null}
                    onOpenChange={(open) =>
                        !open && !archiving && setSelected(null)
                    }
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {archived
                                    ? t('projects.archive.restore')
                                    : t('projects.archive.archive')}
                            </DialogTitle>
                            <DialogDescription>
                                {t(
                                    archived
                                        ? 'projects.archive.confirm_restore'
                                        : 'projects.archive.confirm_archive',
                                    undefined,
                                    { name: selected?.name ?? '' },
                                )}
                            </DialogDescription>
                        </DialogHeader>
                        {archiveError && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {archiveError}
                            </p>
                        )}
                        <DialogFooter>
                            <DialogClose asChild>
                                <Button variant="outline" disabled={archiving}>
                                    {t('Cancel', 'Cancelar')}
                                </Button>
                            </DialogClose>
                            <Button
                                disabled={archiving}
                                onClick={changeArchiveStatus}
                            >
                                {archiving && <Spinner />}
                                {archived
                                    ? t('projects.archive.restore')
                                    : t('projects.archive.archive')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
                {canManage && !forConnectors && !archived && (
                    <form
                        className="surface mt-8 space-y-5 p-6"
                        aria-busy={busy}
                        onSubmit={(e) => {
                            e.preventDefault();
                            setBusy(true);
                            setError('');
                            void api<{ id: string }>(
                                `${base(workspace)}/projects`,
                                {
                                    name,
                                    template,
                                },
                            )
                                .then((r) => {
                                    window.location.assign(
                                        `${base(workspace)}/projects/${r.id}`,
                                    );
                                })
                                .catch((e: Error) =>
                                    setError(
                                        translateUi(
                                            humanError(e.message, false),
                                            humanError(e.message, true),
                                        ),
                                    ),
                                )
                                .finally(() => setBusy(false));
                        }}
                    >
                        <h2 className="flex items-center gap-2 font-medium">
                            <Plus className="size-4" />
                            {t('Create project', 'Criar projeto')}
                        </h2>
                        <div className="field-stack">
                            <Label htmlFor="project-name">
                                {t('Project name', 'Nome do projeto')}
                            </Label>
                            <Input
                                id="project-name"
                                value={name}
                                maxLength={100}
                                required
                                onChange={(e) => setName(e.target.value)}
                            />
                        </div>
                        <div className="field-stack">
                            <Label htmlFor="template">
                                {t(
                                    'Starting configuration',
                                    'Configuração inicial',
                                )}
                            </Label>
                            <select
                                id="template"
                                className="h-11 w-full rounded-lg border bg-background px-3 text-sm"
                                value={template}
                                onChange={(e) => setTemplate(e.target.value)}
                            >
                                <option value="writing">
                                    {t('Writing', 'Escrita')}
                                </option>
                                <option value="research">
                                    {t('Research', 'Pesquisa')}
                                </option>
                            </select>
                            <p className="text-xs text-muted-foreground">
                                <BookOpen className="mr-1 inline size-3" />
                                {t(
                                    'Original Community configurations. Core requires valid rights, workspace permission and explicit project application.',
                                    'Configurações originais Community. Core exige direitos válidos, permissão do workspace e aplicação explícita no projeto.',
                                )}
                            </p>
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
                            {t('Create project', 'Criar projeto')}
                        </Button>
                    </form>
                )}
            </div>
        </PlatformLayout>
    );
}
