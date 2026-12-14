import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const require = createRequire(import.meta.url);
const source = fs.readFileSync(
    new URL('../../resources/js/ai/model-discovery-panel.tsx', import.meta.url),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;
function render({
    status = 'current',
    defaultModel = 'fixture-old-default',
    available = false,
    configured = true,
    approval = false,
    pt = false,
} = {}) {
    const exports = {};
    vm.runInNewContext(code, {
        exports,
        require: (name) =>
            name === '@/platform/i18n'
                ? {
                      useT:
                          () =>
                          (en, br, vars = {}) =>
                              Object.entries(vars).reduce(
                                  (s, [k, v]) =>
                                      s.replaceAll(`:${k}`, String(v)),
                                  pt ? br : en,
                              ),
                  }
                : require(name),
    });
    return renderToStaticMarkup(
        React.createElement(exports.default, {
            provider: 'openai',
            defaultModel,
            reviewableIds: [],
            registry: {
                status,
                observed_at: '2026-11-26T20:00:00Z',
                models: [
                    {
                        provider: 'openai',
                        id: 'fixture-old-default',
                        state: available ? 'disabled' : 'unavailable',
                        operator_configured: configured,
                        available,
                        last_known_available: available,
                        ...(approval
                            ? { approval_revision: 'synthetic-reviewed' }
                            : {}),
                    },
                ],
            },
        }),
    );
}
void test('withdrawn saved default exposes an explicit existing selector action without selecting or submitting', () => {
    for (const pt of [false, true]) {
        const html = render({ pt });
        assert.match(html, /role="alert"/);
        assert.match(html, /fixture-old-default/);
        assert.match(html, /href="#default-model-openai"/);
        assert.match(
            html,
            pt
                ? /Nenhum substituto foi selecionado automaticamente/
                : /No replacement has been selected automatically/,
        );
        assert.doesNotMatch(html, /<form|<input|<select|type="submit"/);
    }
});
void test('stale discovery or another configured default does not falsely claim the saved default was withdrawn', () => {
    for (const data of [
        { status: 'stale' },
        { defaultModel: 'fixture-other' },
        { available: true },
    ]) {
        assert.doesNotMatch(render(data), /role="alert"|Review default model/);
    }
    assert.match(render({ status: 'stale' }), /reference only/);
    assert.doesNotMatch(
        render({ status: 'stale' }),
        /model verification is required before execution/,
    );
});
void test('a withdrawn inactive approval is labeled unavailable instead of approved and not enabled', () => {
    const withdrawn = render({ configured: false, approval: true });
    assert.match(withdrawn, /Unavailable/);
    assert.doesNotMatch(withdrawn, /Approved · not enabled/);
    assert.match(
        render({ configured: false, approval: true, available: true }),
        /Approved · not enabled/,
    );
});
