import { useT } from '@/platform/i18n';
import { Head, usePage } from '@inertiajs/react';
import ConversationList from '@/ai/conversation-list';
import type { Workspace } from '@/ai/api';
import PlatformLayout from '@/platform/layout';

export default function AllConversations({
    workspace,
    project,
    query = '',
}: {
    workspace: Workspace;
    project?: { id: string; name: string } | null;
    query?: string;
}) {
    const translateUi = useT();
    const page = usePage();
    const pt = page.props.locale === 'pt_BR';
    const title = project
        ? pt
            ? `Conversas em ${project.name}`
            : `Conversations in ${project.name}`
        : translateUi('All chats', 'Todas as conversas');
    return (
        <PlatformLayout>
            <Head title={title} />
            <div className="mx-auto w-full max-w-3xl space-y-5">
                <h1>{title}</h1>
                <p className="text-sm text-muted-foreground">
                    {project
                        ? translateUi(
                              'Accessible private history in this project, with search and pagination.',
                              'Histórico privado acessível neste projeto, com busca e paginação.',
                          )
                        : translateUi(
                              'Your accessible conversations across this workspace’s projects. Each conversation retains its project, history and settings.',
                              'Suas conversas acessíveis nos projetos deste workspace. Cada conversa mantém seu projeto, histórico e configurações.',
                          )}
                </p>
                <ConversationList
                    key={`${workspace.tenant_id}:${workspace.id}:${project?.id ?? 'all'}:${query}`}
                    workspace={workspace}
                    pt={pt}
                    project={project?.id}
                    projectName={project?.name}
                    initialQuery={query}
                    path={page.url.split('?')[0]}
                    onNavigate={() => {}}
                />
            </div>
        </PlatformLayout>
    );
}
