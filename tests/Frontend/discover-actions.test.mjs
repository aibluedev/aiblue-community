import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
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
import { Check, ShieldCheck } from 'lucide-react';

const root = new URL('../../', import.meta.url);
const files = {
    catalog: 'resources/js/extensions/catalog.ts',
    actions: 'resources/js/extensions/offer-actions.ts',
    view: 'resources/js/extensions/discover-actions.tsx',
    purchase: 'resources/js/extensions/purchase-ui.tsx',
    locale: 'resources/js/lib/locale-catalog.ts',
    context: 'resources/js/platform/ui-localization.tsx',
    i18n: 'resources/js/platform/i18n.ts',
    button: 'resources/js/components/ui/button.tsx',
    utils: 'resources/js/lib/utils.ts',
};
const modules = new Map();
const Link = React.forwardRef(({ children, ...props }, ref) =>
    React.createElement(
        'a',
        { ...props, ref, 'data-inertia-boundary': 'inert-test' },
        children,
    ),
);
function load(name) {
    if (modules.has(name)) return modules.get(name);
    const exports = {};
    const output = ts.transpileModule(
        readFileSync(new URL(files[name], root), 'utf8'),
        {
            compilerOptions: {
                module: ts.ModuleKind.CommonJS,
                target: ts.ScriptTarget.ES2022,
                jsx: ts.JsxEmit.ReactJSX,
            },
        },
    ).outputText;
    const names = {
        './catalog': 'catalog',
        './offer-actions': 'actions',
        './purchase-ui': 'purchase',
        '@/platform/i18n': 'i18n',
        '@/lib/locale-catalog': 'locale',
        './ui-localization': 'context',
        '@/components/ui/button': 'button',
        '@/lib/utils': 'utils',
    };
    vm.runInNewContext(output, {
        exports,
        URL,
        Intl,
        require(id) {
            if (names[id]) return load(names[id]);
            if (id === 'react') return React;
            if (id === 'react/jsx-runtime') return jsxRuntime;
            if (id === '@inertiajs/react') return { Link };
            if (id === '@radix-ui/react-slot') return { Slot };
            if (id === 'class-variance-authority') return { cva };
            if (id === 'clsx') return { clsx };
            if (id === 'tailwind-merge') return { twMerge };
            if (id === 'lucide-react') return { Check, ShieldCheck };
            if (id === '../../../lang/catalogs/packs.json')
                return JSON.parse(
                    readFileSync(new URL('lang/catalogs/packs.json', root)),
                );
            throw Error(`Unexpected actual CTA dependency ${id}`);
        },
    });
    modules.set(name, exports);
    return exports;
}
const { default: DiscoverActions } = load('view');
const { nextOfferExpiry } = load('actions');
const { UiLocalizationContext } = load('context');
const now = 1800000000,
    id = '12345678-1234-1234-1234-123456789012';
const product = {
    id: 'fixture.product',
    name: 'TEST fixture only',
    included: false,
    planned: false,
    category: 'skill',
    requires_core: false,
    dependencies_satisfied: true,
    code_available: false,
    version: null,
    registered: false,
    active: false,
    revision: null,
    entitled: false,
    entitlement_status: null,
    offers: [],
};
function offer(action = 'buy', mode = 'sandbox') {
    const record = {
        id,
        product_id: product.id,
        amount: 12345,
        currency: 'USD',
        months: null,
        checkout_url: '/official-store/offers/' + id,
        mode,
    };
    const subject = {
        offer_id: id,
        product_id: product.id,
        amount: record.amount,
        currency: record.currency,
        months: null,
        checkout_url: record.checkout_url,
        action,
        mode,
        expires_at: now + 300,
    };
    return {
        ...record,
        purchase_action: {
            schema: 'aiblue.offer-action.v1',
            subject,
            binding_sha256: createHash('sha256')
                .update(JSON.stringify(subject))
                .digest('hex'),
            qualification: {
                state: 'accepted',
                receipt_sha256: 'a'.repeat(64),
            },
        },
    };
}
function render(p = product, extra = {}) {
    let tree;
    const calls = [];
    const props = {
        product: p,
        canManage: true,
        operator: true,
        now,
        onMutate: (operation) => calls.push(operation),
        ...extra,
    };
    function Capture() {
        tree = DiscoverActions(props);
        return tree;
    }
    const html = renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            { value: { locale: 'en' } },
            React.createElement(Capture),
        ),
    );
    return { html, tree, calls };
}
const walk = (node, predicate) =>
    Array.isArray(node)
        ? node.flatMap((value) => walk(value, predicate))
        : !node || typeof node !== 'object'
          ? []
          : [
                ...(predicate(node) ? [node] : []),
                ...walk(node.props?.children, predicate),
            ];

