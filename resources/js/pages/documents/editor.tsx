import { useT } from '@/platform/i18n';
import { Head, Link, usePage } from '@inertiajs/react';
import type { Workspace } from '@/ai/api';
import Canvas from '@/documents/canvas';
import {
    documentsPath,
    type Project,
    type DocumentView,
} from '@/documents/types';
import PlatformLayout from '@/platform/layout';

export default function Editor({
    workspace,
    project,
    document,
    canManage,
    conversations,
}: {
    workspace: Workspace;
    project: Project;
    document: DocumentView;
    canManage: boolean;
    conversations: { id: string; title: string }[];
}) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    return (
        <PlatformLayout chatMode>
            <Head title={document.title} />
            <div className="flex min-h-0 flex-1 flex-col">
                <nav className="border-b px-4 py-2 text-sm">
                    <Link
                        href={documentsPath(workspace, project)}
                        className="underline"
                    >
                        {translateUi('Documents', 'Documentos')} ·{' '}
                        {project.name}
                    </Link>
                </nav>
                <Canvas
                    key={document.id}
                    workspace={workspace}
                    project={project}
                    document={document}
                    pt={pt}
                    canPublish={canManage}
                    conversations={conversations}
                />
            </div>
        </PlatformLayout>
    );
}
