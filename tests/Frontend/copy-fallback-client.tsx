import { useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import CopyMessage from '../../resources/js/ai/copy-message';
import { TooltipProvider } from '../../resources/js/components/ui/tooltip';
import table from './fixtures/rich-response/valid/table.json?raw';
import projection from './fixtures/rich-response/expected-text/table.md?raw';
import '../../resources/css/app.css';

if (
    !import.meta.env.DEV ||
    !['localhost', '127.0.0.1', '[::1]'].includes(location.hostname)
) {
    throw new Error('local_development_fixture_only');
}
const wire = `\`\`\`aiblue-rich\n${table}\n\`\`\``;
const authorizedFixtureText = `${projection}\n\nSources\n- Original public table fixture (synthetic callback; not server authorization)\n`;
function Fixture() {
    const [mode, setMode] = useState<'denied' | 'missing' | 'success'>(
        'denied',
    );
    const [allowed, setAllowed] = useState(true);
    const [reads, setReads] = useState(0);
    const [writes, setWrites] = useState(0);
    const [lastWrite, setLastWrite] = useState('');
    useEffect(() => {
        const descriptor = Object.getOwnPropertyDescriptor(
            navigator,
            'clipboard',
        );
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value:
                mode === 'missing'
                    ? undefined
                    : {
                          writeText: async (text: string) => {
                              setWrites((n) => n + 1);
                              if (mode === 'denied') {
                                  throw new DOMException(
                                      'Synthetic denial',
                                      'NotAllowedError',
                                  );
                              }
                              setLastWrite(text);
                          },
                      },
        });
        return () => {
            if (descriptor)
                Object.defineProperty(navigator, 'clipboard', descriptor);
            else Reflect.deleteProperty(navigator, 'clipboard');
        };
    }, [mode]);
    const resolve = useCallback(async () => {
        setReads((n) => n + 1);
        if (!allowed) throw new Error('synthetic_projection_denial');
        return authorizedFixtureText;
    }, [allowed]);
    return (
        <main className="mx-auto max-w-xl min-w-0 space-y-4 p-4">
            <h1>Copy fallback — local synthetic fixture</h1>
            <p>
                No HTTP, provider, order or entitlement operation. The resolver
                is a controlled callback, not proof of server authorization.
            </p>
            <label className="block">
                Clipboard fixture mode
                <select
                    aria-label="Clipboard fixture mode"
                    value={mode}
                    onChange={(e) => setMode(e.target.value as typeof mode)}
                    className="ms-2 rounded border bg-background p-2"
                >
                    <option value="denied">Denied</option>
                    <option value="missing">Missing API</option>
                    <option value="success">Success</option>
                </select>
            </label>
            <label className="flex items-center gap-2">
                <input
                    type="checkbox"
                    checked={allowed}
                    onChange={(e) => setAllowed(e.target.checked)}
                />
                Allow synthetic projection resolver
            </label>
            <output className="block" data-testid="copy-fixture-counts">
                Projection callbacks: {reads}; clipboard attempts: {writes};
                successful text bytes:{' '}
                {new TextEncoder().encode(lastWrite).length}
            </output>
            <section
                aria-label="Actual CopyMessage component"
                className="min-w-0 rounded border p-4"
            >
                <CopyMessage content={wire} pt={false} loadContent={resolve} />
            </section>
            <p>
                Expected readable value: original public table projection, then
                the clearly synthetic Sources footer. Raw wire and exceptions
                must never appear in the manual field.
            </p>
        </main>
    );
}
const root = document.getElementById('root');
if (!root) throw new Error('fixture_root_missing');
createRoot(root).render(
    <TooltipProvider>
        <Fixture />
    </TooltipProvider>,
);
