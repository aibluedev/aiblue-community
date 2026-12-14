import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import vm from 'node:vm';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import {
    filterCatalog,
    connectionState,
    connectionAction,
} from '../../resources/js/connectors/catalog.ts';

const require = createRequire(import.meta.url);
const fixture = {
    id: 'gmail',
    name: 'Gmail',
    category: 'collaboration',
    description: 'connectors.gmail_description',
    permission: 'connectors.gmail_permission',
    license: 'commercial',
    planned: false,
    configured: false,
    can_open: false,
    available_to_customer: false,
    show_purchase: false,
    connection_status: 'package_unavailable',
};
const code = ts.transpileModule(
    readFileSync(
        new URL(
            '../../resources/js/connectors/catalog-dialog.tsx',
            import.meta.url,
        ),
        'utf8',
    ),
    {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ES2022,
        },
    },
).outputText;
const catalog = { filterCatalog, connectionState, connectionAction };
function pack(locale) {
    const file = process.env.AIBLUE_TEST_SOURCE_ROOT
        ? resolve(
              process.env.AIBLUE_TEST_SOURCE_ROOT,
              `lang/packs/${locale}.json`,
          )
        : new URL(`../../lang/packs/${locale}.json`, import.meta.url);
    const messages = JSON.parse(readFileSync(file, 'utf8')).messages.community;
    // Artifact-only staging may supply the exact pending catalog additions explicitly.
    if (process.env.AIBLUE_TEST_CATALOG_ADDITIONS) {
        const additions = JSON.parse(
            readFileSync(process.env.AIBLUE_TEST_CATALOG_ADDITIONS, 'utf8'),
        ).messages;
        for (const [key, text] of Object.entries(additions))
            messages[key] ??= text[locale];
    }
    return messages;
}
function render(entries, locale, canManage = true) {
    const messages = pack(locale);
    const exported = {};
    const wrap = ({ children }) => React.createElement('div', null, children);
    vm.runInNewContext(code, {
        exports: exported,
        require: (id) => {
            if (id === '@/platform/i18n')
                return {
                    useT: () => (value, fallback) =>
                        messages[value] ?? fallback ?? value,
                };
            if (id === '@/components/ui/button')
                return {
                    Button: ({ children, onClick: _onClick, ...props }) =>
                        React.createElement('button', props, children),
                };
            if (id === '@/components/ui/input')
                return {
                    Input: ({ ...props }) =>
                        React.createElement('input', props),
                };
            if (id === '@/components/ui/dialog')
                return Object.fromEntries(
                    [
                        'Dialog',
                        'DialogContent',
                        'DialogDescription',
                        'DialogHeader',
                        'DialogTitle',
                        'DialogTrigger',
                    ].map((name) => [name, wrap]),
                );
            if (id === './provider-mark') return { default: () => null };
            if (id === './catalog') return catalog;
            if (id === 'lucide-react')
                return {
                    Cable: () => null,
                    Plus: () => null,
                    Search: () => null,
                };
            return require(id);
        },
    });
    return renderToStaticMarkup(
        React.createElement(exported.default, {
            entries,
            accounts: [],
            canManage,
            onSelect: () => {
                throw new Error('rendering cannot execute connector');
            },
        }),
    );
}
await test('unavailable Gmail remains searchable/localized in EN PT ES but neither responsive action is offered', () => {
    for (const locale of ['en', 'pt_BR', 'es']) {
        const messages = pack(locale);
        for (const key of [
            fixture.description,
            fixture.permission,
            'connectors.state_package_unavailable',
        ]) {
            assert.equal(typeof messages[key], 'string');
            assert.ok(messages[key].length > 0);
        }
        assert.deepEqual(
            filterCatalog(
                [fixture],
                'GMAIL',
                'collaboration',
                (key) => messages[key],
            ).map((entry) => entry.id),
            ['gmail'],
        );
        const html = render([fixture], locale);
        assert.match(html, /Gmail/);
        assert.ok(
            html.includes(messages['connectors.state_package_unavailable']),
        );
        assert.equal(
            (html.match(/<button\b/g) ?? []).length,
            5,
            'catalog trigger and4categories only; no mobile or desktop open/setup action',
        );
        assert.ok(!html.includes('connectors.state_package_unavailable'));
    }
});
await test('official open permission stays independent and both responsive actions require management', () => {
    const admitted = {
        ...fixture,
        can_open: true,
        configured: true,
        connection_status: 'not_connected',
        href: '/synthetic-authorized-connector',
    };
    assert.equal(
        (render([admitted], 'en').match(/<button\b/g) ?? []).length,
        7,
    );
    assert.equal(
        (render([admitted], 'en', false).match(/<button\b/g) ?? []).length,
        5,
    );
});

await test('actual main card does not offer configuration or purchase for unavailable metadata', () => {
    const source = readFileSync(
        new URL(
            '../../resources/js/pages/connectors/index.tsx',
            import.meta.url,
        ),
        'utf8',
    );
    const output = ts.transpileModule(source, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
    const messages = pack('en');
    const exported = {};
    const container = ({ children }) =>
        React.createElement('div', null, children);
    vm.runInNewContext(output, {
        exports: exported,
        require: (id) => {
            if (id === '@inertiajs/react')
                return {
                    Head: () => null,
                    Link: ({ children, href }) =>
                        React.createElement('a', { href }, children),
                    router: {},
                    usePage: () => ({ props: { canAdminister: true } }),
                };
            if (id === '@/ai/api')
                return {
                    base: () => '/synthetic-scope',
                    api: () => {
                        throw new Error(
                            'No connector request during rendering',
                        );
                    },
                };
            if (id === '@/platform/i18n')
                return {
                    useT: () => (value, fallback) =>
                        messages[value] ?? fallback ?? value,
                };
            if (id === '@/platform/layout') return { default: container };
            if (id === '@/connectors/catalog')
                return { ...catalog, browseRequest: () => ({}) };
            if (
                id === '@/connectors/catalog-dialog' ||
                id === '@/connectors/customer-tool-plans' ||
                id === '@/connectors/provider-mark'
            )
                return { default: () => null };
            if (id === '@/components/ui/button')
                return {
                    Button: ({
                        children,
                        asChild,
                        onClick: _onClick,
                        ...props
                    }) =>
                        asChild
                            ? children
                            : React.createElement('button', props, children),
                };
            if (id === '@/components/ui/input')
                return {
                    Input: (props) => React.createElement('input', props),
                };
            return require(id);
        },
    });
    const html = renderToStaticMarkup(
        React.createElement(exported.default, {
            workspace: {
                id: 'synthetic-workspace',
                tenant_id: 'synthetic-tenant',
            },
            project: {
                id: 'synthetic-project',
                name: 'Synthetic catalog project',
            },
            catalog: [fixture],
            accounts: [],
            canManage: true,
            marketplaceAvailable: true,
        }),
    );
    assert.ok(html.includes('Gmail'));
    assert.ok(html.includes(messages['connectors.state_package_unavailable']));
    assert.equal((html.match(/<button\b/g) ?? []).length, 0);
    assert.ok(!html.includes('/extensions#extension-official.connector.gmail'));
});
