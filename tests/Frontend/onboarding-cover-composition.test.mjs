import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import { mkdtemp, readFile, writeFile, symlink, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const root = fileURLToPath(new URL('../../', import.meta.url));
const temporary = await mkdtemp(join(tmpdir(), 'cover-composition-'));
after(async () => rm(temporary, { recursive: true, force: true }));
await symlink(resolve(root, 'node_modules'), join(temporary, 'node_modules'));
await writeFile(join(temporary, 'package.json'), '{"type":"module"}');
await writeFile(
    join(temporary, 'stubs.mjs'),
    `
import React from 'react';
export const usePage=()=>({props:{branding:{onboarding_cover:{url:'/images/onboarding-cover.webp'}}}});
export const useT=()=>value=>value;
export const useWords=()=>({login:'Sign in'});
export default function Platform({children,authMode,authCoverMode}){return React.createElement('main',{'data-auth-mode':String(!!authMode),'data-cover-mode':String(!!authCoverMode)},children)}
export const Head=({title})=>React.createElement('title',null,title);
export const Link=({children,...props})=>React.createElement('a',props,children);
export const Form=({children,action,method})=>React.createElement('form',{action,method},typeof children==='function'?children({errors:{},processing:false}):children);
export const Button=({asChild,children,...props})=>asChild?React.cloneElement(children,{...props,'data-slot':'button'}):React.createElement('button',{'data-slot':'button',...props},children);
export const Input=props=>React.createElement('input',props);
export const Password=props=>React.createElement('input',{...props,type:'password'});
export const Checkbox=props=>React.createElement('input',{...props,type:'checkbox'});
export const Label=({children,...props})=>React.createElement('label',props,children);
export const Spinner=()=>React.createElement('span',{'aria-hidden':true});
export const InputError=({message,...props})=>message?React.createElement('p',props,message):null;
export const IdentityProviderIcon=({provider})=>React.createElement('span',{'data-provider':provider});
export const OnboardingGuide=()=>React.createElement('aside',{'data-guide':'retained'});
`,
);
for (const [file, exportName] of [
    ['password', 'Password'],
    ['error', 'InputError'],
    ['identity', 'IdentityProviderIcon'],
    ['guide', 'OnboardingGuide'],
])
    await writeFile(
        join(temporary, file + '.mjs'),
        `export {${exportName} as default} from './stubs.mjs';`,
    );
const aliases = {
    '@/platform/layout': './stubs.mjs',
    '@/platform/i18n': './stubs.mjs',
    '@inertiajs/react': './stubs.mjs',
    '@/layouts/auth/auth-simple-layout': './frame.mjs',
    '@/components/onboarding-cover': './cover.mjs',
    '@/components/password-input': './password.mjs',
    '@/components/input-error': './error.mjs',
    '@/components/identity-provider-icon': './identity.mjs',
    '@/components/onboarding-guide': './guide.mjs',
};
for (const part of ['button', 'checkbox', 'input', 'label', 'spinner'])
    aliases['@/components/ui/' + part] = './stubs.mjs';
const modules = {
    frame: 'layouts/auth/auth-simple-layout.tsx',
    cover: 'components/onboarding-cover.tsx',
    login: 'pages/auth/login.tsx',
    onboarding: 'pages/auth/chat-onboarding.tsx',
};
for (const [name, path] of Object.entries(modules)) {
    const source = await readFile(join(root, 'resources/js', path), 'utf8');
    const transformed = ts.transpileModule(source, {
        reportDiagnostics: true,
        compilerOptions: {
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ESNext,
            module: ts.ModuleKind.ESNext,
        },
    });
    assert.deepEqual(
        (transformed.diagnostics ?? []).filter(
            (item) => item.category === ts.DiagnosticCategory.Error,
        ),
        [],
        path,
    );
    let code = transformed.outputText;
    for (const [from, to] of Object.entries(aliases))
        code = code.replaceAll(from, to);
    await writeFile(join(temporary, name + '.mjs'), code);
}
const { default: Frame } = await import(
    pathToFileURL(join(temporary, 'frame.mjs'))
);
const { default: Login } = await import(
    pathToFileURL(join(temporary, 'login.mjs'))
);
const { default: Onboarding } = await import(
    pathToFileURL(join(temporary, 'onboarding.mjs'))
);
const render = (Component, props) =>
    renderToStaticMarkup(React.createElement(Component, props));
const headings = (html) => (html.match(/<h1\b/g) || []).length;

await test('missing and whitespace-only frame copy never create empty headings or header spacing', () => {
    for (const props of [
        {},
        { title: '', description: '' },
        { title: '  ', description: '\n' },
    ]) {
        const html = render(Frame, {
            ...props,
            children: React.createElement('h1', null, 'Child-owned heading'),
        });
        assert.equal(headings(html), 1);
        assert.ok(!html.includes('mb-8 space-y-3'));
        assert.ok(!html.includes('<h1 class="page-title"></h1>'));
    }
});
await test('frame independently renders only the supplied title and description', () => {
    const title = render(Frame, { title: 'Title' });
    assert.equal(headings(title), 1);
    assert.ok(!title.includes('page-description'));
    const description = render(Frame, { description: 'Description' });
    assert.equal(headings(description), 0);
    assert.ok(description.includes('page-description'));
    const both = render(Frame, { title: 'Title', description: 'Description' });
    assert.equal(headings(both), 1);
    assert.ok(both.includes('Title') && both.includes('Description'));
});
await test('actual Login page has exactly one heading and the shared native cover without changing action fields', () => {
    const html = render(Login, {
        canResetPassword: true,
        canRegister: true,
        socialProviders: ['google', 'github'],
        status: 'Fixture status',
    });
    assert.equal(headings(html), 1);
    assert.ok(html.includes('Welcome back'));
    assert.ok(html.includes('src="/images/onboarding-cover.webp"'));
    for (const action of [
        '/login',
        '/auth/google/redirect',
        '/auth/github/redirect',
    ])
        assert.ok(html.includes('action="' + action + '"'));
    for (const field of ['email', 'password', 'remember'])
        assert.ok(html.includes('name="' + field + '"'));
    assert.ok(
        html.includes('Fixture status') && html.includes('href="/register"'),
    );
    const invited = render(Login, {
        canResetPassword: false,
        canRegister: false,
    });
    assert.ok(!invited.includes('href="/register"'));
    assert.ok(invited.includes('invitation-only'));
});
for (const state of [
    'ready',
    'mfa_required',
    'access_required',
    'setup_required',
    'service_unavailable',
    'enrolled',
])
    await test(
        'actual onboarding state retains one heading and shared cover: ' +
            state,
        () => {
            const html = render(Onboarding, {
                state,
                can_enroll: true,
                next_url: '/fixture/chat',
                plan: { id: 'fixture', name: 'Fixture plan', version: 1 },
                credits: 10,
                models: [{ provider: 'fixture', id: 'fixture-model' }],
            });
            assert.equal(headings(html), 1);
            assert.ok(html.includes('src="/images/onboarding-cover.webp"'));
            assert.ok(!html.includes('mb-8 space-y-3'));
            if (state === 'ready')
                assert.ok(
                    html.includes('action="/chat/onboarding"') &&
                        html.includes('Fixture plan'),
                );
            if (state === 'mfa_required')
                assert.ok(html.includes('href="/settings/security"'));
            if (state === 'enrolled')
                assert.ok(html.includes('href="/fixture/chat"'));
            if (state === 'service_unavailable' || state === 'setup_required')
                assert.ok(html.includes('href="/chat/onboarding"'));
            assert.ok(html.includes('data-guide="retained"'));
        },
    );
function flow(source) {
    const tree = ts.createSourceFile(
        'page.tsx',
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const printer = ts.createPrinter();
    const result = [];
    function visit(node) {
        if (
            ts.isArrowFunction(node) ||
            ts.isConditionalExpression(node) ||
            ts.isIfStatement(node) ||
            (ts.isJsxOpeningElement(node) &&
                node.tagName.getText(tree) === 'Form')
        )
            result.push(printer.printNode(ts.EmitHint.Unspecified, node, tree));
        ts.forEachChild(node, visit);
    }
    visit(tree);
    return result;
}
await test('all existing login/onboarding callbacks, state conditions and form contracts are exact-source unchanged', async () => {
    for (const page of ['login', 'chat-onboarding']) {
        const current = await readFile(
            join(root, 'resources/js/pages/auth', page + '.tsx'),
            'utf8',
        );
        const original = await readFile(
            join(root, 'tests/Fixtures/cover-composition', page + '.tsx.txt'),
            'utf8',
        );
        assert.deepEqual(flow(current), flow(original), page);
    }
});
