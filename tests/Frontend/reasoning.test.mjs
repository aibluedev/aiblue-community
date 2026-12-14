import { test } from 'node:test';
import assert from 'node:assert/strict';
import { modelReasoningPreference } from '../../resources/js/ai/reasoning-selection.ts';

void test('model switch uses only the destination model preference; incompatible preference visibly falls back to omission', () => {
    assert.equal(
        modelReasoningPreference('none', { default: {}, low: {} }),
        'default',
    );
    assert.equal(
        modelReasoningPreference('adaptive_low', { default: {}, low: {} }),
        'default',
    );
    assert.equal(
        modelReasoningPreference('low', { default: {}, low: {} }),
        'low',
    );
    assert.equal(
        modelReasoningPreference(undefined, { default: {}, high: {} }),
        'default',
    );
    assert.equal(
        modelReasoningPreference('toString', { default: {} }),
        'default',
    );
});
