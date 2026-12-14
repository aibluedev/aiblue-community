import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';
import vm from 'node:vm';

const require = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES || import.meta.url,
);
const ts = require('typescript');
const load = (path, dependencies, globals = {}) => {
    const source = readFileSync(new URL(path, import.meta.url), 'utf8');
    const code = ts.transpileModule(source, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
    const exports = {};
    vm.runInNewContext(code, {
        exports,
        require: (id) => dependencies[id] ?? assert.fail(id),
        ...globals,
    });
    return exports;
};
const sizes = load('../../resources/js/ai/chat-typography.ts', {});

function harness() {
    const callbacks = new Map();
    const requests = [];
    let page = {
        props: { auth: { user: { id: 1, chat_text_size: 'standard' } } },
    };
    const router = {
        on(name, callback) {
            callbacks.set(name, callback);
            return () => callbacks.delete(name);
        },
        reload: () => assert.fail('Text size must not reload Inertia'),
        patch: () => assert.fail('Text size must not patch through Inertia'),
    };
    const hook = load(
        '../../resources/js/hooks/use-chat-typography.ts',
        {
            '@/ai/chat-typography': sizes,
            '@inertiajs/react': { router, usePage: () => page },
            react: {
                useSyncExternalStore: (_subscribe, getSnapshot) =>
                    getSnapshot(),
            },
        },
        {
            window: {},
            document: { cookie: 'unused=1; XSRF-TOKEN=synthetic%3D' },
            fetch: (url, options) =>
                new Promise((finish) =>
                    requests.push({ url, options, finish }),
                ),
        },
    );
    const dispatch = (event, account, size) => {
        page = {
            props: {
                auth: {
                    user:
                        account === null
                            ? null
                            : {
                                  id: account,
                                  chat_text_size: size,
                              },
                },
            },
        };
        callbacks.get(event)?.({ detail: { page, type: 'history' } });
    };
    const reply = (request, size) =>
        request.finish({
            ok: Boolean(size),
            json: async () => ({ chat_text_size: size }),
        });
    hook.initializeChatTypographyHistory();
    return { ...hook, dispatch, reply, requests, callbacks };
}

await test('a same-account history entry keeps the immediate saved preference without navigation', async () => {
    const h = harness();
    const save = h.useChatTypography().save('large');
    assert.equal(h.useChatTypography().size, 'large');
    assert.equal(h.useChatTypography().saving, true);
    await h.useChatTypography().save('compact');
    assert.equal(h.requests.length, 1);
    const [request] = h.requests;
    assert.equal(request.url, '/settings/appearance/chat-text-size');
    assert.equal(request.options.method, 'PATCH');
    assert.equal(request.options.redirect, 'error');
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.headers['X-XSRF-TOKEN'], 'synthetic=');
    assert.deepEqual(JSON.parse(request.options.body), {
        chat_text_size: 'large',
        expected_account_id: 1,
    });
    h.reply(request, 'large');
    await save;
    h.dispatch('navigate', 1, 'standard');
    assert.equal(h.useChatTypography().saving, false);
    assert.equal(h.useChatTypography().size, 'large');
    assert.equal(h.requests.length, 1);
});

await test('a rejected write restores the preceding size without a follow-up request', async () => {
    const h = harness();
    const save = h.useChatTypography().save('extra-large');
    assert.equal(h.useChatTypography().size, 'extra-large');
    h.reply(h.requests[0], null);
    await assert.rejects(save, /could not be saved/i);
    assert.equal(h.useChatTypography().size, 'standard');
    assert.equal(h.requests.length, 1);
});

await test('a history entry retains the last server-confirmed size even before any local write', () => {
    const h = harness();
    h.dispatch('success', 1, 'compact');
    h.dispatch('navigate', 1, 'standard');
    assert.equal(h.useChatTypography().size, 'compact');
    assert.equal(h.requests.length, 0);
});

await test('logout or account change discards the previous override and late response', async () => {
    const h = harness();
    const save = h.useChatTypography().save('large');
    h.dispatch('success', 2, 'compact');
    assert.equal(h.useChatTypography().size, 'compact');
    h.reply(h.requests[0], 'large');
    await save;
    assert.equal(h.useChatTypography().size, 'compact');
    h.dispatch('navigate', null);
    assert.equal(h.useChatTypography().size, 'standard');
    h.dispatch('navigate', 1, 'standard');
    assert.equal(h.useChatTypography().size, 'standard');
    const stop = h.initializeChatTypographyHistory();
    assert.equal(h.callbacks.size, 2);
    stop();
    assert.equal(h.callbacks.size, 0);
});
