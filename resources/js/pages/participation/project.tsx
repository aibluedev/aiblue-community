import { Head, Link } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';
import { base, type Workspace } from '@/ai/api';
import { ActionForm, Field, Select, Toggle } from '../management/shared';

type Person = {
    id: string;
    user_id: number;
    name: string;
    role: string;
    origin: string;
    version: number;
};
type Data = {
    project: { id: string; name: string };
    role: string;
    origins: string[];
    canManage: boolean;
    participants: Person[];
    pagination: { page: number; pages: number; total: number; q: string };
    teams: { id: string; name: string; role: string }[];
    invitations: {
        id: string;
        email: string;
        project_role: string;
        expires_at: string;
    }[];
    settings: { workspace_shared: boolean; version: number };
};

export default function ProjectParticipants({
    workspace,
    participation: d,
}: {
    workspace: Workspace;
    participation: Data;
}) {
    const t = useT();
    const path = `${base(workspace)}/projects/${d.project.id}`;
    const roles: [string, string][] = [
        ['member', 'Participant'],
        ['manager', 'Project manager'],
    ];
    return (
        <PlatformLayout>
            <Head
                title={t('Project participants', 'Participantes do projeto')}
            />
            <div className="reading-width space-y-6">
                <Link className="text-sm underline" href={path}>
                    {t('Back to chat', 'Voltar ao chat')}
                </Link>
                <header className="space-y-2">
                    <h1 className="page-title flex items-center gap-3">
                        <Users aria-hidden="true" />
                        {t('Project participants', 'Participantes do projeto')}
                    </h1>
                    <h2 className="text-lg font-medium">{d.project.name}</h2>
                    <p className="page-description">
                        {t(
                            'Participation applies to this project only. Private conversations and private documents keep their own access rules.',
                            'A participação vale somente para este projeto. Conversas e documentos privados mantêm suas próprias regras de acesso.',
                        )}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {t('Your role', 'Sua função')}:{' '}
                        {t(
                            d.role === 'manager'
                                ? 'Project manager'
                                : 'Participant',
                        )}
                        . {t('Access supplied by', 'Acesso concedido por')}:{' '}
                        {d.origins
                            .map((o) =>
                                o.startsWith('team:')
                                    ? `${t('Team', 'Equipe')}: ${o.slice(5)}`
                                    : t(
                                          o === 'direct'
                                              ? 'Direct participation'
                                              : o ===
                                                  'explicit_workspace_sharing'
                                                ? 'Explicit workspace sharing'
                                                : 'Workspace or tenant administration',
                                      ),
                            )
                            .join(' · ')}
                    </p>
                </header>
                {d.canManage && (
                    <section className="surface space-y-4 p-5">
                        <h2 className="font-medium">
                            {t(
                                'Invite to this project',
                                'Convidar para este projeto',
                            )}
                        </h2>
                        <ActionForm
                            action={`${path}/invitations`}
                            label="Send invitation"
                            resetOnSuccess
                        >
                            <Field
                                name="email"
                                label="Email address"
                                type="email"
                                required
                                maxLength={254}
                            />
                            <Select
                                name="role"
                                label="Project role"
                                value="member"
                                choices={roles}
                            />
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'The recipient must accept within 48 hours. No sibling projects, workspace administration, Core rights or spending authority are granted.',
                                    'A pessoa precisa aceitar em 48 horas. O convite não concede outros projetos, administração do workspace, direitos Core ou autorização de gastos.',
                                )}
                            </p>
                        </ActionForm>
                    </section>
                )}
                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">
                        {t('Direct participation', 'Participação direta')}
                    </h2>
                    <form
                        action={`${path}/participants`}
                        method="get"
                        className="flex gap-2"
                    >
                        <Input
                            name="q"
                            aria-label={t(
                                'Search participants',
                                'Pesquisar participantes',
                            )}
                            defaultValue={d.pagination.q}
                            maxLength={100}
                        />
                        <Button variant="outline">
                            {t('Search', 'Pesquisar')}
                        </Button>
                    </form>
                    <p className="text-sm text-muted-foreground">
                        {t('Participants', 'Participantes')}:{' '}
                        {d.pagination.total}
                    </p>
                    {!d.participants.length && (
                        <p>
                            {t(
                                'No direct participants.',
                                'Sem participantes diretos.',
                            )}
                        </p>
                    )}
                    {d.participants.map((person) => (
                        <article
                            className="space-y-3 border-t pt-4"
                            key={person.id}
                        >
                            <h3 className="font-medium">{person.name}</h3>
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    person.role === 'manager'
                                        ? 'Project manager'
                                        : 'Participant',
                                )}
                                {person.origin ===
                                    'legacy_workspace_snapshot' &&
                                    ` · ${t('Retained access to an existing project', 'Acesso preservado a um projeto existente')}`}
                            </p>
                            {d.canManage && (
                                <ActionForm
                                    action={`${path}/participants/${person.id}`}
                                    method="put"
                                >
                                    <input
                                        type="hidden"
                                        name="version"
                                        value={person.version}
                                    />
                                    <Select
                                        name="role"
                                        label="Project role"
                                        value={person.role}
                                        choices={[
                                            ...roles,
                                            ['', 'Revoke direct participation'],
                                        ]}
                                    />
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'Team or administrator access may remain after this direct grant is revoked.',
                                            'O acesso por equipe ou administração pode continuar após revogar esta concessão direta.',
                                        )}
                                    </p>
                                </ActionForm>
                            )}
                        </article>
                    ))}
                    <nav
                        className="flex gap-4 text-sm"
                        aria-label={t(
                            'Participants pages',
                            'Páginas de participantes',
                        )}
                    >
                        {d.pagination.page > 1 && (
                            <Link
                                className="underline"
                                href={`${path}/participants?${new URLSearchParams({ page: String(d.pagination.page - 1), q: d.pagination.q })}`}
                            >
                                {t('Previous', 'Anterior')}
                            </Link>
                        )}
                        {d.pagination.page < d.pagination.pages && (
                            <Link
                                className="underline"
                                href={`${path}/participants?${new URLSearchParams({ page: String(d.pagination.page + 1), q: d.pagination.q })}`}
                            >
                                {t('Next', 'Próxima')}
                            </Link>
                        )}
                    </nav>
                </section>
                <section className="surface space-y-3 p-5">
                    <h2 className="font-medium">
                        {t('Assigned teams', 'Equipes vinculadas')}
                    </h2>
                    {!d.teams.length && (
                        <p>
                            {t(
                                'No teams assigned.',
                                'Nenhuma equipe vinculada.',
                            )}
                        </p>
                    )}
                    {d.teams.map((team) => (
                        <p key={team.id}>
                            {team.name} ·{' '}
                            {t(
                                team.role === 'manager'
                                    ? 'Project manager'
                                    : 'Participant',
                            )}
                        </p>
                    ))}
                </section>
                {d.canManage && (
                    <>
                        <section className="surface space-y-4 p-5">
                            <h2 className="font-medium">
                                {t(
                                    'Explicit workspace sharing',
                                    'Compartilhamento explícito com o workspace',
                                )}
                            </h2>
                            <ActionForm
                                action={`${path}/workspace-sharing`}
                                method="put"
                            >
                                <input
                                    type="hidden"
                                    name="version"
                                    value={d.settings.version}
                                />
                                <Toggle
                                    name="enabled"
                                    label="Allow full workspace members to participate in this project"
                                    checked={d.settings.workspace_shared}
                                />
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'Project-only invitees are excluded. This does not share private conversations or private drafts.',
                                        'Convidados restritos a projetos ficam excluídos. Isso não compartilha conversas privadas nem rascunhos privados.',
                                    )}
                                </p>
                            </ActionForm>
                        </section>
                        <section className="surface space-y-4 p-5">
                            <h2 className="font-medium">
                                {t('Pending invitations', 'Convites pendentes')}
                            </h2>
                            {!d.invitations.length && (
                                <p>
                                    {t(
                                        'No pending invitations.',
                                        'Sem convites pendentes.',
                                    )}
                                </p>
                            )}
                            {d.invitations.map((i) => (
                                <article
                                    className="space-y-2 border-t pt-3"
                                    key={i.id}
                                >
                                    <p>
                                        {i.email} ·{' '}
                                        {t(
                                            i.project_role === 'manager'
                                                ? 'Project manager'
                                                : 'Participant',
                                        )}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {t('Expires', 'Vence em')}:{' '}
                                        <time dateTime={i.expires_at}>
                                            {i.expires_at}
                                        </time>
                                    </p>
                                    <ActionForm
                                        action={`${path}/invitations/${i.id}`}
                                        method="delete"
                                        label="Revoke invitation"
                                    >
                                        <span className="sr-only">
                                            {i.email}
                                        </span>
                                    </ActionForm>
                                </article>
                            ))}
                        </section>
                    </>
                )}
            </div>
        </PlatformLayout>
    );
}
