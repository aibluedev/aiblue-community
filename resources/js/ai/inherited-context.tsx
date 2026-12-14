import { useT } from '@/platform/i18n';
import { useEffect, useState } from 'react';
import { api } from '@/ai/api';

type Inherited = {
    enabled: boolean;
    version: number | null;
    sections: { id: string; title: string; kind: string; text: string }[];
};
export default function InheritedContext({
    path,
}: {
    path: string;
    pt: boolean;
}) {
    const translateUi = useT();
    const t = translateUi;
    const [open, setOpen] = useState(false);
    const [data, setData] = useState<Inherited | null>(null);
    const [error, setError] = useState(false);
    useEffect(() => {
        setData(null);
        setError(false);
        if (!open) return;
        const abort = new AbortController();
        void api<Inherited>(
            `${path}/inherited-context`,
            undefined,
            undefined,
            abort.signal,
        )
            .then((result) => {
                if (!abort.signal.aborted) setData(result);
            })
            .catch(() => {
                if (!abort.signal.aborted) setError(true);
            });
        return () => abort.abort();
    }, [path, open]);
    return (
        <details
            className="rounded-md border p-3 text-sm"
            onToggle={(event) => setOpen(event.currentTarget.open)}
        >
            <summary className="cursor-pointer">
                {t(
                    'Inherited workspace context',
                    'Contexto herdado do workspace',
                )}
            </summary>
            <p className="my-2 text-muted-foreground">
                {t(
                    'Current explicit inheritance, separate from project facts, memory and earlier run evidence.',
                    'Herança explícita atual, separada dos fatos do projeto, da memória e da evidência de execuções anteriores.',
                )}
            </p>
            {error ? (
                <p role="alert">
                    {t(
                        'Inherited context is unavailable. Ask a manager to review access or activation.',
                        'Contexto herdado indisponível. Peça à gestão para revisar o acesso ou a ativação.',
                    )}
                </p>
            ) : !data ? (
                <p role="status">{t('Loading…', 'Carregando…')}</p>
            ) : !data.enabled ? (
                <p>
                    {t(
                        'No workspace context is inherited.',
                        'Nenhum contexto do workspace está sendo herdado.',
                    )}
                </p>
            ) : (
                <div className="space-y-3">
                    <p>
                        {t('Version', 'Versão')} {data.version}
                    </p>
                    {data.sections.map((section) => (
                        <section key={section.id} className="space-y-1">
                            <h4 className="font-medium">{section.title}</h4>
                            <p className="text-xs text-muted-foreground">
                                {section.kind === 'instructions'
                                    ? t(
                                          'Approved workspace instruction',
                                          'Instrução aprovada do workspace',
                                      )
                                    : t(
                                          'Attributed factual context; not independently verified',
                                          'Contexto factual atribuído; sem verificação independente',
                                      )}
                            </p>
                            <p className="break-words whitespace-pre-wrap">
                                {section.text}
                            </p>
                        </section>
                    ))}
                </div>
            )}
        </details>
    );
}
