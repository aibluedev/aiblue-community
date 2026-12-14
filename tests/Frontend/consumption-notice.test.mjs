import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
const require = createRequire(import.meta.url);
const runtime = require('react/jsx-runtime');
const source = fs.readFileSync(
    new URL('../../resources/js/ai/consumption-notice.tsx', import.meta.url),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;
function harness({ pt = false, blocked = false } = {}) {
    let dismissed = null,
        click,
        effects = [],
        requests = 0;
    const storage = new Map(),
        draft = { value: 'SYNTHETIC unsent draft remains intact' };
    const exports = {};
    const jsx =
        (fn) =>
        (type, props, ...rest) => {
            if (type === 'button') click = props.onClick;
            return fn(type, props, ...rest);
        };
    vm.runInNewContext(code, {
        exports,
        require: (name) =>
            name === '@/platform/i18n'
                ? {
                      useLocale: () => (pt ? 'pt-BR' : 'en-US'),
                      useT:
                          () =>
                          (en, br, vars = {}) =>
                              (pt ? br : en).replace(
                                  /\{(\w+)\}/g,
                                  (_, key) => vars[key],
                              ),
                  }
                : name === 'react'
                  ? {
                        useState: () => [
                            dismissed,
                            (v) => {
                                dismissed = v;
                            },
                        ],
                        useEffect: (f) => effects.push(f),
                    }
                  : name === 'react/jsx-runtime'
                    ? {
                          ...runtime,
                          jsx: jsx(runtime.jsx),
                          jsxs: jsx(runtime.jsxs),
                      }
                    : require(name),
        sessionStorage: {
            getItem: (k) => {
                if (blocked) throw Error('SYNTHETIC storage blocked');
                return storage.get(k);
            },
            setItem: (k, v) => {
                if (blocked) throw Error('SYNTHETIC storage blocked');
                storage.set(k, v);
            },
        },
        document: { getElementById: () => draft },
        fetch: () => {
            requests++;
            throw Error('Notice must not send requests');
        },
    });
    return {
        render(status) {
            effects = [];
            return renderToStaticMarkup(
                React.createElement(exports.default, { status }),
            );
        },
        effect() {
            for (const f of effects) f();
        },
        dismiss() {
            click();
        },
        draft,
        storage,
        get requests() {
            return requests;
        },
    };
}
const status = {
    alerts: ['allowance_low'],
    blocked: false,
    consumed_ratio: 0.85,
    allowance_held: 1,
    period_end: 1796688000,
    basis: 'a'.repeat(64),
    usage_url: '/settings/usage',
    billing_url: '/tenants/SYNTHETIC/workspaces/SYNTHETIC/billing/plan',
};
void test('absence and unknown balances render no invented zero alert', () => {
    const h = harness();
    assert.equal(h.render(undefined), '');
    assert.equal(h.render({ ...status, alerts: [] }), '');
});
void test('notice uses PT/EN and review links leave chat mounted with a non-submit dismiss button', () => {
    for (const pt of [false, true]) {
        const h = harness({ pt }),
            html = h.render(status);
        assert.match(html, /role="status"/);
        assert.match(html, /type="button"/);
        assert.match(html, /target="_blank"/);
        assert.doesNotMatch(html, /<form|<textarea|<input/);
        assert.match(
            html,
            pt
                ? /85% consumidos.*1 tentativas reservadas/
                : /85% used.*1 attempts reserved/,
        );
        assert.equal(h.requests, 0);
    }
});
void test('actual dismiss callback preserves draft and never submits or resumes work', () => {
    const h = harness();
    const before = h.draft.value;
    h.render(status);
    h.dismiss();
    assert.equal(h.render(status), '');
    assert.equal(h.draft.value, before);
    assert.equal(h.requests, 0);
    assert.equal(h.storage.size, 1);
    assert.notEqual(h.render({ ...status, basis: 'b'.repeat(64) }), '');
});
void test('session dismissal survives remount and blocked storage remains informational', () => {
    const h = harness();
    h.storage.set('consumption-notice:' + status.basis, '1');
    h.render(status);
    h.effect();
    assert.equal(h.render(status), '');
    const blocked = harness({ blocked: true });
    assert.notEqual(blocked.render(status), '');
    blocked.effect();
    blocked.dismiss();
    assert.equal(blocked.render(status), '');
    assert.equal(blocked.requests, 0);
});

void test('blocked balance stays visible despite a stored dismissal and has only one authorized action', () => {
    const h = harness();
    h.storage.set('consumption-notice:' + status.basis, '1');
    const html = h.render({
        ...status,
        blocked: true,
        alerts: ['credits_empty'],
        action: 'ask_admin',
        consumed_ratio: null,
        allowance_held: null,
        period_end: null,
    });
    assert.match(html, /Insufficient credits to send/);
    assert.match(html, /Ask your administrator/);
    assert.doesNotMatch(html, /Dismiss|href=|85%/);
});
