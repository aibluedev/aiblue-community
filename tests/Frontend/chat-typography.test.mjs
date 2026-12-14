import test from 'node:test';
import assert from 'node:assert/strict';
import {
    CHAT_TEXT_PRESETS,
    chatTextSize,
} from '../../resources/js/ai/chat-typography.ts';

void test('only the four bounded account presets reach styles', () => {
    assert.deepEqual(Object.keys(CHAT_TEXT_PRESETS), [
        'compact',
        'standard',
        'large',
        'extra-large',
    ]);
    for (const value of Object.keys(CHAT_TEXT_PRESETS))
        assert.equal(chatTextSize(value), value);
    for (const value of [
        null,
        undefined,
        '',
        'constructor',
        '__proto__',
        '20px',
        'LARGE',
        {},
        [],
    ])
        assert.equal(chatTextSize(value), 'standard');
});

void test('presets respect zoom and remain proportionally readable', () => {
    assert.deepEqual(CHAT_TEXT_PRESETS.standard, {
        fontSize: '0.875rem',
        lineHeight: 1.65,
    });
    let last = 0;
    for (const style of Object.values(CHAT_TEXT_PRESETS)) {
        assert.match(style.fontSize, /^0?\.?[0-9]+rem$|^1(?:\.[0-9]+)?rem$/);
        assert.ok(parseFloat(style.fontSize) > last);
        assert.ok(style.lineHeight >= 1.6);
        last = parseFloat(style.fontSize);
    }
});
