import { useUiText } from '@/platform/ui-localization';
import { Children, isValidElement, useState, type ReactNode } from 'react';
import { Check, Copy } from 'lucide-react';
import { Button } from '@/components/ui/button';
function codeText(value: ReactNode): string {
    let text = '';
    Children.forEach(value, (node) => {
        if (typeof node === 'string' || typeof node === 'number')
            text += String(node);
        else if (isValidElement<{ children?: ReactNode }>(node))
            text += codeText(node.props.children);
    });
    return text;
}
export default function CodeBlock({ children }: { children: ReactNode }) {
    const translateUi = useUiText();
    const [status, setStatus] = useState<'copied' | 'failed' | null>(null);
    return (
        <div className="my-4 overflow-hidden rounded-xl border">
            <div className="flex justify-end border-b bg-muted/50 px-2 py-1">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={async () => {
                        try {
                            await navigator.clipboard.writeText(
                                codeText(children),
                            );
                            setStatus('copied');
                        } catch {
                            setStatus('failed');
                        }
                    }}
                >
                    {status === 'copied' ? <Check /> : <Copy />}
                    {translateUi('Copy code', 'Copiar código')}
                </Button>
            </div>
            <pre className="!m-0 !rounded-none !border-0">{children}</pre>
            {status && (
                <p
                    role="status"
                    className="px-3 py-1 text-xs text-muted-foreground"
                >
                    {status === 'copied'
                        ? translateUi('Code copied', 'Código copiado')
                        : translateUi(
                              'Could not copy. Select the code and copy it manually.',
                              'Não foi possível copiar. Selecione o código e copie manualmente.',
                          )}
                </p>
            )}
        </div>
    );
}
