import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ConversationRequests } from '../../resources/js/ai/conversation-requests.ts';

await test('a delayed old-project response cannot replace the current project, even when abort is ignored', async () => {
    const requests = new ConversationRequests();
    const received = [];
    let resolveOld;
    let oldSignal;
    const old = requests.load(
        (signal) => {
            oldSignal = signal;
            return new Promise((resolve) => {
                resolveOld = resolve;
            });
        },
        (value) => received.push(value),
        assert.fail,
    );
    await requests.load(
        async () => 'project-B-page-1',
        (value) => received.push(value),
        assert.fail,
    );
    resolveOld('project-A-private-list');
    await old;
    assert.equal(oldSignal.aborted, true);
    assert.deepEqual(received, ['project-B-page-1']);
});

await test('leaving a project invalidates both delayed success and failure callbacks', async () => {
    for (const failure of [false, true]) {
        const requests = new ConversationRequests();
        let finish;
        const pending = requests.load(
            () =>
                new Promise((resolve, reject) => {
                    finish = () =>
                        failure
                            ? reject(new Error('old project error'))
                            : resolve('old project');
                }),
            assert.fail,
            assert.fail,
        );
        requests.cancel();
        finish();
        await pending;
    }
});

await test('latest search/page response wins within the same project and all-chats scope', async () => {
    const requests = new ConversationRequests();
    const received = [];
    let finish;
    const old = requests.load(
        () =>
            new Promise((resolve) => {
                finish = resolve;
            }),
        (value) => received.push(value),
        assert.fail,
    );
    await requests.load(
        async () => 'project-search-page-2',
        (value) => received.push(value),
        assert.fail,
    );
    finish('all-chats-unfiltered-page-1');
    await old;
    assert.deepEqual(received, ['project-search-page-2']);
});

await test('cancelled memory pagination cannot append private records or overwrite a new filter error state', async () => {
    for (const failure of [false, true]) {
        const pages = new ConversationRequests();
        let finish;
        const visible = ['new-project-workspace-memory'];
        const pending = pages.load(
            () =>
                new Promise((resolve, reject) => {
                    finish = () =>
                        failure
                            ? reject(new Error('old personal page'))
                            : resolve(['old-project-personal-memory']);
                }),
            (records) => visible.push(...records),
            assert.fail,
        );
        // Same cancellation used when the component's project/filter changes.
        // The simulated transport deliberately ignores its aborted signal.
        pages.cancel();
        finish();
        await pending;
        assert.deepEqual(visible, ['new-project-workspace-memory']);
    }
});
