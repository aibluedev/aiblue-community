import { useT } from '@/platform/i18n';
import { useState } from 'react';
import { router } from '@inertiajs/react';
import { api, humanError } from './api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
export type AdminProject = {
    id: string;
    name: string;
    brand: { title: string; theme: string; mark: string };
    budget_limit: number;
};
export default function ProjectAdministration({
    path,
    project,
    members,
    managers,
}: {
    path: string;
    project: AdminProject;
    members: { id: number; name: string }[];
    managers: number[];
    pt: boolean;
}) {
    const translateUi = useT();
    const t = translateUi;
    const [limit, setLimit] = useState(project.budget_limit),
        [theme, setTheme] = useState(project.brand.theme),
        [mark, setMark] = useState(project.brand.mark),
        [busy, setBusy] = useState(false),
        [notice, setNotice] = useState(''),
        [error, setError] = useState('');
    const perform = async (fn: () => Promise<unknown>) => {
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await fn();
            setNotice(t('Saved', 'Salvo'));
            router.reload();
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
            setBusy(false);
        }
    };
    return (
        <section className="surface space-y-4 p-5">
            <h2 className="font-medium">
                {t('Project administration', 'Administração do projeto')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Limits and branding are administrator controls. Project managers can edit instructions and knowledge, without credentials, Core or budget access.',
                    'Limites e marca são controles administrativos. Responsáveis podem editar instruções e conhecimento, sem acesso a credenciais, Core ou orçamento.',
                )}
            </p>
            <form
                className="field-stack"
                onSubmit={(e) => {
                    e.preventDefault();
                    void perform(() =>
                        api(`${path}/brand`, {
                            ...project.brand,
                            theme,
                            mark,
                            budget_limit: limit,
                        }),
                    );
                }}
            >
                <Label htmlFor="project-budget">
                    {t(
                        'Project token budget',
                        'Orçamento de tokens do projeto',
                    )}
                </Label>
                <Input
                    id="project-budget"
                    type="number"
                    min={0}
                    max={100000000}
                    value={limit}
                    onChange={(e) => setLimit(Number(e.target.value))}
                />
                <Label htmlFor="project-theme">{t('Accent', 'Destaque')}</Label>
                <select
                    id="project-theme"
                    value={theme}
                    onChange={(e) => setTheme(e.target.value)}
                    className="rounded-lg border bg-background p-2"
                >
                    <option value="neutral">{t('Neutral', 'Neutro')}</option>
                    <option value="blue">{t('Blue', 'Azul')}</option>
                </select>
                <Label htmlFor="project-mark">{t('Symbol', 'Símbolo')}</Label>
                <select
                    id="project-mark"
                    value={mark}
                    onChange={(e) => setMark(e.target.value)}
                    className="rounded-lg border bg-background p-2"
                >
                    <option value="chat">Chat</option>
                    <option value="book">{t('Book', 'Livro')}</option>
                </select>
                <Button disabled={busy}>
                    {t(
                        'Save administrative settings',
                        'Salvar ajustes administrativos',
                    )}
                </Button>
            </form>
            <details>
                <summary className="cursor-pointer text-sm font-medium">
                    {t(
                        'Authorized project managers',
                        'Responsáveis autorizados pelo projeto',
                    )}
                </summary>
                <p className="my-3 text-sm text-muted-foreground">
                    {t(
                        'Changes grant or revoke project configuration access for an existing workspace member. Workspace administrators already have access.',
                        'As alterações concedem ou revogam acesso à configuração do projeto para um membro existente do workspace. Administradores do workspace já têm acesso.',
                    )}
                </p>
                <div className="space-y-3">
                    {members.map((member) => (
                        <label
                            key={member.id}
                            className="flex items-center gap-3 text-sm"
                        >
                            <input
                                type="checkbox"
                                checked={managers.includes(member.id)}
                                disabled={busy}
                                onChange={(e) =>
                                    void perform(() =>
                                        api(`${path}/managers`, {
                                            user_id: member.id,
                                            enabled: e.target.checked,
                                        }),
                                    )
                                }
                            />
                            {member.name}
                        </label>
                    ))}
                </div>
            </details>
            <p role="status" className="text-sm">
                {notice}
            </p>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </section>
    );
}
