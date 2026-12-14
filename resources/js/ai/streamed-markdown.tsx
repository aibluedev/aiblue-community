import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import SafeMarkdown from './markdown';
import { StreamPresentation } from './stream-presentation';

const motionQuery = '(prefers-reduced-motion: reduce)';
const subscribe = (changed: () => void) => {
    const query = window.matchMedia(motionQuery);
    query.addEventListener('change', changed);
    return () => query.removeEventListener('change', changed);
};
const reducedSnapshot = () => window.matchMedia(motionQuery).matches;
/** Receipts/errors/Stop remain outside this presentation buffer. Terminal text flushes immediately. */
export default function StreamedMarkdown({
    text,
    active,
}: {
    text: string;
    active: boolean;
}) {
    const [visible, setVisible] = useState(text);
    const presentation = useRef<StreamPresentation | null>(null);
    const reduced = useSyncExternalStore(
        subscribe,
        reducedSnapshot,
        () => true,
    );
    useEffect(() => {
        const buffer = (presentation.current ??= new StreamPresentation(
            text,
            performance.now(),
        ));
        buffer.receive(text, performance.now(), !active || reduced);
        let frame = 0;
        const tick = (now: number) => {
            setVisible(buffer.advance(now));
            if (buffer.pending()) frame = requestAnimationFrame(tick);
        };
        if (active && !reduced) frame = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(frame);
    }, [text, active, reduced]);
    return (
        <SafeMarkdown assistant>
            {!active || reduced || !text.startsWith(visible) ? text : visible}
        </SafeMarkdown>
    );
}
