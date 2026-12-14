import { useT } from '@/platform/i18n';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import MemoryManager from '@/ai/memory';

type Project = {
    id: string;
    name: string;
    tenant_id: string;
    workspace_id: string;
};
export default function MemoryPage({ projects }: { projects: Project[] }) {
    const translateUi = useT();
    const [id, setId] = useState(projects[0]?.id ?? '');
    const p = projects.find((v) => v.id === id);
    return (
        <>
            <Head title={translateUi('Memory', 'Memória')} />
            <div className="space-y-5">
                <h1 className="text-xl font-semibold">
                    {translateUi('Memory', 'Memória')}
                </h1>
                <label className="block text-sm">
                    {translateUi('Authorized project', 'Projeto autorizado')}
                    <select
                        className="w-full rounded-md border bg-background p-2"
                        value={id}
                        onChange={(e) => setId(e.target.value)}
                    >
                        {projects.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.name}
                            </option>
                        ))}
                    </select>
                </label>
                {p ? (
                    <MemoryManager
                        key={p.id}
                        path={`/tenants/${p.tenant_id}/workspaces/${p.workspace_id}/projects/${p.id}`}
                    />
                ) : (
                    <p>
                        {translateUi(
                            'No authorized project available.',
                            'Nenhum projeto autorizado disponível.',
                        )}
                    </p>
                )}
            </div>
        </>
    );
}
