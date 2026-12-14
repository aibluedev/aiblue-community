import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, writeFile, mkdir, unlink } from 'node:fs/promises';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

// Render the actual component and localization hooks; no duplicate notice implementation.
const base = new URL('../../storage/framework/testing/', import.meta.url);
await mkdir(base, { recursive: true });
const generated = [];
const shipped = JSON.parse(
    await readFile(
        new URL('../../lang/catalogs/packs.json', import.meta.url),
        'utf8',
    ),
);
for (const [path, name] of [
    ['resources/js/ai/core-application-notice.tsx', 'core-notice-test.mjs'],
    ['resources/js/platform/i18n.ts', 'core-notice-i18n.mjs'],
    ['resources/js/platform/ui-localization.tsx', 'core-notice-context.mjs'],
    ['resources/js/lib/locale-catalog.ts', 'core-notice-catalog.mjs'],
]) {
    const input = (
        await readFile(new URL('../../' + path, import.meta.url), 'utf8')
    )
        .replaceAll('@/platform/i18n', './core-notice-i18n.mjs')
        .replaceAll('@/lib/locale-catalog', './core-notice-catalog.mjs')
        .replaceAll("'./ui-localization'", "'./core-notice-context.mjs'")
        .replace(
            "import shippedLanguages from '../../../lang/catalogs/packs.json';",
            `const shippedLanguages = ${JSON.stringify(shipped)};`,
        );
    const output = new URL(name, base);
    await writeFile(
        output,
        ts.transpileModule(input, {
            compilerOptions: {
                module: ts.ModuleKind.ESNext,
                jsx: ts.JsxEmit.ReactJSX,
                target: ts.ScriptTarget.ES2022,
            },
        }).outputText,
    );
    generated.push(output);
}
try {
    const { default: Notice } = await import(
        new URL('core-notice-test.mjs', base)
    );
    const { UiLocalizationContext } = await import(
        new URL('core-notice-context.mjs', base)
    );
    const healthy = {
        state: 'evaluation_only',
        binding_present: true,
        production_entitlement: false,
        new_core_executions_blocked: false,
        history_readable_subject_to_authorization: true,
        admin_action: [],
    };
    const render = (locale, value, placement) =>
        renderToStaticMarkup(
            React.createElement(
                UiLocalizationContext.Provider,
                { value: { locale } },
                React.createElement(Notice, {
                    value,
                    pt: locale === 'pt_BR',
                    placement,
                }),
            ),
        );
    for (const locale of ['en', 'pt_BR']) {
        await test(`valid evaluation is a closed footer disclosure, not a transcript banner (${locale})`, () => {
            assert.equal(render(locale, healthy, 'main'), '');
            const html = render(locale, healthy, 'footer');
            assert.match(html, /<details[^>]*>/);
            assert.doesNotMatch(html, /<details[^>]*\sopen(?:[\s=>])/);
            assert.match(html, /<summary/);
            assert.match(
                html,
                locale === 'en'
                    ? /Core applied for evaluation/
                    : /Core aplicado para avaliação/,
            );
            assert.match(
                html,
                locale === 'en'
                    ? /not a commercial license/
                    : /não é licença comercial/,
            );
            assert.match(html, /focus-visible/);
        });
        await test(`blocked Core stays prominent and cannot be hidden in the footer (${locale})`, () => {
            const blocked = {
                ...healthy,
                state: 'legacy_binding_without_entitlement',
                new_core_executions_blocked: true,
            };
            const html = render(locale, blocked, 'main');
            assert.match(html, /role="status"/);
            assert.doesNotMatch(html, /<details/);
            assert.match(
                html,
                locale === 'en'
                    ? /New Core executions blocked/
                    : /Novas execuções Core bloqueadas/,
            );
            assert.match(
                html,
                locale === 'en'
                    ? /no automatic downgrade/
                    : /Não há downgrade automático/,
            );
            assert.equal(render(locale, blocked, 'footer'), '');
        });
        await test(`Community has no implied Core availability or rights (${locale})`, () => {
            assert.equal(
                render(locale, { ...healthy, binding_present: false }, 'main'),
                '',
            );
            assert.equal(
                render(
                    locale,
                    { ...healthy, binding_present: false },
                    'footer',
                ),
                '',
            );
            assert.equal(render(locale, undefined, 'footer'), '');
        });
    }
} finally {
    await Promise.all(generated.map((p) => unlink(p)));
}
