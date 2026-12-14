import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';
import {
    starterProjectPath,
    validStarterCredits,
} from '../../resources/js/credits/public-starter.ts';

const require = createRequire(import.meta.url);
const source = fs.readFileSync(
    new URL(
        '../../resources/js/credits/public-starter-wizard.tsx',
        import.meta.url,
    ),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;
const selection =
    '11111111-1111-4111-8111-111111111111/22222222-2222-4222-8222-222222222222/33333333-3333-4333-8333-333333333333';
function render(reason = null, pt = false) {
    const exports = {};
    const native =
        (type) =>
        ({ children, ...props }) =>
            React.createElement(type, props, children);
    vm.runInNewContext(code, {
        exports,
        require: (name) => {
            if (name === '@/platform/i18n')
                return { useT: () => (en, br) => (pt ? br : en) };
            if (name === 'react') return { useState: () => [1, () => {}] };
            if (name === '@inertiajs/react') return { Link: native('a') };
            if (name === '@/components/ui/button')
                return { Button: native('button') };
            if (name === '@/components/ui/input')
                return { Input: native('input') };
            if (name === './free-simulator') return { default: () => null };
            if (name === './public-starter')
                return { starterProjectPath, validStarterCredits };
            return require(name);
        },
        fetch: () => {
            throw Error('A read-only readiness explanation must not fetch');
        },
    });
    const readiness = {
        state: 'ready',
        reason: null,
        checks: {
            operator: true,
            project: true,
            provider: true,
            metering: true,
            funding: true,
        },
        models: [{ provider: 'anthropic', id: 'existing-authorized-model' }],
        blocked_models: reason
            ? [{ provider: 'anthropic', id: 'governed-needs-review', reason }]
            : [],
        landing: starterProjectPath(selection),
    };
    return renderToStaticMarkup(
        React.createElement(exports.default, {
            options: {
                version: 3,
                registration: 'verified',
                selection,
                credits: 250,
                default_plan: { id: 'free', name: 'Free', version: 1 },
                projects: [
                    {
                        id: selection,
                        label: 'Synthetic permitted project',
                        readiness,
                    },
                ],
            },
            project: selection,
            credits: '250',
            onProject() {},
            onCredits() {},
            onStepChange() {},
        }),
    );
}

void test('operator sees the governed price review cause while the other authorized model remains ready', () => {
    for (const pt of [false, true]) {
        const html = render('model_rate_review_required', pt);
        assert.match(html, /existing-authorized-model/);
        assert.match(html, /governed-needs-review/);
        assert.match(
            html,
            pt ? /O preço publicado mudou/ : /Published pricing changed/,
        );
        assert.match(
            html,
            pt
                ? /não são oferecidos a novos usuários/
                : /not offered to new users/,
        );
    }
});

void test('expired or corrupt approval has actionable wording and no warning is invented for a static-only ready offer', () => {
    assert.match(
        render('model_rate_not_effective'),
        /expired or not yet effective/,
    );
    assert.match(
        render('model_approval_integrity_failed'),
        /approval or price needs verification/,
    );
    assert.doesNotMatch(render(), /Some configured models need review/);
});