await test('actual Discover component has no operational button/href for current legacy or unqualified offer metadata', () => {
    const unqualified = offer();
    delete unqualified.purchase_action;
    const { html, calls } = render({ ...product, offers: [unqualified] });
    assert.ok(
        html.includes(
            'No qualified purchase action is available for this offer.',
        ),
    );
    assert.ok(!/<(?:a|button)\b/.test(html));
    assert.deepEqual(calls, []);
});

await test('explicit sandbox paths and admitted sandbox metadata render Review test offer, never Buy or subscription', () => {
    for (const p of [
        { ...product, sandbox_offer_links: ['/existing/test/review'] },
        { ...product, offers: [offer('subscribe')] },
    ]) {
        const { html, calls } = render(p);
        assert.ok(html.includes('Review test offer'));
        assert.ok(!/>Buy</.test(html));
        assert.ok(!/>Subscribe</.test(html));
        assert.deepEqual(calls, []);
    }
});

await test('explicit qualified action labels are independent and safely linked; TEST-only live-label fixtures never perform checkout', () => {
    const labels = {
        buy: 'Buy',
        subscribe: 'Subscribe',
        free_trial: 'Free trial',
        contact_sales: 'Contact sales',
    };
    for (const [kind, label] of Object.entries(labels)) {
        const { html, calls } = render({
            ...product,
            offers: [offer(kind, 'live')],
        });
        if (typeof label !== 'string')
            throw new TypeError('Invalid test label');
        assert.ok(html.includes('>' + label + '<'));
        assert.ok(html.includes('href="/official-store/offers/' + id));
        assert.deepEqual(calls, []);
    }
});

await test('real installed action rendering preserves Manage navigation and only invokes existing install/activation callbacks on explicit click', () => {
    const existing = {
        ...product,
        entitled: true,
        code_available: true,
        version: '1.2.3',
        activation_known: true,
    };
    for (const [state, operation, label] of [
        [existing, 'register', 'Install'],
        [
            {
                ...existing,
                registered: true,
                installed_version: '1.2.3',
                revision: id,
            },
            'activate',
            'Activate',
        ],
    ]) {
        const { tree, calls, html } = render(state);
        if (typeof label !== 'string')
            throw new TypeError('Invalid test label');
        assert.ok(html.includes('>' + label + '<'));
        assert.deepEqual(calls, []);
        walk(
            tree,
            (value) => typeof value.props?.onClick === 'function',
        )[0].props.onClick();
        assert.deepEqual(calls, [operation]);
        const busy = render(state, { busy: true }).html;
        assert.ok(/<button\b[^>]*\sdisabled(?:=|\s|>)/.test(busy));
    }
    const managed = render({
        ...existing,
        id: 'official.vertical-crm',
        active: true,
        configuration_available: true,
        configuration: '/existing/crm/today',
    });
    assert.ok(managed.html.includes('Manage'));
    assert.ok(managed.html.includes('href="/existing/crm/today"'));
    assert.ok(!managed.html.includes('data-inertia-boundary'));
    const unavailable = render({
        ...existing,
        registered: true,
        installed_version: '1.2.2',
        revision: id,
    }).html;
    assert.ok(
        unavailable.includes(
            'An extension update requires a verified supported plan.',
        ),
    );
    assert.ok(!unavailable.includes('/settings/updates'));
});

await test('expired actions disappear and only admitted future records schedule the single page clock; page legacy CTA branches are removed', () => {
    const p = { ...product, offers: [offer()] };
    assert.equal(nextOfferExpiry([product], now), null);
    assert.equal(nextOfferExpiry([p], now), now + 300);
    assert.equal(nextOfferExpiry([p], now + 300), null);
    assert.ok(!/<(?:a|button)\b/.test(render(p, { now: now + 300 }).html));
    const page = readFileSync(
        new URL('resources/js/pages/extensions/index.tsx', root),
        'utf8',
    );
    const ast = ts.createSourceFile(
        'index.tsx',
        page,
        ts.ScriptTarget.ES2022,
        true,
        ts.ScriptKind.TSX,
    );
    assert.equal(ast.parseDiagnostics.length, 0);
    assert.equal((page.match(/<DiscoverActions\b/g) ?? []).length, 2);
    for (const forbidden of [
        'Subscribe to Core',
        'href={o.checkout_url}',
        'href={p.offers[0].checkout_url}',
        'href={p.external_offer.url}',
        'Update platform',
    ])
        assert.ok(!page.includes(forbidden), forbidden);
    assert.ok(page.includes('nextOfferExpiry(center.products, offerNow)'));
    assert.ok(page.includes('window.clearTimeout(timer)'));
    assert.ok(page.includes('navigation.discover'));
    assert.ok(page.includes('p.installed_version')); // Retained shell/version semantics.
});
