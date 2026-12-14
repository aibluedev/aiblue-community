import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    historyIsOpen,
    historyPreferenceKey,
    recentConversations,
} from '../../resources/js/ai/history-presentation.ts';

await test('history preference is actor, tenant, workspace and project scoped', () => {
    const key = historyPreferenceKey(1, 'tenant-a', 'workspace-a', 'project-a');
    for (const args of [
        [2, 'tenant-a', 'workspace-a', 'project-a'],
        [1, 'tenant-b', 'workspace-a', 'project-a'],
        [1, 'tenant-a', 'workspace-b', 'project-a'],
        [1, 'tenant-a', 'workspace-a', 'project-b'],
    ]) {
        assert.notEqual(key, historyPreferenceKey(...args));
    }
});

await test('search expands a collapsed history without changing its saved preference', () => {
    assert.equal(historyIsOpen(false, 'report'), true);
    assert.equal(historyIsOpen(false, ''), false);
    assert.equal(historyIsOpen(true, ''), true);
});

await test('recent presentation retains an older active conversation without changing the full collection', () => {
    const items = Array.from({ length: 20 }, (_, n) => ({
        id: String(n),
        title: `Conversation ${n}`,
        pinned: n === 0,
    }));
    const active = items[18];
    const recent = recentConversations(items, active);
    assert.equal(recent.length, 7);
    assert.equal(recent[0].pinned, true);
    assert.equal(recent.at(-1).id, active.id);
    assert.equal(items.length, 20);
    assert.equal(recentConversations(items, items[0]).length, 6);
});
