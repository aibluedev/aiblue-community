import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import RichPresentation from '../../resources/js/components/chat/rich-response/presentation';
import { validateRichPayload } from '../../resources/js/lib/rich-response/parse';
import FailingPresentation, {
    rejectOptionalRenderer,
} from './.rich-client-generated/presentation.js';
import table from './fixtures/rich-response/valid/table.json';

// This page is test-only, synthetic and local. It cannot run on a production origin.
if (
    !(import.meta as ImportMeta & { env?: { DEV?: boolean } }).env?.DEV ||
    !['localhost', '127.0.0.1', '[::1]'].includes(location.hostname)
) {
    throw new Error('local_development_fixture_only');
}
const checked = validateRichPayload(JSON.stringify(table));
if (!checked.ok) throw new Error('existing_original_fixture_required');
const block = checked.block;

function Fixture() {
    const [requested, setRequested] = useState(false);
    const [interactions, setInteractions] = useState(0);
    return (
        <>
            <h1>Local client import-failure acceptance</h1>
            <p>
                This is an original synthetic test fixture, not a model response
                or an application transaction.
            </p>
            <section id="rich-client-baseline">
                <h2>Unmodified production component</h2>
                <RichPresentation
                    block={block}
                    locale="en"
                    markdown={(body) => body}
                />
            </section>
            <section id="rich-client-failure">
                <h2>Same component, controlled optional loader</h2>
                <p>Ordinary content before remains visible.</p>
                <FailingPresentation
                    block={block}
                    locale="en"
                    markdown={(body: string) => body}
                />
                <p>Ordinary content after remains visible.</p>
            </section>
            <button
                type="button"
                disabled={requested}
                onClick={() => {
                    setRequested(true);
                    rejectOptionalRenderer();
                }}
            >
                Reject optional renderer
            </button>
            <button
                type="button"
                onClick={() => setInteractions((value) => value + 1)}
            >
                Check shell remains interactive
            </button>
            <p role="status">
                {requested
                    ? 'Controlled rejection requested.'
                    : 'Optional renderer intentionally pending.'}{' '}
                Shell interactions: {interactions}.
            </p>
            <p>
                Acceptance requires the baseline native table and complete
                readable fallback to remain visible after rejection, followed by
                a successful shell interaction. No provider, mutation, payment,
                license or receipt is created.
            </p>
        </>
    );
}

createRoot(document.getElementById('rich-client-acceptance')!).render(
    <Fixture />,
);
