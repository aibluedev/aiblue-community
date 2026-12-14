import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync, existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import vm from 'node:vm';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const dependencies =
    process.env.AIBLUE_TEST_DEPENDENCIES || resolve(root, 'package.json');
const require = createRequire(dependencies),
    React = require('react'),
    ts = require('typescript'),
    jsx = require('react/jsx-runtime');
const { renderToStaticMarkup } = require('react-dom/server');
const fallback = resolve(dirname(dependencies), 'resources/js'),
    cache = new Map();
function locate(base) {
    for (const extension of ['', '.ts', '.tsx', '.json'])
        if (existsSync(base + extension)) return base + extension;
    throw Error('Unknown public test input ' + base);
}
function load(file) {
    file = locate(file);
    if (cache.has(file)) return cache.get(file);
    if (file.endsWith('.json')) return JSON.parse(readFileSync(file, 'utf8'));
    const exports = {};
    cache.set(file, exports);
    const out = ts.transpileModule(readFileSync(file, 'utf8'), {
        fileName: file,
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
            jsx: ts.JsxEmit.ReactJSX,
        },
    }).outputText;
    vm.runInNewContext(out, {
        exports,
        require(id) {
            if (id === 'react') return React;
            if (id === 'react/jsx-runtime') return jsx;
            if (id === '@inertiajs/react')
                return {
                    useForm: () => ({
                        processing: false,
                        errors: {},
                        clearErrors() {},
                        transform() {},
                        post() {
                            throw Error('SSR must not submit');
                        },
                    }),
                };
            if (id.startsWith('@/')) {
                const own = resolve(root, 'resources/js', id.slice(2));
                return load(
                    existsSync(own + '.tsx') || existsSync(own + '.ts')
                        ? own
                        : resolve(fallback, id.slice(2)),
                );
            }
            if (id.startsWith('.')) return load(resolve(dirname(file), id));
            return require(id);
        },
        URL,
        Intl,
        ArrayBuffer,
        Uint8Array,
        DataView,
        Number,
        Math,
        Error,
        String,
        console,
    });
    return exports;
}
const Editor = load(
    resolve(root, 'resources/js/components/profile-avatar-editor.tsx'),
).default;
const { UiLocalizationContext } = load(
    resolve(fallback, 'platform/ui-localization.tsx'),
);
function render(props, locale = 'en') {
    return renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            { value: { locale } },
            React.createElement(Editor, {
                name: 'Synthetic Person',
                version: 1,
                available: true,
                ...props,
            }),
        ),
    );
}
await test('native editor keeps actual initials primitives, named file input, touch controls and no unsolicited request', () => {
    const html = render({ avatar: null });
    assert.match(html, /Synthetic Person|SP/);
    assert.match(html, /Profile picture/);
    assert.match(html, /type="file"/);
    assert.match(html, /accept="image\/jpeg,image\/png,image\/webp"/);
    assert.match(
        html,
        /aria-describedby="profile-avatar-help profile-avatar-error"/,
    );
    assert.doesNotMatch(html, /https?:\/\/|<canvas|<script/);
    assert.doesNotMatch(html, /Use initials/);
});
await test('saved private picture exposes replace/remove labels and reuses profile controls in Portuguese', () => {
    const html = render(
        { avatar: '/settings/profile/avatar/' + 'a'.repeat(64) },
        'pt_BR',
    );
    assert.match(html, /Foto do perfil/);
    assert.match(html, /Substituir foto/);
    assert.match(html, /Usar iniciais/);
    assert.match(html, /min-h-11/);
    assert.doesNotMatch(html, /profile-avatars\//);
});
await test('unavailable optional processing preserves initials and account page without a dead upload control', () => {
    const html = render({ available: false, avatar: null });
    assert.match(html, /temporarily unavailable/);
    assert.doesNotMatch(html, /type="file"|Save profile picture|Use initials/);
    assert.match(html, /SP/);
});
