import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
const require = createRequire(import.meta.url);
function load(file, pt = false) {
    const input = fs.readFileSync(
        new URL('../../resources/js/' + file, import.meta.url),
        'utf8',
    );
    const output = ts.transpileModule(input, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
    const exports = {};
    const wrappers = {
        '@/platform/i18n': { useT: () => (en, br) => (pt ? (br ?? en) : en) },
        '@/layouts/auth/auth-simple-layout': {
            default: ({ children }) =>
                React.createElement('main', null, children),
        },
        '@/components/onboarding-guide': { default: () => null },
        '@/components/ui/button': {
            Button: ({ asChild, children, ...props }) =>
                asChild
                    ? React.createElement(React.Fragment, null, children)
                    : React.createElement('button', props, children),
        },
        '@inertiajs/react': {
            Head: () => null,
            Link: ({ href, children }) =>
                React.createElement('a', { href }, children),
            Form: ({ action, method, children }) =>
                React.createElement(
                    'form',
                    { action, method },
                    children({ errors: {}, processing: false }),
                ),
        },
    };
    vm.runInNewContext(output, {
        exports,
        require: (name) => wrappers[name] ?? require(name),
    });
    return exports;
}
const helpers = load('credits/public-starter.ts');
const render = (props, pt = false) =>
    renderToStaticMarkup(
        React.createElement(
            load('pages/auth/chat-onboarding.tsx', pt).default,
            props,
        ),
    );
void test('credit input is bounded and cannot express unlimited/scientific/fractional allowances', () => {
    for (const value of ['1', '250', '1000000000'])
        assert.equal(helpers.validStarterCredits(value), true);
    for (const value of [
        '',
        '0',
        '-1',
        '1.5',
        '1e9',
        '1000000001',
        'Infinity',
        '250credits',
    ])
        assert.equal(helpers.validStarterCredits(value), false);
});
void test('landing derives only from the three canonical authorized UUIDs, never an arbitrary redirect', () => {
    const id = '12345678-1234-1234-1234-123456789abc';
    assert.equal(
        helpers.starterProjectPath(`${id}/${id}/${id}`),
        `/tenants/${id}/workspaces/${id}/projects/${id}`,
    );
    for (const value of [
        'https://other.example',
        'javascript:alert(1)',
        `${id}/${id}`,
        `${id}/${id}/${id}/../../admin`,
    ])
        assert.equal(helpers.starterProjectPath(value), null);
});
void test('only a ready admitted user gets the existing enrollment POST, in EN/PT', () => {
    for (const pt of [false, true]) {
        const ready = render(
            {
                state: 'ready',
                can_enroll: true,
                credits: 250,
                plan: { id: 'free', name: 'Free', version: 1 },
                models: [{ provider: 'openai', id: 'fixture-model' }],
            },
            pt,
        );
        assert.match(ready, /action="\/chat\/onboarding" method="post"/);
        assert.match(ready, /250/);
        assert.match(ready, /openai:fixture-model/);
        assert.doesNotMatch(
            render({ state: 'ready', can_enroll: false }, pt),
            /<form/,
        );
        for (const state of [
            'access_required',
            'setup_required',
            'service_unavailable',
            'mfa_required',
        ])
            assert.doesNotMatch(
                render({ state, can_enroll: true }, pt),
                /<form/,
            );
    }
});
void test('missing offer and transient failure retain actionable account and availability paths without private details', () => {
    for (const state of ['setup_required', 'service_unavailable']) {
        const html = render({
            state,
            reason: 'private-server-reason',
            models: [{ provider: 'private', id: 'do-not-disclose' }],
        });
        assert.match(html, /href="\/chat\/onboarding"/);
        assert.match(html, /href="\/settings\/profile"/);
        assert.doesNotMatch(
            html,
            /Contact your administrator|private-server-reason|do-not-disclose|<form/,
        );
    }
});
void test('MFA and existing-enrollment navigation retain distinct protected actions', () => {
    assert.match(
        render({ state: 'mfa_required' }),
        /href="\/settings\/security"/,
    );
    const enrolled = render({
        state: 'enrolled',
        next_url: '/tenants/fixture/workspaces/fixture/projects/fixture',
    });
    assert.match(enrolled, /Continue to Chat/);
    assert.doesNotMatch(enrolled, /<form/);
});
