/** Test-only monotonic timings. Two animation frames are a visibility proxy, not proof of compositor paint. */
export type PresentationTimes = {
    action_to_first_dom_ms: number | null;
    delivery_to_first_dom_ms: number | null;
    delivery_to_visible_frame_ms: number | null;
    terminal_to_complete_frame_ms: number | null;
};
export type ProbeEnvironment = {
    now: () => number;
    frame: (callback: () => void) => number;
    cancelFrame: (id: number) => void;
    observe: (changed: () => void) => () => void;
    visible: () => boolean;
    hasText: () => boolean;
    complete: () => boolean;
    later: (callback: () => void, ms: number) => number;
    cancelLater: (id: number) => void;
};
export function measurePresentation(
    env: ProbeEnvironment,
    finished: (result: {
        status: 'complete' | 'timeout' | 'cancelled';
        times: PresentationTimes;
    }) => void,
) {
    const started = env.now();
    let delivered: number | null = null;
    let terminal: number | null = null;
    let settled = false;
    let firstPending = false;
    let completePending = false;
    const frames = new Set<number>();
    const times: PresentationTimes = {
        action_to_first_dom_ms: null,
        delivery_to_first_dom_ms: null,
        delivery_to_visible_frame_ms: null,
        terminal_to_complete_frame_ms: null,
    };
    const elapsed = (from: number) =>
        Math.max(0, Math.round((env.now() - from) * 100) / 100);
    const twoFrames = (callback: () => void) => {
        const frame = (run: () => void) => {
            const id = env.frame(() => {
                frames.delete(id);
                if (!settled) run();
            });
            frames.add(id);
        };
        frame(() => frame(callback));
    };
    const settle = (status: 'complete' | 'timeout' | 'cancelled') => {
        if (settled) return;
        settled = true;
        stop();
        env.cancelLater(deadline);
        frames.forEach((id) => env.cancelFrame(id));
        frames.clear();
        finished({ status, times: { ...times } });
    };
    const changed = () => {
        if (settled || delivered === null) return;
        if (times.action_to_first_dom_ms === null && env.hasText()) {
            times.action_to_first_dom_ms = elapsed(started);
            times.delivery_to_first_dom_ms = elapsed(delivered);
        }
        if (
            !firstPending &&
            times.delivery_to_visible_frame_ms === null &&
            env.hasText() &&
            env.visible()
        ) {
            firstPending = true;
            twoFrames(() => {
                firstPending = false;
                if (env.hasText() && env.visible()) {
                    times.delivery_to_visible_frame_ms = elapsed(delivered!);
                    changed();
                }
            });
        }
        if (
            !completePending &&
            terminal !== null &&
            env.complete() &&
            env.visible()
        ) {
            completePending = true;
            twoFrames(() => {
                completePending = false;
                if (
                    env.complete() &&
                    env.visible() &&
                    times.delivery_to_visible_frame_ms !== null
                ) {
                    times.terminal_to_complete_frame_ms = elapsed(terminal!);
                    settle('complete');
                }
            });
        }
    };
    const stop = env.observe(changed);
    const deadline = env.later(() => settle('timeout'), 5000);
    return {
        delivered: () => {
            if (!settled && delivered === null) {
                delivered = env.now();
                changed();
            }
        },
        terminal: () => {
            if (!settled && terminal === null) {
                terminal = env.now();
                changed();
            }
        },
        cancel: () => settle('cancelled'),
    };
}
