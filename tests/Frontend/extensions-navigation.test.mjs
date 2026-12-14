import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import vm from 'node:vm';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const require = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES || resolve(root, 'package.json'),
);
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');
let locale = 'en';
const labels = JSON.parse(
    readFileSync(
        process.env.AIBLUE_TEST_LOCALIZATION_INPUT ||
            resolve(root, 'tests/Fixtures/extensions-navigation-labels.json'),
        'utf8',
    ),
);
function load(path) {
    const module = { exports: {} };
    const code = ts.transpileModule(readFileSync(resolve(root, path), 'utf8'), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
            jsx: ts.JsxEmit.ReactJSX,
        },
        fileName: path,
    }).outputText;
    vm.runInNewContext(
        code,
        {
            module,
            exports: module.exports,
            URL,
            URLSearchParams,
            require: (id) => {
                if (id === '@inertiajs/react')
                    return {
                        Link: ({ children, ...props }) =>
                            React.createElement('a', props, children),
                    };
                if (id === '@/platform/i18n')
                    return {
                        useT: () => (en, pt) =>
                            labels.find((r) => r.en === en)?.[locale] ||
                            (locale === 'pt_BR' ? pt : en) ||
                            en,
                    };
                return require(id);
            },
        },
        { filename: path },
    );
    return module.exports;
}
const { extensionNavigation } = load('resources/js/extensions/navigation.ts');
const Header = load('resources/js/extensions/header.tsx').default;
const scope = {
    tenant_id: 'tenant-fixture',
    workspace_id: 'workspace-fixture',
    project_id: 'project-fixture',
};
void test('operator views are reproducible URLs without carrying transaction or claim commands', () => {
    const links = extensionNavigation(
        '/extensions?billing_order=do-not-replay',
        scope,
    );
    for (const view of ['discover', 'owned']) {
        const url = new URL(links[view], 'https://navigation.invalid');
        assert.equal(url.pathname, '/extensions');
        assert.equal(url.searchParams.get('view'), view);
        assert.equal(url.searchParams.get('tenant_id'), scope.tenant_id);
        assert.equal(url.searchParams.get('workspace_id'), scope.workspace_id);
        assert.equal(url.searchParams.get('project_id'), scope.project_id);
        assert.equal(url.searchParams.has('billing_order'), false);
    }
    assert.equal(
        links.access,
        '/tenants/tenant-fixture/workspaces/workspace-fixture/extensions/access',
    );
    assert.equal(links.updates, '/settings/updates');
});
void test('workspace-only navigation never invents global inventory or update access', () => {
    const links = extensionNavigation(null, scope);
    assert.equal(links.discover, null);
    assert.equal(links.owned, null);
    assert.equal(links.updates, null);
    const html = renderToStaticMarkup(
        React.createElement(Header, { view: 'access', links }),
    );
    assert.equal((html.match(/<a /g) || []).length, 1);
    assert.match(html, /aria-current="page"/);
    assert.match(html, /extensions\/access/);
    assert.doesNotMatch(html, /href="\/extensions\?|href="\/settings\/updates/);
});
void test('global access is orientation only; arbitrary origins and missing authorized destinations are refused', () => {
    assert.equal(
        extensionNavigation('/extensions').access,
        '/extensions?view=access',
    );
    assert.throws(() => extensionNavigation(null));
    for (const url of [
        'https://untrusted.invalid/extensions',
        '/operator',
        '//untrusted.invalid/extensions',
    ])
        assert.throws(() => extensionNavigation(url));
});
void test('three localized navigation links have a single active page and native touch/focus states', () => {
    for (locale of ['en', 'pt_BR', 'es']) {
        const html = renderToStaticMarkup(
            React.createElement(Header, {
                view: 'owned',
                links: extensionNavigation('/extensions'),
            }),
        );
        assert.equal((html.match(/aria-current="page"/g) || []).length, 1);
        assert.equal((html.match(/min-h-11/g) || []).length, 4);
        assert.match(html, /focus-visible:ring-2/);
        assert.match(html, /flex-wrap/);
        assert.ok(
            html.includes(labels.find((r) => r.en === 'My extensions')[locale]),
        );
        assert.ok(
            html.includes(
                labels.find((r) => r.en === 'Licenses and access')[locale],
            ),
        );
    }
    locale = 'en';
});
