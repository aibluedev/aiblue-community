import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    CANVAS_SPLIT_MIN,
    SIDEBAR_DEFAULT,
    clampWidth,
    storedWidth,
    sidebarBounds,
    canvasBounds,
    widthDelta,
    keyboardWidth,
} from '../../resources/js/lib/panel-width.ts';

await test('combined bounds keep Chat and Canvas usable across desktop widths, including the largest sidebar', () => {
    for (let viewport = CANVAS_SPLIT_MIN; viewport <= 3840; viewport += 17) {
        const sidebar = sidebarBounds(viewport, true);
        assert.ok(sidebar.max <= 400 && sidebar.min >= 224);
        const canvas = canvasBounds(viewport - sidebar.max);
        assert.ok(viewport - sidebar.max - canvas.max >= 360);
        assert.ok(canvas.max >= canvas.min && canvas.min >= 320);
        assert.equal(clampWidth(9999, canvas.min, canvas.max), canvas.max);
    }
});

await test('viewport clamps effective dimensions without destroying the saved desktop preference', () => {
    const preference = 900;
    const narrow = canvasBounds(800);
    assert.equal(clampWidth(preference, narrow.min, narrow.max), 440);
    const wide = canvasBounds(1600);
    assert.equal(clampWidth(preference, wide.min, wide.max), 900);
    for (const invalid of [
        null,
        '',
        'NaN',
        '-1',
        'Infinity',
        '4000',
        '{"project":"private"}',
        '300.1',
    ])
        assert.equal(storedWidth(invalid, SIDEBAR_DEFAULT), SIDEBAR_DEFAULT);
    assert.equal(storedWidth('340', SIDEBAR_DEFAULT), 340);
});

await test('pointer and keyboard direction match the anchored panel in LTR and RTL', () => {
    assert.equal(widthDelta(50, 'start', false), 50);
    assert.equal(widthDelta(50, 'end', false), -50);
    assert.equal(widthDelta(50, 'start', true), -50);
    assert.equal(widthDelta(50, 'end', true), 50);
    assert.equal(
        keyboardWidth('ArrowRight', 300, 224, 400, 256, 'start', false),
        308,
    );
    assert.equal(
        keyboardWidth('ArrowRight', 300, 224, 400, 256, 'start', true),
        292,
    );
    assert.equal(
        keyboardWidth('ArrowLeft', 380, 320, 600, 480, 'end', false, true),
        420,
    );
    assert.equal(keyboardWidth('Home', 380, 320, 400, 480, 'end', false), 400);
    assert.equal(keyboardWidth('End', 380, 320, 600, 480, 'end', false), 600);
    assert.equal(
        keyboardWidth('ArrowLeft', 224, 224, 400, 256, 'start', false),
        224,
    );
    assert.equal(
        keyboardWidth('Tab', 300, 224, 400, 256, 'start', false),
        null,
    );
});
