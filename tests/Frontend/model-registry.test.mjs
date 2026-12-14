import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const require = createRequire(import.meta.url);
const runtime = require('react/jsx-runtime');
const source = (path) =>
    fs.readFileSync(
        new URL(`../../resources/js/ai/${path}`, import.meta.url),
        'utf8',
    );
const compile = (input) =>
    ts.transpileModule(input, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
const translator =
    (pt) =>
    (en, br, vars = {}) =>
        Object.entries(vars).reduce(
            (text, [key, value]) => text.replaceAll(`:${key}`, String(value)),
            pt ? (br ?? en) : en,
        );
function panel(pt = false) {
    const exports = {};
    vm.runInNewContext(compile(source('model-discovery-panel.tsx')), {
        exports,
        require: (name) =>
            name === '@/platform/i18n'
                ? { useT: () => translator(pt) }
                : require(name),
    });
    return exports.default;
}
const model = (id, overrides = {}) => ({
    provider: 'openai',
    id,
    state: 'pending_review',
    operator_configured: false,
    available: true,
    last_known_available: true,
    ...overrides,
});
const registry = (models, overrides = {}) => ({
    status: 'current',
    observed_at: '2026-11-26T17:00:00+00:00',
    models,
    ...overrides,
});
const render = (value, reviewableIds = [], pt = false) =>
    renderToStaticMarkup(
        React.createElement(panel(pt), {
            registry: value,
            provider: 'openai',
            reviewableIds,
        }),
    );

void test('actual review panel distinguishes states, timestamp and explicit existing pricing controls in EN/PT', () => {
    for (const pt of [false, true]) {
        const html = render(
            registry([
                model('reviewed', {
                    state: 'approved',
                    operator_configured: true,
                }),
                model('disabled', {
                    state: 'disabled',
                    operator_configured: true,
                }),
                model('withdrawn', { state: 'unavailable', available: false }),
                model('new-compatible'),
            ]),
            ['reviewed', 'new-compatible'],
            pt,
        );
        assert.match(
            html,
            pt ? /Configurado pelo operador/ : /Configured by operator/,
        );
        assert.match(html, pt ? /Gastos desabilitados/ : /Spending disabled/);
        assert.match(html, pt ? /Indisponível/ : /Unavailable/);
        assert.match(html, pt ? /Revisão pendente/ : /Pending review/);
        assert.match(html, /2026-11-26T17:00:00\+00:00/);
        assert.match(html, /href="\/operator\/credit-economics"/);
        assert.match(
            html,
            pt
                ? /Preços desconhecidos não significam uso gratuito/
                : /Unknown prices do not mean free usage/,
        );
        assert.doesNotMatch(html, /<form|<input|type="submit"/);
    }
});

void test('only current available supported models link to existing settings; unknown and wrong-provider models remain read-only', () => {
    const html = render(
        registry([
            model('compatible'),
            model('unknown-protocol'),
            model('wrong-provider', { provider: 'xai' }),
        ]),
        ['compatible', 'wrong-provider'],
    );
    assert.match(html, /href="#model-settings-openai-compatible"/);
    assert.doesNotMatch(
        html,
        /href="#model-settings-openai-(unknown-protocol|wrong-provider)"/,
    );
    assert.match(html, /Adapter and capability review required/);
});

void test('stale and unavailable catalogs cannot advertise a review action or infer current availability', () => {
    const stale = render(
        registry(
            [model('retained', { state: 'unavailable', available: false })],
            { status: 'stale' },
        ),
        ['retained'],
    );
    assert.match(stale, /Refresh failed/);
    assert.match(stale, /reference only/);
    assert.match(stale, /Last successful discovery/);
    assert.doesNotMatch(stale, /href="#model-settings-/);
    const missing = render(
        registry([], { status: 'unavailable', observed_at: null }),
    );
    assert.match(missing, /No successful catalog observation/);
    assert.doesNotMatch(missing, /<time/);
    assert.equal(render(undefined), '');
});

void test('catalog rendering is bounded, configured models remain first, and input metadata is never mutated', () => {
    const input = registry([
        ...Array.from({ length: 70 }, (_, index) =>
            model(`discovered-${index}`),
        ),
        model('zz-existing', { operator_configured: true, state: 'approved' }),
    ]);
    const before = JSON.stringify(input);
    const html = render(input, ['zz-existing']);
    assert.equal((html.match(/<li /g) ?? []).length, 50);
    assert.match(html, /zz-existing/);
    assert.match(html, /first 50 of 71/);
    assert.equal(JSON.stringify(input), before);
});

function providerHarness(credential, response = {}, initialReview = null) {
    const exports = {},
        effects = [],
        setters = [],
        calls = [],
        forms = [],
        clicks = [];
    let hook = 0;
    let reviewSubmit;
    const Panel = panel();
    const native =
        (type) =>
        ({ children, asChild, ...props }) =>
            asChild ? children : React.createElement(type, props, children);
    const jsx =
        (fn) =>
        (type, props, ...rest) => {
            if (type === 'form') forms.push(props.onSubmit);
            return fn(type, props, ...rest);
        };
    vm.runInNewContext(compile(source('provider-settings.tsx')), {
        exports,
        require: (name) => {
            if (name === '@/platform/i18n')
                return { useT: () => translator(false) };
            if (name === 'lucide-react')
                return { CheckCircle: native('svg'), KeyRound: native('svg') };
            if (name === 'react')
                return {
                    useState: (initial) => {
                        const index = hook++;
                        setters[index] = [];
                        return [
                            index === 10 ? initialReview : initial,
                            (value) => setters[index].push(value),
                        ];
                    },
                    useRef: (current) => ({ current }),
                    useEffect: (effect) => effects.push(effect),
                };
            if (name === 'react/jsx-runtime')
                return {
                    ...runtime,
                    jsx: jsx(runtime.jsx),
                    jsxs: jsx(runtime.jsxs),
                };
            if (name === '@inertiajs/react')
                return { Link: native('a'), router: { reload: () => {} } };
            if (name === '@/ai/model-discovery-panel')
                return { default: Panel };
            // Scheduled sync has its own tests and must not share the parent's simulated hook state.
            if (name === '@/ai/model-sync-controls')
                return { default: () => null };
            if (name === '@/ai/model-approval-form')
                return {
                    default: (props) => {
                        reviewSubmit = props.onApprove;
                        return null;
                    },
                };
            if (name === '@/ai/api')
                return {
                    base: () => '/tenants/SYNTHETIC/workspaces/SYNTHETIC',
                    humanError: (message) => message,
                    api: async (url, body) => {
                        calls.push({ url, body });
                        return {
                            verified: true,
                            suggested_models: [
                                {
                                    id: 'new-reviewed',
                                    tools: false,
                                    web_search: false,
                                    context_tokens: 16000,
                                    max_output_tokens: 200,
                                },
                            ],
                            suggested_default: 'new-reviewed',
                            registry: registry([model('new-reviewed')]),
                            ...response,
                        };
                    },
                };
            if (name === '@/components/ui/button')
                return {
                    Button: (props) => {
                        if (props.onClick) clicks.push(props.onClick);
                        return native('button')(props);
                    },
                };
            if (name === '@/components/ui/input')
                return { Input: native('input') };
            if (name === '@/components/ui/label')
                return { Label: native('label') };
            if (name === '@/components/ui/spinner')
                return { Spinner: native('span') };
            return require(name);
        },
        fetch: () => {
            throw Error('No external request allowed');
        },
    });
    const html = renderToStaticMarkup(
        React.createElement(exports.default, {
            workspace: { id: 'SYNTHETIC' },
            credential,
        }),
    );
    return { effects, setters, calls, forms, clicks, html, reviewSubmit };
}
const emptyCredential = {
    present: true,
    provider: 'openai',
    models: [],
    default_model: null,
    spending_enabled: false,
    configuration_version: 'existing-cas-version',
    token_limit: 12345,
};
const drain = () => new Promise((resolve) => setImmediate(resolve));

void test('actual credential component mounting does not issue metadata requests or pick a draft/default model', async () => {
    const h = providerHarness(emptyCredential);
    for (const effect of h.effects) effect();
    await drain();
    assert.equal(h.calls.length, 0);
    assert.equal(h.setters[5].length, 0);
    assert.equal(h.setters[6].length, 0);
});

void test('explicit discovery uses existing verify action without selecting a model/default or authorizing spending', async () => {
    const h = providerHarness(emptyCredential);
    assert.equal(h.clicks.length, 1);
    h.clicks[0]();
    await drain();
    assert.equal(h.calls.length, 1);
    assert.match(h.calls[0].url, /\/credentials\/openai\/verify$/);
    assert.equal(Object.keys(h.calls[0].body).length, 0);
    assert.equal(h.setters[5].length, 0);
    assert.equal(h.setters[6].length, 0);
    assert.equal(h.setters[8].length, 0);
});

void test('failed manual refresh publishes the stale registry without changing draft, default or spend', async () => {
    const stale = registry(
        [model('retained', { state: 'unavailable', available: false })],
        { status: 'stale' },
    );
    const h = providerHarness(emptyCredential, {
        verified: false,
        registry: stale,
        diagnostic: { code: 'openai_transport_failed' },
    });
    h.clicks[0]();
    await drain();
    assert.equal(h.calls.length, 1);
    assert.equal(h.setters[9][0].status, 'stale');
    assert.equal(h.setters[5].length, 0);
    assert.equal(h.setters[6].length, 0);
    assert.equal(h.setters[8].length, 0);
});

void test('existing model save keeps CAS, default, budget and spending controls, then separately verifies metadata', async () => {
    const credential = {
        ...emptyCredential,
        models: [
            {
                id: 'existing-reviewed',
                tools: false,
                web_search: false,
                context_tokens: 16000,
                max_output_tokens: 200,
            },
        ],
        default_model: 'existing-reviewed',
    };
    const h = providerHarness(credential);
    assert.match(h.html, /id="model-settings-openai-existing-reviewed"/);
    h.forms[1]({ preventDefault() {} });
    await drain();
    assert.equal(h.calls.length, 2);
    assert.match(h.calls[0].url, /\/models$/);
    assert.equal(
        h.calls[0].body.expected_configuration_version,
        'existing-cas-version',
    );
    assert.equal(h.calls[0].body.default_model, 'existing-reviewed');
    assert.equal(h.calls[0].body.token_limit, 12345);
    assert.equal(h.calls[0].body.spending_enabled, false);
    assert.match(h.calls[1].url, /\/verify$/);
});

void test('explicit metadata approval uses reviewed CAS and never changes configured models default or spend', async () => {
    const candidate = {
        model: 'new-reviewed',
        provider: 'openai',
        protocol: 'Responses/v1',
        limits: {},
        previous: null,
        rates: [],
        configuration_version: 'review-cas-version',
    };
    const h = providerHarness(
        emptyCredential,
        {
            suggested_models: [{ id: 'new-reviewed' }],
            discovery: {
                registry: registry([
                    model('new-reviewed', {
                        state: 'disabled',
                        approval_revision: 'approved-digest',
                    }),
                ]),
            },
            configuration_version: 'after-approval-version',
        },
        candidate,
    );
    assert.equal(typeof h.reviewSubmit, 'function');
    await h.reviewSubmit({
        model: 'new-reviewed',
        protocol: 'Responses/v1',
        tools: false,
        web_search: false,
        context_limit: 16000,
        output_limit: 200,
        source_reference: 'https://developers.openai.com/api/docs/models',
        source_date: '2026-11-26',
        rate_id: 'synthetic-published-rate',
        confirmed: true,
    });
    assert.equal(h.calls.length, 1);
    assert.match(h.calls[0].url, /\/approve-model$/);
    assert.equal(
        h.calls[0].body.expected_configuration_version,
        'review-cas-version',
    );
    assert.equal(h.calls[0].body.tools, false);
    assert.equal(h.calls[0].body.web_search, false);
    assert.equal(h.setters[5].length, 0);
    assert.equal(h.setters[6].length, 0);
    assert.equal(h.setters[8].length, 0);
    assert.equal(h.setters[11][0], 'after-approval-version');
});
