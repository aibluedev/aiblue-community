import { test } from 'node:test';
import assert from 'node:assert/strict';
import { measurePresentation } from './presentation-measurement.ts';
function fixture() {
    let clock = 0,
        text = false,
        complete = false,
        visible = true,
        next = 0,
        notify = () => {};
    const frames = new Map(),
        timers = new Map(),
        results = [];
    const probe = measurePresentation(
        {
            now: () => clock,
            frame: (callback) => {
                frames.set(++next, callback);
                return next;
            },
            cancelFrame: (id) => frames.delete(id),
            observe: (changed) => {
                notify = changed;
                return () => {
                    notify = () => {};
                };
            },
            hasText: () => text,
            complete: () => complete,
            visible: () => visible,
            later: (callback, ms) => {
                timers.set(++next, { callback, at: clock + ms });
                return next;
            },
            cancelLater: (id) => timers.delete(id),
        },
        (result) => results.push(result),
    );
    return {
        probe,
        results,
        frames,
        timers,
        advance: (ms) => {
            clock += ms;
            for (const [id, timer] of timers)
                if (timer.at <= clock) {
                    timers.delete(id);
                    timer.callback();
                }
        },
        mutate: (done = false) => {
            text = true;
            complete = done;
            notify();
        },
        visibility: (value) => {
            visible = value;
        },
        frame: () => {
            clock += 16;
            const ready = [...frames.values()];
            frames.clear();
            ready.forEach((cb) => cb());
        },
    };
}
await test('first DOM, visible frames and terminal flush remain distinct monotonic spans', () => {
    const f = fixture();
    f.advance(40);
    f.probe.delivered();
    f.advance(4);
    f.mutate();
    f.frame();
    f.frame();
    f.advance(100);
    f.probe.terminal();
    f.advance(3);
    f.mutate(true);
    f.frame();
    f.frame();
    assert.deepEqual(f.results, [
        {
            status: 'complete',
            times: {
                action_to_first_dom_ms: 44,
                delivery_to_first_dom_ms: 4,
                delivery_to_visible_frame_ms: 36,
                terminal_to_complete_frame_ms: 35,
            },
        },
    ]);
    assert.equal(f.frames.size + f.timers.size, 0);
});
await test('hidden content cannot claim a visible frame and times out without a paint claim', () => {
    const f = fixture();
    f.visibility(false);
    f.probe.delivered();
    f.probe.terminal();
    f.mutate(true);
    f.advance(5000);
    assert.equal(f.results[0].status, 'timeout');
    assert.equal(f.results[0].times.delivery_to_visible_frame_ms, null);
    assert.equal(f.results[0].times.terminal_to_complete_frame_ms, null);
});
await test('completion before first visible frames is admitted only after visibility is observed', () => {
    const f = fixture();
    f.probe.delivered();
    f.probe.terminal();
    f.mutate(true);
    f.frame();
    assert.equal(f.results.length, 0);
    f.frame();
    assert.equal(f.results[0].status, 'complete');
});
await test('cancellation clears callbacks, never invokes a completed result twice', () => {
    const f = fixture();
    f.probe.delivered();
    f.mutate();
    f.probe.cancel();
    f.frame();
    f.probe.cancel();
    assert.equal(f.results.length, 1);
    assert.equal(f.results[0].status, 'cancelled');
    assert.equal(f.frames.size + f.timers.size, 0);
});
await test('no text or delivery cannot fabricate a timing, and timeout remains bounded', () => {
    const f = fixture();
    f.mutate(true);
    f.advance(5000);
    assert.equal(f.results[0].status, 'timeout');
    assert.ok(
        Object.values(f.results[0].times).every((value) => value === null),
    );
});
