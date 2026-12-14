import { Link } from '@inertiajs/react';
import { Sparkles, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';

type Version = { id: string; name: string; number: number };
type Translate = (en: string, br: string) => string;

export function ComposerSkills({
    choices,
    selected,
    library,
    disabled,
    t,
    select,
}: {
    choices: Version[];
    selected: string;
    library: string;
    disabled: boolean;
    t: Translate;
    select: (version: string) => void;
}) {
    return (
        <>
            <DropdownMenuSeparator />
            <DropdownMenuGroup aria-label="Skills">
                <DropdownMenuLabel>Skills</DropdownMenuLabel>
                <DropdownMenuRadioGroup value={selected} onValueChange={select}>
                    {choices.map((skill) => (
                        <DropdownMenuRadioItem
                            key={skill.id}
                            value={skill.id}
                            disabled={disabled}
                        >
                            <span className="min-w-0 flex-1 break-words">
                                {skill.name}
                            </span>
                            <span className="shrink-0 text-xs text-muted-foreground">
                                v{skill.number}
                            </span>
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
                <DropdownMenuItem asChild>
                    <Link href={library}>
                        <Sparkles aria-hidden="true" />
                        {t('Manage Skills', 'Gerenciar Skills')}
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
        </>
    );
}

export function ComposerSkillChip({
    version,
    disabled,
    t,
    clear,
}: {
    version: Version | undefined;
    disabled: boolean;
    t: Translate;
    clear: () => void;
}) {
    return (
        <div
            className="px-1 pb-1"
            role="group"
            aria-label={t('Active Skill', 'Skill ativa')}
        >
            <div className="inline-flex max-w-full items-center gap-1.5 rounded-full border bg-muted px-2 text-xs">
                <Sparkles
                    className="size-3.5 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <span
                    className={
                        version
                            ? 'truncate font-medium'
                            : 'min-w-0 text-destructive'
                    }
                >
                    {version
                        ? version.name + ' · v' + version.number
                        : t(
                              'Selected Skill unavailable',
                              'Skill selecionada indisponível',
                          )}
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="size-7 shrink-0 rounded-full"
                    disabled={disabled}
                    onClick={clear}
                    aria-label={t('Remove Skill', 'Remover Skill')}
                >
                    <X className="size-3.5" aria-hidden="true" />
                </Button>
            </div>
        </div>
    );
}
