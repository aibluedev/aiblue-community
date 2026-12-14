import { Component, lazy, Suspense, type ReactNode } from 'react';
import type { RichBlock } from '../../../lib/rich-response/parse';
import { richText } from '../../../lib/rich-response/projection';

const NativeView = lazy(() => import('./view'));
class LocalFallback extends Component<
    { fallback: ReactNode; children: ReactNode },
    { failed: boolean }
> {
    state = { failed: false };
    static getDerivedStateFromError() {
        return { failed: true };
    }
    render() {
        return this.state.failed ? this.props.fallback : this.props.children;
    }
}

/** Local import/render failure has one inert text path and never calls a provider. */
export default function RichPresentation({
    block,
    locale,
    markdown,
}: {
    block: RichBlock;
    locale: string;
    markdown: (value: string) => ReactNode;
}) {
    const fallback = (
        <pre className="font-sans text-sm break-words whitespace-pre-wrap">
            {richText(
                block,
                locale.startsWith('pt')
                    ? 'Indisponível'
                    : locale.startsWith('es')
                      ? 'No disponible'
                      : 'Unavailable',
            )}
        </pre>
    );
    return (
        <LocalFallback fallback={fallback}>
            <Suspense fallback={fallback}>
                <NativeView block={block} locale={locale} markdown={markdown} />
            </Suspense>
        </LocalFallback>
    );
}
