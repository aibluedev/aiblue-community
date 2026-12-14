import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, posix, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import vm from 'node:vm';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const base = process.env.AIBLUE_TEST_SOURCE_BASE || root;
const require = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES || resolve(root, 'package.json'),
);
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');
let page = { props: { auth: { user: { id: 1, chat_text_size: 'standard' } } } };
const cache = new Map();
function source(path) {
    const local = resolve(root, path);
    return readFileSync(
        existsSync(local) ? local : resolve(base, path),
        'utf8',
    );
}
function sourcePath(path) {
    for (const suffix of ['', '.ts', '.tsx', '.json']) {
        if (
            existsSync(resolve(root, path + suffix)) ||
            existsSync(resolve(base, path + suffix))
        )
            return path + suffix;
    }
    throw new Error('Missing original source: ' + path);
}
function load(path) {
    path = sourcePath(path);
    if (cache.has(path)) return cache.get(path);
    if (path.endsWith('.json')) return JSON.parse(source(path));
    const module = { exports: {} };
    const code = ts.transpileModule(source(path), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
            jsx: ts.JsxEmit.ReactJSX,
            esModuleInterop: true,
        },
        fileName: path,
    }).outputText;
    vm.runInNewContext(
        code,
        {
            module,
            exports: module.exports,
            require: (id) => {
                if (id === '@inertiajs/react')
                    return {
                        usePage: () => page,
                        router: {
                            patch: () =>
                                assert.fail(
                                    'Rendering a preference must not dispatch a request',
                                ),
                        },
                    };
                if (id.startsWith('@/'))
                    return load('resources/js/' + id.slice(2));
                if (id.startsWith('.'))
                    return load(
                        posix.normalize(posix.join(posix.dirname(path), id)),
                    );
                return require(id);
            },
        },
        { filename: path },
    );
    cache.set(path, module.exports);
    return module.exports;
}
const Control = load(
    'resources/js/components/chat-typography-control.tsx',
).default;
const { useChatTypography } = load('resources/js/hooks/use-chat-typography.ts');
const { UiLocalizationContext } = load(
    'resources/js/platform/ui-localization.tsx',
);
const sourceCatalog = JSON.parse(source('lang/catalogs/community.source.json'));
function catalog(locale) {
    const pack = JSON.parse(source(`lang/packs/${locale}.json`));
    return {
        ...pack,
        version: 'original-test-projection',
        aliases: { community: sourceCatalog.aliases },
    };
}
function Probe() {
    const { size, style } = useChatTypography();
    return React.createElement('output', { 'data-size': size, style });
}
function render(locale = 'en') {
    return renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            { value: { locale, catalog: catalog(locale) } },
            React.createElement(
                React.Fragment,
                null,
                React.createElement(Control),
                React.createElement(Control),
                React.createElement(Probe),
            ),
        ),
    );
}
function selected(markup) {
    return [...markup.matchAll(/<option\b([^>]*)>/g)]
        .filter(([, attrs]) => /\bselected(?:=|\s|$)/.test(attrs))
        .map(([, attrs]) => attrs.match(/value="([^"]*)"/)[1]);
}

await test('Shared Appearance controls render all four choices from the same current account hook', () => {
    for (const preset of ['compact', 'standard', 'large', 'extra-large']) {
        page = {
            props: { auth: { user: { id: 101, chat_text_size: preset } } },
        };
        const markup = render();
        assert.deepEqual(selected(markup), [preset, preset]);
        assert.equal([...markup.matchAll(/<option\b/g)].length, 8);
        assert.match(markup, new RegExp(`data-size="${preset}"`));
        assert.match(markup, /style="font-size:[^;]+;line-height:[^"]+"/);
    }
});

await test('retained modules do not retain another account preference and fresh page props reproduce the saved size', () => {
    page = {
        props: { auth: { user: { id: 101, chat_text_size: 'extra-large' } } },
    };
    assert.deepEqual(selected(render()), ['extra-large', 'extra-large']);
    page = {
        props: { auth: { user: { id: 202, chat_text_size: 'standard' } } },
    };
    assert.deepEqual(selected(render()), ['standard', 'standard']);
    page = JSON.parse(
        JSON.stringify({
            props: {
                auth: { user: { id: 101, chat_text_size: 'extra-large' } },
            },
        }),
    );
    assert.deepEqual(selected(render()), ['extra-large', 'extra-large']);
});

await test('both labeled native controls use original EN/PT/ES catalogs and existing coarse-pointer target rule', () => {
    page = { props: { auth: { user: { id: 101, chat_text_size: 'large' } } } };
    for (const locale of ['en', 'pt_BR', 'es']) {
        const markup = render(locale);
        const ids = [...markup.matchAll(/<select\b[^>]*\bid="([^"]*)"/g)].map(
            ([, id]) => id,
        );
        assert.equal(ids.length, 2);
        assert.equal(new Set(ids).size, 2);
        for (const id of ids) assert.ok(markup.includes(`for="${id}"`));
        assert.equal(
            [...markup.matchAll(/data-slot="select-trigger"/g)].length,
            2,
        );
        const translated = catalog(locale).messages.community;
        for (const text of [
            'Chat text size',
            'Compact',
            'Standard',
            'Large',
            'Extra Large',
        ]) {
            assert.ok(
                markup.includes(translated[sourceCatalog.aliases[text]]),
                `${locale}/${text} original translated label`,
            );
        }
    }
    const css = source('resources/css/interface.css');
    const coarse = css.slice(
        css.indexOf('@media (any-pointer: coarse)'),
        css.indexOf(
            "[data-slot='dialog-content']",
            css.indexOf('@media (any-pointer: coarse)'),
        ),
    );
    assert.match(coarse, /\[data-slot='select-trigger'\]/);
    assert.match(coarse, /min-block-size:\s*var\(--control-height\)/);
    const control = source(
        'resources/js/components/chat-typography-control.tsx',
    );
    assert.match(control, /focus-visible:ring-2/);
});

await test('Conversation Preferences owns the Appearance control without a standalone toolbar selector', () => {
    const preferences = source('resources/js/ai/chat-preferences.tsx');
    const dialog = preferences.indexOf('<DialogContent');
    const picker = preferences.indexOf('<ChatTypographyControl');
    assert.ok(dialog > 0 && picker > dialog);
    assert.match(preferences.slice(dialog, picker), /t\('Appearance'/);
    assert.equal(
        [...preferences.matchAll(/<ChatTypographyControl/g)].length,
        1,
    );
});
