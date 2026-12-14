import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';
import { jsx, jsxs } from 'react/jsx-runtime';

const sourcePath =
    process.env.AIBLUE_PAYMENT_SOURCE ??
    new URL(
        '../../resources/js/extensions/embedded-payment.tsx',
        import.meta.url,
    );
const source = fs.readFileSync(sourcePath, 'utf8');
// Compile the exact implementation, exposing its internal effect only inside this test.
const code = ts.transpileModule(source + '\nexport { PaymentForm };\n', {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2022,
        jsx: ts.JsxEmit.ReactJSX,
    },
}).outputText;
const deferred = () => {
    let resolve, reject;
    const promise = new Promise((a, b) => {
        resolve = a;
        reject = b;
    });
    return { promise, resolve, reject };
};
const flush = async () => {
    for (let i = 0; i < 12; i++) await Promise.resolve();
};
function harness({
    apiGate,
    sdkGate,
    checkoutGate,
    nullSdk = false,
    apiError = false,
} = {}) {
    const calls = [],
        state = [],
        effects = [],
        exports = {};
    let completed = 0,
        onComplete;
    const checkout = {
        mount: (target) => calls.push(['mount', target]),
        destroy: () => calls.push(['destroy']),
    };
    const stripe = {
        createEmbeddedCheckoutPage: async (options) => {
            calls.push(['create', options.clientSecret]);
            onComplete = options.onComplete;
            return checkoutGate ? await checkoutGate.promise : checkout;
        },
    };
    vm.runInNewContext(code, {
        exports,
        AbortController,
        require(name) {
            if (name === 'react')
                return {
                    useEffect: (callback) => effects.push(callback),
                    useRef: () => ({ current: 'synthetic-mount' }),
                    useState: (value) => [value, (next) => state.push(next)],
                    useCallback: (fn) => fn,
                };
            if (name === 'react/jsx-runtime') return { jsx, jsxs };
            if (name === '@stripe/stripe-js/pure')
                return {
                    loadStripe: async (key) => {
                        calls.push(['sdk', key]);
                        if (sdkGate) return await sdkGate.promise;
                        return nullSdk ? null : stripe;
                    },
                };
            if (name === '@/ai/api')
                return {
                    api: async (...args) => {
                        calls.push(['session', ...args]);
                        if (apiError) throw Error('SYNTHETIC_PRIVATE_FAILURE');
                        return apiGate
                            ? await apiGate.promise
                            : {
                                  publishableKey: 'synthetic-publishable',
                                  clientSecret: 'synthetic-client-secret',
                              };
                    },
                };
            if (name === '@/platform/i18n') return { useT: () => (en) => en };
            if (name === '@/components/ui/button') return { Button: 'button' };
            if (name === '@/components/ui/dialog')
                return {
                    Dialog: 'div',
                    DialogContent: 'div',
                    DialogTitle: 'h2',
                    DialogTrigger: 'div',
                };
            if (name === './purchase-ui') return { ReviewQuote: 'div' };
            throw Error(`Unexpected dependency ${name}`);
        },
    });
    exports.PaymentForm({
        order: 'synthetic-existing-order',
        onComplete: () => completed++,
        sessionUrl: '/synthetic-existing-order/session',
        sessionBody: { action: 'token', order: 'synthetic-existing-order' },
    });
    assert.equal(effects.length, 1);
    const cleanup = effects[0]();
    return {
        calls,
        state,
        checkout,
        stripe,
        cleanup,
        complete: () => onComplete?.(),
        completed: () => completed,
    };
}
const count = (h, name) => h.calls.filter((c) => c[0] === name).length;

await test('mounted exact effect uses the existing order and mounts only its returned session; completion is readback callback only', async () => {
    const h = harness();
    await flush();
    assert.equal(count(h, 'session'), 1);
    assert.equal(count(h, 'sdk'), 1);
    assert.equal(count(h, 'create'), 1);
    assert.equal(count(h, 'mount'), 1);
    const args = h.calls.find((c) => c[0] === 'session');
    assert.equal(args[1], '/synthetic-existing-order/session');
    assert.equal(args[2].order, 'synthetic-existing-order');
    assert.equal(args[2].action, 'token');
    assert.equal(args[4].aborted, false);
    h.complete();
    assert.equal(h.completed(), 1);
    assert.equal(h.state.length, 0);
    h.cleanup();
    assert.equal(count(h, 'destroy'), 1);
    assert.equal(args[4].aborted, true);
});

await test('closing before session completion aborts and does not load the external SDK or start another session', async () => {
    const gate = deferred(),
        h = harness({ apiGate: gate });
    h.cleanup();
    gate.resolve({
        publishableKey: 'synthetic-publishable',
        clientSecret: 'synthetic-client-secret',
    });
    await flush();
    assert.equal(count(h, 'session'), 1);
    assert.equal(count(h, 'sdk'), 0);
    assert.equal(count(h, 'create'), 0);
    assert.equal(count(h, 'mount'), 0);
    assert.deepEqual(h.state, []);
});

await test('closing while SDK loads prevents checkout construction', async () => {
    const gate = deferred(),
        h = harness({ sdkGate: gate });
    await flush();
    assert.equal(count(h, 'sdk'), 1);
    h.cleanup();
    gate.resolve(h.stripe);
    await flush();
    assert.equal(count(h, 'create'), 0);
    assert.equal(count(h, 'mount'), 0);
});

await test('checkout resolved after dismissal is destroyed without mounting', async () => {
    const gate = deferred(),
        h = harness({ checkoutGate: gate });
    await flush();
    assert.equal(count(h, 'create'), 1);
    h.cleanup();
    gate.resolve(h.checkout);
    await flush();
    assert.equal(count(h, 'destroy'), 1);
    assert.equal(count(h, 'mount'), 0);
});

await test('completion after cleanup cannot trigger state recovery callback', async () => {
    const h = harness();
    await flush();
    h.cleanup();
    h.complete();
    assert.equal(h.completed(), 0);
    assert.equal(count(h, 'session'), 1);
});

await test('provider/session failures expose bounded recovery state, no automatic retry or raw error', async () => {
    for (const options of [{ apiError: true }, { nullSdk: true }]) {
        const h = harness(options);
        await flush();
        assert.deepEqual(h.state, [true]);
        assert.equal(count(h, 'session'), 1);
        assert.equal(count(h, 'mount'), 0);
        h.cleanup();
    }
    assert.ok(!source.includes('SYNTHETIC_PRIVATE_FAILURE'));
    assert.ok(!source.includes('setFailed(error'));
});

await test('a rejection arriving after dismissal cannot set stale error state', async () => {
    const gate = deferred(),
        h = harness({ apiGate: gate });
    h.cleanup();
    gate.reject(Error('SYNTHETIC_PRIVATE_FAILURE'));
    await flush();
    assert.deepEqual(h.state, []);
    assert.equal(count(h, 'sdk'), 0);
    assert.equal(count(h, 'session'), 1);
});
