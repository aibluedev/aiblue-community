import test from 'node:test';
import assert from 'node:assert/strict';
import {
    formatMemoryExpiry,
    serializeMemoryExpiry,
} from '../../resources/js/ai/memory-datetime.ts';

void test('memory expiry uses local input time and preserves unchanged seconds on approval', () => {
    process.env.TZ = 'America/Sao_Paulo';
    const original = '2026-12-01T15:30:47+00:00';
    assert.equal(formatMemoryExpiry(original), '2026-12-01T12:30');
    assert.equal(serializeMemoryExpiry('2026-12-01T12:30', original), original);
    assert.equal(
        serializeMemoryExpiry('2026-12-01T13:30', original),
        '2026-12-01T16:30:00+00:00',
    );
    assert.equal(serializeMemoryExpiry('', original), null);
    assert.equal(formatMemoryExpiry(null), '');
    assert.throws(
        () => serializeMemoryExpiry('invalid', null),
        /invalid_memory_expiry/,
    );
});
