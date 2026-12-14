import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';
import React from 'react';
import * as jsxRuntime from 'react/jsx-runtime';
import { renderToStaticMarkup } from 'react-dom/server';
import { Slot } from '@radix-ui/react-slot';
import { cva } from 'class-variance-authority';
import { clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';

const root = new URL('../../', import.meta.url);
const files = {
    catalog: 'resources/js/lib/locale-catalog.ts',
    context: 'resources/js/platform/ui-localization.tsx',
    i18n: 'resources/js/platform/i18n.ts',
    button: 'resources/js/components/ui/button.tsx',
    utils: 'resources/js/lib/utils.ts',
    updates: 'resources/js/pages/settings/updates.tsx',
};
const modules = new Map();
const unusedParent = () => {
    throw new Error(
        'This focal must not invoke the Update Center parent, forms or navigation',
    );
};
// Link is an inert boundary anchor; actual recovery component, Button/Slot and
// localization hooks/catalog lookup render unchanged. No router or host exists.
const Link = React.forwardRef(({ href, children, ...props }, ref) =>
    React.createElement('a', { ...props, href, ref }, children),
);
function load(name) {
    if (modules.has(name)) return modules.get(name);
    const exports = {};
    const source = fs.readFileSync(new URL(files[name], root), 'utf8');
    const code = ts.transpileModule(source, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
            jsx: ts.JsxEmit.ReactJSX,
        },
    }).outputText;
    vm.runInNewContext(code, {
        exports,
        Intl,
        require(id) {
            if (id === 'react') return React;
            if (id === 'react/jsx-runtime') return jsxRuntime;
            if (id === '@inertiajs/react')
                return {
                    Link,
                    Head: unusedParent,
                    router: { reload: unusedParent },
                    useForm: unusedParent,
                };
            if (id === '@radix-ui/react-slot') return { Slot };
            if (id === 'class-variance-authority') return { cva };
            if (id === 'clsx') return { clsx };
            if (id === 'tailwind-merge') return { twMerge };
            if (id === '@/lib/utils') return load('utils');
            if (id === '@/components/ui/button') return load('button');
            if (id === '@/lib/locale-catalog') return load('catalog');
            if (id === './ui-localization') return load('context');
            if (id === '@/platform/i18n') return load('i18n');
            if (id === '../../../lang/catalogs/packs.json')
                return JSON.parse(
                    fs.readFileSync(new URL('lang/catalogs/packs.json', root)),
                );
            throw new Error(
                `Unexpected recovery presentation dependency ${id}`,
            );
        },
    });
    modules.set(name, exports);
    return exports;
}
const { RecoveryAuthorization, BackupReceipt } = load('updates');
const { UiLocalizationContext } = load('context');
const sourceCatalog = JSON.parse(
    fs.readFileSync(new URL('lang/catalogs/community.source.json', root)),
);
const available = Object.freeze({
    release: 'synthetic-release',
    operation: 'synthetic-operation',
    plan: 'synthetic-plan',
    state: 'available',
    expires_at: null,
    execution: 'not_started',
});
const noActions = () => {
    throw new Error(
        'Rendering must never register authorization or start recovery',
    );
};
function render(changes = {}, locale = 'en', words) {
    const pack = JSON.parse(
        fs.readFileSync(new URL(`lang/packs/${locale}.json`, root)),
    );
    const catalog = {
        locale,
        direction: 'ltr',
        version: 'synthetic-recovery-readonly',
        messages: pack.messages,
        aliases: { community: sourceCatalog.aliases },
        languages: [],
    };
    if (words) {
        catalog.messages = {
            ...catalog.messages,
            community: { ...catalog.messages.community, ...words },
        };
    }
    const props = {
        recovery: available,
        recentlyAuthenticated: true,
        confirmed: false,
        processing: false,
        error: false,
        onConfirm: noActions,
        onAuthorize: noActions,
        ...changes,
    };
    let tree;
    function Capture() {
        tree = RecoveryAuthorization(props);
        return tree;
    }
    const html = renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            { value: { locale, catalog } },
            React.createElement(Capture),
        ),
    );
    return { html, tree };
}
const tags = (html, tag) =>
    [...html.matchAll(new RegExp(`<${tag}\\b[^>]*>`, 'g'))].map(
        (match) => match[0],
    );
const attribute = (tag, name) => new RegExp(`\\s${name}(?:=|\\s|>)`).test(tag);
const walk = (node, predicate) => {
    if (Array.isArray(node)) return node.flatMap((n) => walk(n, predicate));
    if (!node || typeof node !== 'object') return [];
    return [
        ...(predicate(node) ? [node] : []),
        ...walk(node.props?.children, predicate),
    ];
};

await test('absent or unsupported execution state does not assert recovery readiness and exposes no authorization control', () => {
    for (const recovery of [
        null,
        undefined,
        ...['running', 'completed', 'unknown', undefined].map((execution) => ({
            ...available,
            execution,
        })),
    ]) {
        const { html } = render({ recovery });
        assert.ok(
            html.includes(
                'No supported recovery operation is currently available. Recovery readiness has not been confirmed.',
            ),
        );
        assert.equal(tags(html, 'button').length, 0);
        assert.equal(tags(html, 'a').length, 0);
        assert.equal(tags(html, 'input').length, 0);
        assert.ok(!html.includes('Authorization registered.'));
        assert.ok(!html.includes('role="status"'));
    }
});

