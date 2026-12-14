import { useT } from '@/platform/i18n';
import { useRef, useState } from 'react';
import { Check, Copy } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export default function CopyMessage({
    content,
    user = false,
    loadContent,
}: {
    content: string;
    pt: boolean;
    user?: boolean;
    loadContent?: () => Promise<string>;
}) {
    const translateUi = useT();
    const guard = useRef(false);
    const [busy, setBusy] = useState(false);
    const [manual, setManual] = useState<{
        source: string;
        text: string;
    } | null>(null);
    const [status, setStatus] = useState<'copied' | 'failed' | null>(null);
    const label = user
        ? translateUi('Copy your message', 'Copiar sua mensagem')
        : translateUi('Copy response', 'Copiar resposta');
    return (
        <div className="flex min-w-0 flex-wrap items-center gap-2">
            <Tooltip>
                <TooltipTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-8 shrink-0 text-muted-foreground"
                        aria-label={label}
                        disabled={busy}
                        onClick={() => {
                            if (guard.current) return;
                            guard.current = true;
                            setBusy(true);
                            setStatus(null);
                            setManual(null);
                            void (async () => {
                                let authorizedText: string | null = null;
                                try {
                                    authorizedText = loadContent
                                        ? await loadContent()
                                        : content;
                                    await navigator.clipboard.writeText(
                                        authorizedText,
                                    );
                                    setStatus('copied');
                                } catch {
                                    if (authorizedText !== null) {
                                        setManual({
                                            source: content,
                                            text: authorizedText,
                                        });
                                    }
                                    setStatus('failed');
                                } finally {
                                    guard.current = false;
                                    setBusy(false);
                                }
                            })();
                        }}
                    >
                        {status === 'copied' ? (
                            <Check aria-hidden="true" className="size-3.5" />
                        ) : (
                            <Copy aria-hidden="true" className="size-3.5" />
                        )}
                    </Button>
                </TooltipTrigger>
                <TooltipContent>{label}</TooltipContent>
            </Tooltip>
            {manual && manual.source === content && (
                <textarea
                    aria-label={label}
                    readOnly
                    value={manual.text}
                    rows={6}
                    className="max-h-64 w-full min-w-0 basis-full rounded-md border bg-background p-2 text-sm"
                    onFocus={(event) => event.currentTarget.select()}
                />
            )}
            {status && (
                <span
                    role={status === 'failed' ? 'alert' : 'status'}
                    className={status === 'copied' ? 'sr-only' : 'text-xs'}
                >
                    {status === 'copied'
                        ? translateUi('Copied.', 'Copiado.')
                        : manual && manual.source === content
                          ? translateUi(
                                'Copy failed. Select the text to copy.',
                                'Não foi possível copiar. Selecione o texto para copiar.',
                            )
                          : translateUi(
                                'Copy failed.',
                                'Não foi possível copiar.',
                            )}
                </span>
            )}
        </div>
    );
}
