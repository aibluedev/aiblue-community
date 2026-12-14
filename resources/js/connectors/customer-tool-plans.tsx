import { router } from '@inertiajs/react';
import { useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';

type Tool = {
    id: string;
    name: string;
    selected: string[] | null;
};
type Scope = 'project' | 'workspace';
type Rules = { plans: Record<string, string>; tools: Tool[] };
export type CustomerToolPlanSettings = Record<Scope, Rules>;

function ToolPlanForm({
    endpoint,
    scope,
    tool,
    plans,
}: {
    endpoint: string;
    scope: Scope;
    tool: Tool;
    plans: Rules['plans'];
}) {
    const t = useT();
    const [selection, setSelection] = useState(tool.selected);
    const [busy, setBusy] = useState(false);
    const [status, setStatus] = useState('');
    const current = selection ?? [];

    async function save() {
        setBusy(true);
        setStatus('');
        try {
            await api(endpoint, { scope, tool: tool.id, plans: selection });
            setStatus(t('Saved.', 'Configuração salva.'));
            router.reload({
                only: ['catalog', 'accounts', 'customerToolPlans'],
            });
        } catch {
            setStatus(
                t(
                    'Could not save access. Confirm your password and try again.',
                    'Não foi possível salvar o acesso. Confirme sua senha e tente de novo.',
                ),
            );
        } finally {
            setBusy(false);
        }
    }

    return (
        <fieldset disabled={busy} className="space-y-2 rounded-lg border p-3">
            <legend className="px-1 font-medium">{tool.name}</legend>
            <label className="flex items-center gap-2">
                <input
                    type="checkbox"
                    checked={selection !== null}
                    onChange={(event) =>
                        setSelection(event.target.checked ? [] : null)
                    }
                />
                {t('Restrict by plan', 'Restringir por plano')}
            </label>
            {selection !== null && (
                <div className="flex flex-wrap gap-3">
                    {Object.entries(plans).map(([id, name]) => (
                        <label key={id} className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={current.includes(id)}
                                onChange={(event) =>
                                    setSelection(
                                        event.target.checked
                                            ? [...current, id]
                                            : current.filter(
                                                  (plan) => plan !== id,
                                              ),
                                    )
                                }
                            />
                            {name}
                        </label>
                    ))}
                    {current.length === 0 && (
                        <span className="text-muted-foreground">
                            {t(
                                'Access blocked for every plan.',
                                'Acesso bloqueado para todos os planos.',
                            )}
                        </span>
                    )}
                </div>
            )}
            <div className="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    disabled={
                        JSON.stringify(selection) ===
                        JSON.stringify(tool.selected)
                    }
                    onClick={() => void save()}
                >
                    {t('Save', 'Salvar')}
                </Button>
                <span role="status" className="text-muted-foreground">
                    {status}
                </span>
            </div>
        </fieldset>
    );
}

export default function CustomerToolPlans({
    settings,
    endpoint,
}: {
    settings: CustomerToolPlanSettings;
    endpoint: string;
}) {
    const t = useT();

    return (
        <details className="space-y-3 rounded-xl border p-4 text-sm">
            <summary className="cursor-pointer font-semibold">
                {t('Tool access by plan', 'Acesso às ferramentas por plano')}
            </summary>
            {(['project', 'workspace'] as const)
                .filter((scope) => settings[scope].tools.length > 0)
                .map((scope) => (
                    <section key={scope} className="space-y-2">
                        <h2 className="font-medium">
                            {scope === 'project'
                                ? t('This project', 'Este projeto')
                                : t('Entire workspace', 'Todo o workspace')}
                        </h2>
                        {settings[scope].tools.map((tool) => (
                            <ToolPlanForm
                                key={tool.id}
                                scope={scope}
                                tool={tool}
                                plans={settings[scope].plans}
                                endpoint={endpoint}
                            />
                        ))}
                    </section>
                ))}
        </details>
    );
}
