import { test } from 'node:test';
import { compileFunction } from 'node:vm';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
import { measurePresentation } from './presentation-measurement.ts';

// Read the actual browser adapter. The previous generic-clock tests never exercised
// Window receiver checks; do not substitute another handwritten adapter here.
const source = ts.createSourceFile(
    'performance-presentation-acceptance.tsx',
    readFileSync(
        new URL('./performance-presentation-acceptance.tsx', import.meta.url),
        'utf8',
    ),
    ts.ScriptTarget.Latest,
    true,
    ts.ScriptKind.TSX,
);
let actualPorts;
function visit(node) {
    if (
        ts.isCallExpression(node) &&
        node.expression.getText(source) === 'measurePresentation'
    ) {
        assert.ok(ts.isObjectLiteralExpression(node.arguments[0]));
        actualPorts = new Map(
            node.arguments[0].properties
                .filter(ts.isPropertyAssignment)
                .map((property) => [
                    property.name.getText(source),
                    property.initializer.getText(source),
                ]),
        );
    }
    ts.forEachChild(node, visit);
}
visit(source);
assert.ok(actualPorts);
function fixture() {
    let now = 0,
        sequence = 0,
        notify = () => {},
        complete = false;
    const frames = new Map(),
        timers = new Map(),
        received = [],
        cancelled = [];
    const browser = {
        requestAnimationFrame(callback) {
            assert.equal(
                this,
                browser,
                'Window API requires its actual Window receiver',
            );
            frames.set(++sequence, callback);
            return sequence;
        },
        cancelAnimationFrame(id) {
            assert.equal(
                this,
                browser,
                'Window API requires its actual Window receiver',
            );
            cancelled.push(['frame', id]);
            frames.delete(id);
        },
        setTimeout(callback, delay) {
            assert.equal(
                this,
                browser,
                'Window API requires its actual Window receiver',
            );
            timers.set(++sequence, { callback, delay });
            return sequence;
        },
        clearTimeout(id) {
            assert.equal(
                this,
                browser,
                'Window API requires its actual Window receiver',
            );
            cancelled.push(['timer', id]);
            timers.delete(id);
        },
    };
    const port = (key) =>
        compileFunction(`"use strict"; return (${actualPorts.get(key)});`, [
            'window',
            'requestAnimationFrame',
            'cancelAnimationFrame',
            'clearTimeout',
        ])(
            browser,
            (callback) => browser.requestAnimationFrame(callback),
            // Pass bare mock functions so an unbound production call still fails its receiver check.
            Reflect.get(browser, 'cancelAnimationFrame'),
            Reflect.get(browser, 'clearTimeout'),
        );
    const probe = measurePresentation(
        {
            now: () => now,
            frame: port('frame'),
            cancelFrame: port('cancelFrame'),
            later: port('later'),
            cancelLater: port('cancelLater'),
            observe: (changed) => {
                notify = changed;
                return () => {
                    notify = () => {};
                };
            },
            visible: () => true,
            hasText: () => complete,
            complete: () => complete,
        },
        (result) => received.push(result),
    );
    return {
        probe,
        received,
        frames,
        timers,
        cancelled,
        complete: () => {
            complete = true;
            notify();
        },
        frame: () => {
            now += 16;
            const ready = [...frames.values()];
            frames.clear();
            ready.forEach((callback) => callback());
        },
        timeout: () => {
            now += 5000;
            [...timers.values()].forEach((timer) => timer.callback());
        },
    };
}
await test('actual adapter preserves Window receiver through successful settle', () => {
    const f = fixture();
    f.probe.delivered();
    f.probe.terminal();
    f.complete();
    f.frame();
    f.frame();
    assert.equal(f.received.length, 1);
    assert.equal(f.received[0].status, 'complete');
    assert.ok(f.cancelled.some(([kind]) => kind === 'timer'));
    assert.equal(f.frames.size + f.timers.size, 0);
});
await test('actual adapter preserves Window receiver cancelling pending frames', () => {
    const f = fixture();
    f.probe.delivered();
    f.complete();
    f.probe.cancel();
    assert.equal(f.received[0].status, 'cancelled');
    assert.ok(f.cancelled.some(([kind]) => kind === 'frame'));
    assert.equal(f.frames.size + f.timers.size, 0);
});
await test('actual adapter preserves Window receiver during bounded timeout', () => {
    const f = fixture();
    f.timeout();
    assert.equal(f.received[0].status, 'timeout');
    assert.equal(f.frames.size + f.timers.size, 0);
});
