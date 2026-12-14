import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    optionalTrackingAllowed,
    startOptionalTracking,
} from '../../resources/js/privacy/tracking-consent.ts';

const state = {
    version: 'SIMULATED-v1',
    choice_current: true,
    choices: { affiliates: true },
    purposes: { affiliates: {} },
    banner_enabled: true,
};
await test('optional integration produces no synthetic network/storage effects before a current affirmative choice', () => {
    const requests = [];
    const storage = new Map();
    const start = () => {
        requests.push('SIMULATED local tracking endpoint');
        storage.set('SIMULATED', 'on');
        return () => storage.delete('SIMULATED');
    };
    for (const s of [
        null,
        undefined,
        { ...state, choice_current: false },
        { ...state, choices: { affiliates: false } },
        { ...state, version: null },
        { ...state, purposes: {} },
    ]) {
        const cleanup = startOptionalTracking(s, 'affiliates', start);
        cleanup();
    }
    assert.equal(requests.length, 0);
    assert.equal(storage.size, 0);
    const cleanup = startOptionalTracking(state, 'affiliates', start);
    assert.equal(requests.length, 1);
    assert.equal(storage.size, 1);
    cleanup();
    cleanup();
    assert.equal(storage.size, 0);
});
await test('banner disable never grants tracking and a new purpose cannot borrow another purpose consent', () => {
    assert.equal(
        optionalTrackingAllowed(
            { ...state, banner_enabled: false, choices: {} },
            'affiliates',
        ),
        false,
    );
    assert.equal(optionalTrackingAllowed(state, 'analytics'), false);
    assert.equal(
        optionalTrackingAllowed(
            { ...state, choices: { affiliates: 'true' } },
            'affiliates',
        ),
        false,
    );
    assert.equal(
        optionalTrackingAllowed(
            { ...state, banner_enabled: false },
            'affiliates',
        ),
        true,
    ); // Only a still-valid explicit choice, not the banner state.
});
