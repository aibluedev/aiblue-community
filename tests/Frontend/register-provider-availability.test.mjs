import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
const require = createRequire(import.meta.url);
const source = fs.readFileSync(
    new URL('../../resources/js/pages/auth/register.tsx', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;
const element =
    (tag) =>
    ({ children, ...props }) =>
        React.createElement(tag, props, children);
function render(socialProviders, completion) {
    const exports = {};
    const stubs = {
        '@inertiajs/react': {
            Form: ({ children, ...props }) =>
                React.createElement(
                    'form',
                    props,
                    children({ processing: false, errors: {} }),
                ),
            Head: () => null,
            Link: element('a'),
            usePage: () => ({ props: { locale: 'en' } }),
        },
        '@/platform/i18n': { useT: () => (en) => en },
        '@/components/identity-provider-icon': {
            default: ({ provider }) =>
                React.createElement('span', {
                    'data-provider': provider,
                    'aria-hidden': true,
                }),
        },
        '@/components/input-error': { default: () => null },
        '@/components/ui/button': { Button: element('button') },
        '@/components/ui/input': { Input: element('input') },
        '@/components/ui/label': { Label: element('label') },
        '@/privacy/public-controls': { TermsField: () => null },
    };
    vm.runInNewContext(compiled, {
        exports,
        require: (name) => stubs[name] ?? require(name),
    });
    return renderToStaticMarkup(
        React.createElement(exports.default, {
            registrationMode: 'verified',
            publicChatOffer: {
                state: 'ready',
                authentication: { email: true, mfa: true },
            },
            socialProviders,
            completion,
        }),
    );
}
await test('email-only configuration does not advertise unavailable social registration', () => {
    const html = render([]);
    assert.match(html, /action="\/register"/);
    assert.match(html, /complete MFA/);
    assert.doesNotMatch(html, /Google|GitHub|\/auth\//);
});
await test('each configured provider keeps its original registration action', () => {
    const google = render(['google']);
    assert.match(google, /action="\/auth\/google\/register"/);
    assert.match(google, /Continue with Google/);
    assert.doesNotMatch(google, /Continue with GitHub/);
    const github = render(['github']);
    assert.match(github, /action="\/auth\/github\/register"/);
    assert.match(github, /Continue with GitHub/);
    assert.doesNotMatch(github, /Continue with Google/);
});
await test('both approved availability flags render both choices beside the email form', () => {
    const html = render(['google', 'github']);
    assert.match(html, /Continue with Google/);
    assert.match(html, /Continue with GitHub/);
    assert.match(html, /Or register with email/);
    assert.equal((html.match(/<form/g) ?? []).length, 3);
});
await test('social completion retains the local security-password contract instead of restarting OAuth', () => {
    const html = render(['google', 'github'], {
        name: 'Synthetic',
        email: 'synthetic@example.test',
    });
    assert.match(html, /action="\/register\/complete"/);
    assert.match(html, /aiBlue security password/);
    assert.doesNotMatch(html, /action="\/auth\//);
});
