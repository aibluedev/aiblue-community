import test from 'node:test';
import assert from 'node:assert/strict';
import { onboardingSteps } from '../../resources/js/lib/onboarding-guide.ts';

void test('user guidance contains no operator-only destinations', () => {
    const user = onboardingSteps('user');
    assert.deepEqual(
        user.map((step) => step.id),
        ['workspace', 'usage'],
    );
    assert.ok(user.every((step) => !step.href.startsWith('/operator')));
    assert.deepEqual(onboardingSteps(undefined), user);
});

void test('operator guidance reuses specific existing configuration pages', () => {
    assert.deepEqual(
        onboardingSteps('operator').map((step) => step.href),
        [
            '/settings/security',
            '/operator/installation',
            '/dashboard',
            '/operator/credit-economics',
            '/operator/user-policy',
        ],
    );
    for (const audience of ['operator', 'user']) {
        const steps = onboardingSteps(audience);
        assert.equal(new Set(steps.map((step) => step.id)).size, steps.length);
        for (const step of steps) {
            assert.match(step.href, /^\/(?!\/)[a-z/-]+$/);
            assert.equal(step.href.includes('?'), false);
            assert.ok(step.title.every((value) => value.length > 0));
            assert.ok(step.description.every((value) => value.length > 0));
        }
    }
});

// Render the actual component. Only navigation and localization adapters are mocked;
// this is not browser, authentication, enrollment or provider acceptance.
import { readFileSync } from 'node:fs';
import Module, { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
const dependencyRequire = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES ??
        new URL('../../package.json', import.meta.url),
);
const React = dependencyRequire('react');
const { renderToStaticMarkup } = dependencyRequire('react-dom/server');
const ts = dependencyRequire('typescript');
const source = new URL(
    '../../resources/js/components/onboarding-guide.tsx',
    import.meta.url,
);
const output = ts.transpileModule(readFileSync(source, 'utf8'), {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        jsx: ts.JsxEmit.ReactJSX,
    },
}).outputText;
function renderGuide(audience, language) {
    const component = new Module(fileURLToPath(source));
    component.require = (name) => {
        if (name === '@/lib/onboarding-guide') return { onboardingSteps };
        if (name === '@/platform/i18n')
            return { useT: () => (en, pt) => (language === 'pt_BR' ? pt : en) };
        if (name === '@inertiajs/react')
            return {
                Link: ({ href, children, className }) =>
                    React.createElement('a', { href, className }, children),
            };
        return dependencyRequire(name);
    };
    component._compile(output, fileURLToPath(source));
    return renderToStaticMarkup(
        React.createElement(component.exports.default, { audience }),
    );
}

void test('rendered user guide stays read-only and does not expose operator links', () => {
    for (const language of ['en', 'pt_BR']) {
        const html = renderGuide('user', language);
        assert.doesNotMatch(
            html,
            /href="\/operator|<form|<button|<input|<script|<details[^>]*\sopen/,
        );
        assert.match(html, /href="\/settings\/usage"/);
        assert.match(html, /href="\/dashboard"/);
        assert.match(html, /<summary/);
        assert.match(
            html,
            language === 'pt_BR'
                ? /Antes da sua primeira resposta/
                : /Before your first response/,
        );
    }
});

void test('rendered operator guidance never represents setup as completed or triggers mutations', () => {
    for (const language of ['en', 'pt_BR']) {
        const html = renderGuide('operator', language);
        assert.match(html, /href="\/operator\/user-policy"/);
        assert.match(html, /href="\/operator\/credit-economics"/);
        assert.doesNotMatch(html, /<form|<button|<input|<script/);
        assert.match(
            html,
            language === 'pt_BR'
                ? /não habilita gastos/
                : /does not enable spending/,
        );
        assert.match(
            html,
            language === 'pt_BR'
                ? /não um registro de configuração concluída/
                : /not a record of completed setup/,
        );
    }
});