await test('available recovery without recent password confirmation exposes only the existing authorize link', () => {
    const { html } = render({ recentlyAuthenticated: false, confirmed: true });
    assert.equal(tags(html, 'a').length, 1);
    assert.ok(
        tags(html, 'a')[0].includes('href="/settings/updates/authorize"'),
    );
    assert.ok(html.includes('Confirm your password to continue'));
    assert.equal(tags(html, 'button').length, 0);
    assert.equal(tags(html, 'input').length, 0);
    assert.ok(html.includes('Registering it does not start recovery.'));
});

await test('available and authenticated but unchecked keeps registration disabled without claiming execution', () => {
    const { html } = render();
    assert.equal(tags(html, 'input').length, 1);
    assert.ok(!attribute(tags(html, 'input')[0], 'checked'));
    assert.equal(tags(html, 'button').length, 1);
    assert.ok(attribute(tags(html, 'button')[0], 'disabled'));
    assert.ok(html.includes('Register recovery authorization'));
    assert.ok(html.includes('does not start recovery'));
});

await test('explicitly checked available recovery enables only the separate registration action', () => {
    const { html } = render({ confirmed: true });
    assert.ok(attribute(tags(html, 'input')[0], 'checked'));
    assert.ok(!attribute(tags(html, 'input')[0], 'disabled'));
    assert.equal(tags(html, 'button').length, 1);
    assert.ok(!attribute(tags(html, 'button')[0], 'disabled'));
    assert.ok(tags(html, 'button')[0].includes('type="button"'));
    assert.equal(tags(html, 'form').length, 0);
    assert.ok(!html.includes('Recovery completed'));
    assert.ok(!html.includes('Recovery started'));
});

await test('processing disables both confirmation and registration even when already checked', () => {
    for (const confirmed of [false, true]) {
        const { html } = render({ confirmed, processing: true });
        assert.ok(attribute(tags(html, 'input')[0], 'disabled'));
        assert.ok(attribute(tags(html, 'button')[0], 'disabled'));
    }
});

await test('authorized operation reports not started and offers no second authorization or implicit execution action', () => {
    for (const recentlyAuthenticated of [false, true]) {
        const { html } = render({
            recovery: { ...available, state: 'authorized' },
            recentlyAuthenticated,
            confirmed: true,
        });
        assert.ok(
            html.includes(
                'Authorization registered. Recovery has not started.',
            ),
        );
        for (const tag of ['button', 'input', 'a', 'form'])
            assert.equal(tags(html, tag).length, 0);
    }
});

await test('controlled registration error uses a bounded alert and the real Portuguese hook without rendering private operation metadata', () => {
    const { html } = render({
        error: true,
        recovery: {
            ...available,
            release: '<script>PRIVATE_RELEASE</script>',
            operation: '<svg onload=PRIVATE_OPERATION()>',
            plan: 'PRIVATE_PLAN',
        },
    });
    assert.ok(html.includes('role="alert"'));
    assert.ok(
        html.includes(
            'Authorization could not be registered. Refresh the operation status before trying again.',
        ),
    );
    for (const text of [
        'PRIVATE_RELEASE',
        'PRIVATE_OPERATION',
        'PRIVATE_PLAN',
        '<script',
        '<svg onload',
    ])
        assert.ok(!html.includes(text));
    const portuguese = render(
        { recovery: { ...available, state: 'authorized' } },
        'pt_BR',
    ).html;
    assert.ok(
        portuguese.includes(
            'Autorização registrada. A recuperação não foi iniciada.',
        ),
    );
});

await test('the actual checkbox handler forwards the explicit boolean; rendering never invokes authorization', () => {
    const changes = [];
    let authorizations = 0;
    const { tree } = render({
        onConfirm: (value) => changes.push(value),
        onAuthorize: () => authorizations++,
    });
    assert.equal(authorizations, 0);
    const checkbox = walk(tree, (node) => node.type === 'input')[0];
    checkbox.props.onChange({ target: { checked: true } });
    checkbox.props.onChange({ target: { checked: false } });
    assert.deepEqual(changes, [true, false]);
    assert.equal(authorizations, 0);
});

function renderBackup(backup, locale = 'en') {
    return renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            {
                value: { locale },
            },
            React.createElement(BackupReceipt, { backup }),
        ),
    );
}
await test('backup receipt never promotes absent, malformed or future timestamps to verified readiness', () => {
    const now = Math.floor(Date.now() / 1000);
    for (const backup of [
        null,
        undefined,
        {},
        { capturedAt: 0, verifiedAt: now },
        { capturedAt: now, verifiedAt: now - 1 },
        { capturedAt: now, verifiedAt: now + 3600 },
        { capturedAt: '1', verifiedAt: now },
    ]) {
        const html = renderBackup(backup);
        assert.ok(html.includes('No verified backup receipt is available.'));
        assert.ok(!html.includes('<time'));
        assert.ok(!html.includes('<button'));
    }
});
await test('backup receipt displays its own exact timestamps with a separate current-readiness limitation', () => {
    const backup = { capturedAt: 1700000000, verifiedAt: 1700000600 };
    const html = renderBackup(backup);
    assert.equal(tags(html, 'time').length, 2);
    assert.ok(html.includes('2023-11-14T22:13:20.000Z'));
    assert.ok(html.includes('2023-11-14T22:23:20.000Z'));
    assert.ok(
        html.includes(
            'This retained receipt does not confirm current recovery readiness.',
        ),
    );
    assert.ok(!html.includes('<button'));
});
await test('backup dates and labels use existing locale preferences instead of exposing storage metadata', () => {
    const html = renderBackup(
        { capturedAt: 1700000000, verifiedAt: 1700000600 },
        'pt_BR',
    );
    assert.ok(html.includes('Backup capturado'));
    assert.ok(html.includes('Recibo de backup verificado'));
    assert.ok(html.includes('14 de nov. de 2023'));
    assert.ok(!html.includes('sha256'));
});
