import { useEffect, useState } from 'react';
import { api } from '@/ai/api';
import {
    DropdownMenuCheckboxItem,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';

type Origin = 'project' | 'google_drive' | 'github';
type Source = { id: string; name: string; origin: Origin };
type Translate = (en: string, br: string) => string;

export function ComposerSources({
    path,
    selected,
    disabled,
    t,
    select,
}: {
    path: string;
    selected: string[] | null;
    disabled: boolean;
    t: Translate;
    select: (versions: string[] | null) => void;
}) {
    const [sources, setSources] = useState<Source[] | null>(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        const controller = new AbortController();
        void api<Source[]>(
            `${path}/composer-sources`,
            undefined,
            undefined,
            controller.signal,
        )
            .then(setSources)
            .catch(() => {
                if (!controller.signal.aborted) setFailed(true);
            });
        return () => controller.abort();
    }, [path]);
    const groups = [
        { origin: 'project', label: t('Project files', 'Arquivos do projeto') },
        { origin: 'google_drive', label: 'Google Drive' },
        { origin: 'github', label: 'GitHub' },
    ] as const;
    const label = t('Sources', 'Fontes');

    return (
        <>
            <DropdownMenuSeparator />
            <DropdownMenuGroup aria-label={label}>
                <DropdownMenuLabel>{label}</DropdownMenuLabel>
                <DropdownMenuItem
                    disabled={disabled || selected === null}
                    onSelect={() => select(null)}
                >
                    {t('Use automatic sources', 'Usar fontes automáticas')}
                </DropdownMenuItem>
                <DropdownMenuItem
                    disabled={disabled || selected?.length === 0}
                    onSelect={() => select([])}
                >
                    {t(
                        'Skip project knowledge',
                        'Ignorar conhecimento do projeto',
                    )}
                </DropdownMenuItem>
                {groups.map(({ origin, label }) => {
                    const choices = sources?.filter(
                        (source) => source.origin === origin,
                    );
                    if (!choices?.length) return null;
                    return (
                        <DropdownMenuGroup key={origin} aria-label={label}>
                            <DropdownMenuLabel className="text-xs text-muted-foreground">
                                {label}
                            </DropdownMenuLabel>
                            {choices.map((source) => {
                                const checked =
                                    selected?.includes(source.id) ?? false;
                                return (
                                    <DropdownMenuCheckboxItem
                                        key={source.id}
                                        checked={checked}
                                        disabled={
                                            disabled ||
                                            (!checked &&
                                                selected?.length === 20)
                                        }
                                        onSelect={(event) =>
                                            event.preventDefault()
                                        }
                                        onCheckedChange={(next) =>
                                            select(
                                                next
                                                    ? [
                                                          ...(selected ?? []),
                                                          source.id,
                                                      ]
                                                    : (selected ?? []).filter(
                                                          (id) =>
                                                              id !== source.id,
                                                      ),
                                            )
                                        }
                                    >
                                        <span className="min-w-0 break-words">
                                            {source.name}
                                        </span>
                                    </DropdownMenuCheckboxItem>
                                );
                            })}
                        </DropdownMenuGroup>
                    );
                })}
                {(failed || !sources?.length) && (
                    <p
                        className="px-2 py-1.5 text-xs text-muted-foreground"
                        role="status"
                    >
                        {failed
                            ? t(
                                  'Sources are unavailable. Reopen this menu to retry.',
                                  'Fontes indisponíveis. Reabra o menu para tentar novamente.',
                              )
                            : sources
                              ? t(
                                    'No published files are available.',
                                    'Nenhum arquivo publicado está disponível.',
                                )
                              : t('Loading sources…', 'Carregando fontes…')}
                    </p>
                )}
            </DropdownMenuGroup>
        </>
    );
}
