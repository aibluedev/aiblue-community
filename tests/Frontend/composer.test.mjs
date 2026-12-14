import { test } from 'node:test';
import assert from 'node:assert/strict';
import { shouldSendOnEnter } from '../../resources/js/ai/composer-behavior.ts';
const enter = {
    key: 'Enter',
    shiftKey: false,
    isComposing: false,
    keyCode: 13,
};
await test('desktop Enter sends; Shift+Enter and mobile Enter keep newlines', () => {
    assert.equal(shouldSendOnEnter(enter, true, false), true);
    assert.equal(
        shouldSendOnEnter({ ...enter, shiftKey: true }, true, false),
        false,
    );
    assert.equal(shouldSendOnEnter(enter, false, false), false);
});
await test('IME composition, legacy composition code and open overlays never submit', () => {
    assert.equal(
        shouldSendOnEnter({ ...enter, isComposing: true }, true, false),
        false,
    );
    assert.equal(
        shouldSendOnEnter({ ...enter, keyCode: 229 }, true, false),
        false,
    );
    assert.equal(shouldSendOnEnter(enter, true, true), false);
    assert.equal(
        shouldSendOnEnter({ ...enter, key: 'Escape' }, true, false),
        false,
    );
});
