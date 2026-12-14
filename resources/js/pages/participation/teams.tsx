import { Link } from '@inertiajs/react';
import { base } from '@/ai/api';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    Select,
    type Workspace,
} from '../management/shared';

type Team = {
    id: string;
    name: string;
    active: boolean;
    version: number;
    members: { id: number; name: string }[];
    projects: { project_id: string; role: string }[];
};
export default function Teams({
    workspace,
    teams: d,
}: {
    workspace: Workspace;
    teams: {
        items: Team[];
        people: { id: number; name: string }[];
        projects: { id: string; name: string }[];
    };
}) {
    const t = useT();
    const path = `${base(workspace)}/administration/teams`;
    const header = (team: Team, action: string) => (
        <>
            <input type="hidden" name="version" value={team.version} />
            <input type="hidden" name="action" value={action} />
        </>
    );
    return (
        <ManagementShell title="Project teams" workspace={workspace}>
            <p className="page-description">
                {t(
                    'A team grants access only to its assigned projects. Removing one grant does not revoke other valid grants.',
                    'Uma equipe concede acesso somente aos projetos vinculados. Retirar uma concessão não revoga outras concessões válidas.',
                )}
            </p>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">
                    {t('Create team', 'Criar equipe')}
                </h2>
                <ActionForm action={path} label="Create team" resetOnSuccess>
                    <input type="hidden" name="action" value="create" />
                    <Field
                        name="name"
                        label="Team name"
                        required
                        maxLength={100}
                    />
                </ActionForm>
            </section>
            {d.items.map((team) => (
                <section className="surface space-y-5 p-5" key={team.id}>
                    <h2 className="text-lg font-medium">
                        {team.name} · {t(team.active ? 'Active' : 'Inactive')}
                    </h2>
                    <ActionForm
                        action={`${path}/${team.id}`}
                        method="put"
                        label="Rename team"
                    >
                        {header(team, 'rename')}
                        <Field
                            name="name"
                            label="Team name"
                            value={team.name}
                            required
                            maxLength={100}
                        />
                    </ActionForm>
                    <ActionForm
                        action={`${path}/${team.id}`}
                        method="put"
                        label={
                            team.active ? 'Deactivate team' : 'Activate team'
                        }
                    >
                        {header(team, team.active ? 'deactivate' : 'activate')}
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Deactivation stops all access supplied by this team without deleting its records.',
                                'A desativação interrompe o acesso concedido por esta equipe sem excluir seus registros.',
                            )}
                        </p>
                    </ActionForm>
                    <div className="space-y-3">
                        <h3 className="font-medium">
                            {t('Team members', 'Membros da equipe')}
                        </h3>
                        {team.members.map((m) => (
                            <ActionForm
                                key={m.id}
                                action={`${path}/${team.id}`}
                                method="put"
                                label="Remove from team"
                            >
                                {header(team, 'remove_member')}
                                <input
                                    type="hidden"
                                    name="user_id"
                                    value={m.id}
                                />
                                <p>{m.name}</p>
                            </ActionForm>
                        ))}
                        {d.people.length > 0 && (
                            <ActionForm
                                action={`${path}/${team.id}`}
                                method="put"
                                label="Add member"
                            >
                                {header(team, 'add_member')}
                                <Select
                                    name="user_id"
                                    label="Person"
                                    choices={d.people.map((p) => [
                                        String(p.id),
                                        p.name,
                                    ])}
                                />
                            </ActionForm>
                        )}
                    </div>
                    <div className="space-y-3">
                        <h3 className="font-medium">
                            {t('Assigned projects', 'Projetos vinculados')}
                        </h3>
                        {team.projects.map((p) => (
                            <ActionForm
                                key={p.project_id}
                                action={`${path}/${team.id}`}
                                method="put"
                                label="Remove project grant"
                            >
                                {header(team, 'remove_project')}
                                <input
                                    type="hidden"
                                    name="project_id"
                                    value={p.project_id}
                                />
                                <Link
                                    className="underline"
                                    href={`${base(workspace)}/projects/${p.project_id}/participants`}
                                >
                                    {
                                        d.projects.find(
                                            (item) => item.id === p.project_id,
                                        )?.name
                                    }
                                </Link>
                                <p>
                                    {t(
                                        p.role === 'manager'
                                            ? 'Project manager'
                                            : 'Participant',
                                    )}
                                </p>
                            </ActionForm>
                        ))}
                        {d.projects.length > 0 && (
                            <ActionForm
                                action={`${path}/${team.id}`}
                                method="put"
                                label="Assign project"
                            >
                                {header(team, 'assign_project')}
                                <Select
                                    name="project_id"
                                    label="Project"
                                    choices={d.projects.map((p) => [
                                        p.id,
                                        p.name,
                                    ])}
                                />
                                <Select
                                    name="role"
                                    label="Project role"
                                    choices={[
                                        ['member', 'Participant'],
                                        ['manager', 'Project manager'],
                                    ]}
                                />
                            </ActionForm>
                        )}
                    </div>
                </section>
            ))}
        </ManagementShell>
    );
}
