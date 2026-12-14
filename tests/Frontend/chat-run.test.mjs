import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    chatMessages,
    isGenerating,
    isInterrupted,
    isStopped,
} from '../../resources/js/ai/chat-run-behavior.ts';
await test('Stop is available before text and stopped uncertainty is distinct from failure', () => {
    for (const state of ['queued', 'running', 'cancelling'])
        assert.equal(isGenerating({ state }), true);
    assert.equal(
        isGenerating({ state: 'reconciling', cancel_requested: true }),
        false,
    );
    assert.equal(
        isStopped({ state: 'reconciling', cancel_requested: true }),
        true,
    );
    assert.equal(isStopped({ state: 'failed' }), false);
    assert.equal(isStopped({ state: 'completed' }), false);
});

await test('An interrupted answer stays by its question when the next answer arrives', () => {
    const messages = [
        { id: 'q1', role: 'user', run_id: 'r1', content: 'First question' },
        { id: 'q2', role: 'user', run_id: 'r2', content: 'Follow-up' },
        {
            id: 'a2',
            role: 'assistant',
            run_id: 'r2',
            content: 'Full second answer',
        },
    ];
    const runs = [
        { id: 'r1', state: 'reconciling', output: 'Saved first fragment' },
        { id: 'r2', state: 'completed', output: 'Full second answer' },
    ];
    const displayed = chatMessages(messages, runs);
    assert.equal(isGenerating(runs[0]), false);
    assert.deepEqual(
        displayed.map((message) => message.id),
        ['q1', 'partial-r1', 'q2', 'a2'],
    );
    assert.equal(displayed[1].content, 'Saved first fragment');
    assert.equal(displayed[1].partial, true);
    const saved = {
        id: 'a1',
        role: 'assistant',
        run_id: 'r1',
        content: 'Saved first fragment',
    };
    assert.deepEqual(
        chatMessages([messages[0], saved, ...messages.slice(1)], runs).map(
            (message) => message.id,
        ),
        ['q1', 'a1', 'q2', 'a2'],
    );
});

await test('Accounting settlement cannot complete, reorder or hide a partial reply', () => {
    const run = {
        id: 'r1',
        state: 'failed',
        error_code: 'operator_resolved_unknown_outcome',
        output: 'still incomplete',
    };
    const messages = [
        { id: 'q1', role: 'user', run_id: 'r1', content: 'First question' },
    ];
    assert.equal(isInterrupted(run), true);
    assert.equal(chatMessages(messages, [run])[1].partial, true);
    assert.equal(isInterrupted({ ...run, cancel_requested: true }), false);
});
