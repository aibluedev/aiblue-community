import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const require = createRequire(import.meta.url);
const runtime = require('react/jsx-runtime');
const source = fs.readFileSync(
    new URL('../../resources/js/ai/model-approval-form.tsx', import.meta.url),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;
const review = {
    provider: 'anthropic',
    model: 'synthetic-new-text',
    protocol: 'Messages/2026-10-21',
    limits: { context_limit: 32000, output_limit: 1000 },
    previous: null,
    rates: [
        {
            id: 'synthetic-rate',
            currency: 'USD',
            version: 3,
            units: 'per_million_tokens',
            prices: {
                input: '1.000000000',
                cached_input: '0.500000000',
                output: '2.000000000',
            },
            effective_from: '2026-11-26',
            effective_until: '2026-12-26',
            source_reference: 'https://platform.claude.com/docs/pricing',
        },
    ],
    configuration_version: 'synthetic-cas',
};
function harness(data = review, { pt = false, busy = false } = {}) {
    const exports = {},
        states = [],
        changes = new Map(),
        approvals = [];
    let hook = 0,
        submit,
        confirm,
        cancel,
        requests = 0,
        cancelled = 0;
    const native =
        (type) =>
        ({ children, variant: _variant, ...props }) => {
            if (props.onChange) changes.set(props.id, props.onChange);
            if (type === 'button' && props.type === 'button')
                cancel = props.onClick;
            return React.createElement(type, props, children);
        };
    const wrap =
        (fn) =>
        (type, props, ...rest) => {
            if (type === 'form') submit = props.onSubmit;
            if (type === 'select') changes.set(props.id, props.onChange);
            if (type === 'input' && props.type === 'checkbox')
                confirm = props.onChange;
            return fn(type, props, ...rest);
        };
    vm.runInNewContext(code, {
        exports,
        require: (name) => {
            if (name === '@/platform/i18n')
                return { useT: () => (en, br) => (pt ? br : en) };
            if (name === 'react')
                return {
                    useState: (initial) => {
                        const index = hook++;
                        if (!(index in states)) states[index] = initial;
                        return [
                            states[index],
                            (value) => {
                                states[index] = value;
                            },
                        ];
                    },
                };
            if (name === 'react/jsx-runtime')
                return {
                    ...runtime,
                    jsx: wrap(runtime.jsx),
                    jsxs: wrap(runtime.jsxs),
                };
            if (name === '@/components/ui/input')
                return { Input: native('input') };
            if (name === '@/components/ui/label')
                return { Label: native('label') };
            if (name === '@/components/ui/button')
                return { Button: native('button') };
            return require(name);
        },
        fetch: () => {
            requests++;
            throw Error('Review must not fetch a provider');
        },
    });
    const prefix = `model-approval-${data.provider}-${data.model}`;
    const render = () => {
        hook = 0;
        return renderToStaticMarkup(
            React.createElement(exports.default, {
                review: data,
                busy,
                onApprove: async (payload) => {
                    approvals.push(payload);
                },
                onCancel: () => {
                    cancelled++;
                },
            }),
        );
    };
    render();
    return {
        render,
        states,
        approvals,
        change: (field, value) =>
            changes.get(`${prefix}-${field}`)({ target: { value } }),
        confirm: () => confirm({ target: { checked: true } }),
        submit: () => submit({ preventDefault() {} }),
        cancel: () => cancel(),
        get requests() {
            return requests;
        },
        get cancelled() {
            return cancelled;
        },
    };
}

void test('review starts unconfirmed with no price or source selection and performs no request', () => {
    const h = harness();
    const html = h.render();
    assert.match(html, /Messages\/2026-10-21/);
    assert.match(html, /Choose a published rate explicitly/);
    assert.match(html, /Approval does not select a model/);
    assert.equal(h.states[2], '');
    assert.equal(h.states[3], '');
    assert.equal(h.states[4], '');
    assert.equal(h.states[5], false);
    h.submit();
    assert.equal(h.approvals.length, 0);
    assert.equal(h.requests, 0);
});

void test('explicit source date price and confirmation submit only text metadata with exact published rate', () => {
    const h = harness();
    h.change('source', 'https://platform.claude.com/docs/en/models/overview');
    h.change('date', '2026-11-26');
    h.change('rate', 'synthetic-rate');
    h.confirm();
    const html = h.render();
    assert.match(html, /per million tokens/);
    assert.match(html, /1\.000000000 \/ 0\.500000000 \/ 2\.000000000/);
    assert.match(html, /Rate version.*3/);
    h.submit();
    assert.equal(h.approvals.length, 1);
    const payload = h.approvals[0];
    assert.equal(payload.model, 'synthetic-new-text');
    assert.equal(payload.protocol, 'Messages/2026-10-21');
    assert.equal(payload.context_limit, 32000);
    assert.equal(payload.output_limit, 1000);
    assert.equal(payload.tools, false);
    assert.equal(payload.web_search, false);
    assert.equal(payload.rate_id, 'synthetic-rate');
    assert.equal(payload.confirmed, true);
    assert.equal('spending_enabled' in payload, false);
    assert.equal('default_model' in payload, false);
    assert.equal('reasoning' in payload, false);
    assert.equal(h.requests, 0);
});

void test('missing price remains unavailable rather than inferred zero and cannot be submitted', () => {
    const h = harness({ ...review, rates: [] });
    const html = h.render();
    assert.match(html, /No complete current price/);
    assert.match(html, /Unknown price is not free usage/);
    assert.match(html, /href="\/operator\/credit-economics"/);
    h.change('source', 'https://platform.claude.com/docs/models');
    h.change('date', '2026-11-26');
    h.confirm();
    h.render();
    h.submit();
    assert.equal(h.approvals.length, 0);
});

void test('a previous review does not reuse price selection or confirmation and cancellation never submits', () => {
    const h = harness({
        ...review,
        previous: {
            limits: { context_limit: 16000, output_limit: 200 },
            source: {
                reference: 'https://platform.claude.com/docs/models',
                date: '2026-11-25',
            },
        },
    });
    h.render();
    assert.equal(h.states[0], 16000);
    assert.equal(h.states[4], '');
    assert.equal(h.states[5], false);
    h.cancel();
    assert.equal(h.cancelled, 1);
    assert.equal(h.approvals.length, 0);
    assert.equal(h.requests, 0);
});

void test('busy approval cannot submit and Portuguese rendering keeps the same explicit constraints', () => {
    const h = harness(review, { busy: true, pt: true });
    h.change('source', 'https://platform.claude.com/docs/models');
    h.change('date', '2026-11-26');
    h.change('rate', 'synthetic-rate');
    h.confirm();
    const html = h.render();
    assert.match(html, /A aprovação não seleciona modelo/);
    assert.match(html, /Aprovar metadados · manter desabilitado/);
    h.submit();
    assert.equal(h.approvals.length, 0);
});
