import { useLocale, useT } from '@/platform/i18n';
import { useRef, useState } from 'react';
import { Maximize2, Search } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** Source-only Unicode editor. Raw/pasted text never becomes executable HTML. */
export default function LongTextEditor({
    id,
    label,
    value,
    onChange,
    disabled = false,
    showDiagnostics = true,
    maxCharacters = 500000,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    pt: boolean;
    disabled?: boolean;
    showDiagnostics?: boolean;
    maxCharacters?: number;
}) {
    const uiLocale = useLocale();
    const translateUi = useT();
    const [fullscreen, setFullscreen] = useState(false),
        [query, setQuery] = useState(''),
        [found, setFound] = useState('');
    const expandTrigger = useRef<HTMLButtonElement>(null);
    const field = useRef<HTMLTextAreaElement>(null),
        search = useRef<HTMLInputElement>(null);
    const t = translateUi;
    const count = Array.from(value).length,
        bytes = new TextEncoder().encode(value).length;
    const editor = (expanded: boolean) => (
        <div className="flex min-h-0 flex-1 flex-col gap-3">
            <div className="flex flex-wrap items-center gap-2">
                <Label
                    className="sr-only"
                    htmlFor={`${id}-${expanded ? 'full' : 'inline'}-find`}
                >
                    {t('Find in this text', 'Buscar neste texto')}
                </Label>
                <Input
                    ref={expanded ? search : undefined}
                    className="min-w-0 flex-1"
                    id={`${id}-${expanded ? 'full' : 'inline'}-find`}
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={t('Find in this text', 'Buscar neste texto')}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            find();
                        }
                    }}
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={!query}
                    onClick={() => find()}
                >
                    <Search />
                    {t('Find next', 'Buscar próxima')}
                </Button>
                {!expanded && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        ref={expandTrigger}
                        onClick={() => setFullscreen(true)}
                        disabled={disabled}
                    >
                        <Maximize2 />
                        {t('Full screen', 'Tela cheia')}
                    </Button>
                )}
            </div>
            <Label
                className={expanded ? 'sr-only' : ''}
                htmlFor={`${id}-${expanded ? 'full' : 'inline'}`}
            >
                {label}
            </Label>
            <textarea
                dir="auto"
                ref={expanded || !fullscreen ? field : undefined}
                id={`${id}-${expanded ? 'full' : 'inline'}`}
                className={`${expanded ? 'min-h-0 flex-1' : 'min-h-56'} w-full resize-y rounded-xl border bg-background p-4 text-sm leading-7 focus-visible:outline-2 focus-visible:outline-ring`}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                readOnly={disabled}
                spellCheck
                onKeyDown={(e) => {
                    if (expanded && (e.ctrlKey || e.metaKey) && e.key === 'f') {
                        e.preventDefault();
                        search.current?.focus();
                    }
                }}
            />
            <p
                className={`text-xs ${count > maxCharacters ? 'text-destructive' : 'text-muted-foreground'}`}
                aria-live="polite"
            >
                {count.toLocaleString()} /{' '}
                {maxCharacters.toLocaleString(uiLocale)}{' '}
                {t('characters', 'caracteres')}
                {showDiagnostics && <> · {bytes.toLocaleString()} bytes</>}{' '}
                {count > maxCharacters &&
                    t(
                        '· exceeds save limit; split before saving',
                        '· excede o limite de salvamento; divida antes de salvar',
                    )}
            </p>
            {found && (
                <p role="status" className="text-xs text-muted-foreground">
                    {found}
                </p>
            )}
        </div>
    );
    function find() {
        const node = field.current;
        if (!node || !query) return;
        const from = node.selectionEnd;
        let index = value
            .toLocaleLowerCase()
            .indexOf(query.toLocaleLowerCase(), from);
        if (index < 0)
            index = value
                .toLocaleLowerCase()
                .indexOf(query.toLocaleLowerCase());
        if (index < 0) {
            setFound(
                t('No match in this field.', 'Nenhuma ocorrência neste campo.'),
            );
            return;
        }
        node.focus();
        node.setSelectionRange(index, index + query.length);
        // Native selection does not reliably scroll a textarea. Measure a text-only mirror with its current wrapping.
        const style = getComputedStyle(node),
            mirror = document.createElement('div');
        Object.assign(mirror.style, {
            position: 'absolute',
            visibility: 'hidden',
            pointerEvents: 'none',
            left: '-100000px',
            top: '0',
            boxSizing: 'border-box',
            width: `${node.clientWidth}px`,
            whiteSpace: 'pre-wrap',
            overflowWrap: 'break-word',
            font: style.font,
            lineHeight: style.lineHeight,
            letterSpacing: style.letterSpacing,
            padding: style.padding,
        });
        mirror.textContent = value.slice(0, index);
        const marker = document.createElement('span');
        marker.textContent =
            value.slice(index, index + query.length) || '\u00a0';
        mirror.append(marker);
        document.body.append(mirror);
        node.scrollTop = Math.max(0, marker.offsetTop - node.clientHeight / 3);
        mirror.remove();

        setFound(
            t(
                `Match at Unicode character ${Array.from(value.slice(0, index)).length + 1}.`,
                `Ocorrência no caractere Unicode ${Array.from(value.slice(0, index)).length + 1}.`,
            ),
        );
    }
    return (
        <>
            <div className="space-y-3" role="group" aria-label={label}>
                {!fullscreen && editor(false)}
            </div>
            <Dialog open={fullscreen} onOpenChange={setFullscreen}>
                <DialogContent
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        requestAnimationFrame(() =>
                            expandTrigger.current?.focus(),
                        );
                    }}
                    className="flex h-[100dvh] !max-w-full flex-col rounded-none p-4 sm:p-6"
                >
                    <DialogHeader>
                        <DialogTitle>{label}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'Complete source text. Changes remain in the parent draft and autosave status; closing this view does not publish anything.',
                                'Texto fonte completo. As mudanças seguem no rascunho e seu estado de salvamento; fechar esta tela não publica nada.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {editor(true)}
                </DialogContent>
            </Dialog>
        </>
    );
}
