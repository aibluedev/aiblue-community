import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';
import vm from 'node:vm';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const require = createRequire(import.meta.url);
const runtime = require('react/jsx-runtime');
const source = fs.readFileSync(
    new URL('../../resources/js/ai/model-sync-controls.tsx', import.meta.url),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;
function harness({
    state,
    supported = true,
    present = true,
    busy = false,
    pt = false,
} = {}) {
    const exports = {},
        states = [],
        saves = [];
    let hook = 0,
        submit,
        toggle,
        change,
        requests = 0;
    const wrap =
        (fn) =>
        (type, props, ...rest) => {
            if (type === 'form') submit = props.onSubmit;
            if (type === 'input') toggle = props.onChange;
            if (type === 'select') change = props.onChange;
            return fn(type, props, ...rest);
        };
    vm.runInNewContext(code, {
        exports,
        require: (name) => {
            if (name === 'react')
                return {
                    useEffect() {},
                    useState(initial) {
                        const i = hook++;
                        if (!(i in states)) states[i] = initial;
                        return [states[i], (value) => (states[i] = value)];
                    },
                };
            if (name === '@/platform/i18n')
                return { useT: () => (en, br) => (pt ? br : en) };
            if (name === 'react/jsx-runtime')
                return {
                    ...runtime,
                    jsx: wrap(runtime.jsx),
                    jsxs: wrap(runtime.jsxs),
                };
            if (name === '@/components/ui/button')
                return {
                    Button: ({ children, ...props }) =>
                        React.createElement('button', props, children),
                };
            return require(name);
        },
        fetch() {
            requests++;
            throw Error('Consent must not query a provider');
        },
    });
    function render() {
        hook = 0;
        return renderToStaticMarkup(
            React.createElement(exports.default, {
                state,
                supported,
                present,
                busy,
                onSave: async (...args) => saves.push(args),
            }),
        );
    }
    render();
    return {
        render,
        saves,
        toggle: (checked) => toggle({ target: { checked } }),
        interval: (value) => change({ target: { value } }),
        submit: () => submit({ preventDefault() {} }),
        requests: () => requests,
    };
}
void test('sync is opt-in by default and never queries metadata when rendered', () => {
    const h = harness();
    const html = h.render();
    assert.match(html, /Automatic metadata refresh is off/);
    assert.doesNotMatch(html.match(/<input[^>]*>/)[0], /checked/);
    assert.match(html, /No model generation, automatic approval/);
    assert.match(html, /Never runs on login or message submission/);
    assert.equal(h.requests(), 0);
    assert.equal(h.saves.length, 0);
});
void test('only explicit consent submits the selected bounded interval without provider traffic', () => {
    const h = harness();
    h.toggle(true);
    h.interval('21600');
    h.render();
    h.submit();
    assert.deepEqual(h.saves, [[true, 21600]]);
    assert.equal(h.requests(), 0);
});
void test('unsupported queues cannot enable sync but existing delegation can be disabled', () => {
    const h = harness({ supported: false });
    h.toggle(true);
    h.render();
    h.submit();
    assert.equal(h.saves.length, 0);
    const existing = harness({
        supported: false,
        state: {
            enabled: true,
            revision: 'synthetic',
            interval_seconds: 86400,
            status: 'scheduled',
            last_attempt_at: null,
            next_at: null,
        },
    });
    existing.toggle(false);
    existing.render();
    existing.submit();
    assert.deepEqual(existing.saves, [[false, 86400]]);
});
void test('backoff and exact configuration change have actionable status without affecting model controls', () => {
    const state = {
        enabled: true,
        revision: 'synthetic',
        interval_seconds: 86400,
        status: 'backoff',
        last_attempt_at: '2026-11-26T17:00:00Z',
        next_at: '2026-11-26T17:05:00Z',
    };
    assert.match(harness({ state }).render(), /Last good metadata is retained/);
    assert.match(
        harness({
            state: {
                ...state,
                enabled: false,
                status: 'configuration_changed',
            },
        }).render(),
        /Paused after configuration changed/,
    );
    assert.match(
        harness({ state, pt: true }).render(),
        /metadados válidos foram preservados/,
    );
});
void test('busy or absent credentials cannot submit consent', () => {
    for (const options of [{ busy: true }, { present: false }]) {
        const h = harness(options);
        h.toggle(true);
        h.render();
        h.submit();
        assert.equal(h.saves.length, 0);
        assert.equal(h.requests(), 0);
    }
});
