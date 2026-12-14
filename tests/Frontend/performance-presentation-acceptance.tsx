import { createInertiaApp } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { flushSync } from 'react-dom';
import StreamedMarkdown from '../../resources/js/ai/streamed-markdown';
import {
    measurePresentation,
    type PresentationTimes,
} from './presentation-measurement';

// No production route, server instrumentation, credential, generation or transport hook.
if (
    !(import.meta as ImportMeta & { env?: { DEV?: boolean } }).env?.DEV ||
    !['localhost', '127.0.0.1', '[::1]'].includes(location.hostname)
) {
    throw new Error('local_development_fixture_only');
}
const chunks = [
    'Local presentation fixture. ',
    'This original static text exercises the existing Markdown component. ',
    '**No provider request is performed.** ',
    'The final response remains readable and its complete content is retained.',
];
const expectedText = chunks.join('').replaceAll('**', '');
const maxSamples = 3;
type Sample = { sample: number; status: string; times: PresentationTimes };
function Fixture() {
    const [text, setText] = useState('');
    const [active, setActive] = useState(false);
    const [running, setRunning] = useState(false);
    const [samples, setSamples] = useState<Sample[]>([]);
    const target = useRef<HTMLDivElement>(null);
    const current = useRef<ReturnType<typeof measurePresentation> | null>(null);
    const timers = useRef<number[]>([]);
    useEffect(
        () => () => {
            current.current?.cancel();
            timers.current.forEach((id) => window.clearTimeout(id));
        },
        [],
    );
    const start = () => {
        if (running || samples.length >= maxSamples || !target.current) return;
        timers.current.forEach((id) => window.clearTimeout(id));
        timers.current = [];
        flushSync(() => {
            setText('');
            setActive(true);
            setRunning(true);
        });
        const element = target.current;
        current.current = measurePresentation(
            {
                now: () => performance.now(),
                frame: (callback) => window.requestAnimationFrame(callback),
                cancelFrame: (id) => window.cancelAnimationFrame(id),
                observe: (changed) => {
                    const observer = new MutationObserver(changed);
                    observer.observe(element, {
                        childList: true,
                        characterData: true,
                        subtree: true,
                    });
                    return () => observer.disconnect();
                },
                visible: () =>
                    document.visibilityState === 'visible' &&
                    element.getBoundingClientRect().height > 0,
                hasText: () => Boolean(element.textContent?.trim()),
                complete: () => element.textContent?.trim() === expectedText,
                later: (callback, delay) => window.setTimeout(callback, delay),
                cancelLater: (id) => window.clearTimeout(id),
            },
            (result) => {
                timers.current.forEach((id) => window.clearTimeout(id));
                timers.current = [];
                setSamples((old) => [
                    ...old,
                    { sample: old.length + 1, ...result },
                ]);
                setRunning(false);
            },
        );
        // Fixed local delivery schedule. These delays are NOT server/provider/polling measurements.
        let delivered = '';
        chunks.forEach((chunk, index) => {
            timers.current.push(
                window.setTimeout(
                    () => {
                        delivered += chunk;
                        current.current?.delivered();
                        setText(delivered);
                    },
                    40 + index * 80,
                ),
            );
        });
        timers.current.push(
            window.setTimeout(() => {
                current.current?.terminal();
                setActive(false);
            }, 360),
        );
    };
    const receipt = {
        schema: 'aiblue.performance.controlled-presentation.v1',
        classification: 'controlled_local_presentation',
        component: 'resources/js/ai/streamed-markdown.tsx',
        workload: {
            id: 'original-static-markdown-4-deliveries',
            characters: chunks.join('').length,
            deliveries: chunks.length,
            schedule_ms: [40, 120, 200, 280],
            terminal_ms: 360,
        },
        environment: {
            mode: 'development',
            viewport: { width: innerWidth, height: innerHeight },
            reduced_motion: matchMedia('(prefers-reduced-motion: reduce)')
                .matches,
            document_visibility: document.visibilityState,
        },
        independent_spans: {
            provider_first_text_ms: null,
            server_commit_to_browser_ms: null,
            platform_submit_to_visible_ms: null,
            polling_latency_ms: null,
        },
        external_provider_requests: 0,
        generation_requests: 0,
        samples,
        limits: { maximum_samples: maxSamples, timeout_ms: 5000 },
        notes: [
            'Frame timings are a two-requestAnimationFrame visibility proxy, not a compositor paint metric.',
            'Local controlled delivery does not measure provider latency, platform submission, network polling or production speed.',
            'No cookies, session data, response contents, browser resource URLs or provider usage are exported.',
            'Record exact source binding from PERFORMANCE-PRESENTATION-SOURCE.json alongside this output.',
        ],
    };
    return (
        <main>
            <h1>Controlled local response presentation</h1>
            <p>
                Existing StreamedMarkdown, original static text, no provider or
                authenticated transaction.
            </p>
            <p>
                Keep this tab visible. Three manual samples maximum. Reload
                creates a separate session; do not label it a cold application
                load.
            </p>
            <button
                type="button"
                onClick={start}
                disabled={running || samples.length >= maxSamples}
            >
                {running ? 'Measuring…' : 'Measure one controlled sample'}
            </button>
            <div
                ref={target}
                className="response-target"
                aria-label="Controlled response"
            >
                <StreamedMarkdown text={text} active={active} />
            </div>
            <p role="status">
                {running
                    ? 'Controlled deliveries in progress.'
                    : `${samples.length} of ${maxSamples} samples retained.`}
            </p>
            <pre id="presentation-measurement-result">
                {JSON.stringify(receipt, null, 2)}
            </pre>
        </main>
    );
}
// Synthetic page context supplies the real component's ordinary typography hook; it grants no app access.
const page: Page = {
    component: 'ControlledPresentationFixture',
    url: location.pathname,
    version: null,
    props: { auth: { user: null }, errors: {} },
    rescuedProps: [],
    flash: {},
    rememberedState: {},
};
void createInertiaApp({
    id: 'performance-presentation-acceptance',
    page,
    resolve: () => Fixture,
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
    progress: false,
});
