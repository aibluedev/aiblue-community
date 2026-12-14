import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';
import React from 'react';
import * as jsxRuntime from 'react/jsx-runtime';
import { renderToStaticMarkup } from 'react-dom/server';
import { Check, ShieldCheck } from 'lucide-react';

const root = new URL('../../', import.meta.url);
const files = {
    catalog: 'resources/js/lib/locale-catalog.ts',
    context: 'resources/js/platform/ui-localization.tsx',
    i18n: 'resources/js/platform/i18n.ts',
    purchase: 'resources/js/extensions/purchase-ui.tsx',
};
const modules = new Map();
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
            if (id === 'lucide-react') return { Check, ShieldCheck };
            if (id === '@/lib/locale-catalog') return load('catalog');
            if (id === './ui-localization') return load('context');
            if (id === '@/platform/i18n') return load('i18n');
            if (id === '../../../lang/catalogs/packs.json')
                return JSON.parse(
                    fs.readFileSync(new URL('lang/catalogs/packs.json', root)),
                );
            throw new Error(`Unexpected public summary dependency ${id}`);
        },
    });
    modules.set(name, exports);
    return exports;
}
const { Money, ReviewQuote, ReferencePrice } = load('purchase');
const { UiLocalizationContext } = load('context');
const sourceCatalog = JSON.parse(
    fs.readFileSync(new URL('lang/catalogs/community.source.json', root)),
);
function render(component, props, locale = 'en', override) {
    const pack = JSON.parse(
        fs.readFileSync(new URL(`lang/packs/${locale}.json`, root)),
    );
    const catalog = {
        locale,
        direction: 'ltr',
        version: 'synthetic-readonly-acceptance',
        messages: pack.messages,
        aliases: { community: sourceCatalog.aliases },
        languages: [],
    };
    if (override)
        catalog.messages = {
            ...catalog.messages,
            community: { ...catalog.messages.community, ...override },
        };
    return renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            { value: { locale, catalog } },
            React.createElement(component, props),
        ),
    );
}
// Synthetic values exercise the public Quote contract only. No launch catalog,
// real offer, order, payment, entitlement or purchase action is created.
const quote = {
    product_id: 'fixture.product',
    name: 'Synthetic public-contract fixture',
    amount: 11900,
    currency: 'USD',
    months: null,
    renewal: 'Fixture terms remain authoritative.',
    seller: 'Fixture merchant',
};

await test('actual Money preserves minor-unit values and existing locale/currency precision without recomputing a commercial offer', () => {
    assert.equal(render(Money, { amount: 11900, currency: 'USD' }), '$119.00');
    assert.equal(render(Money, { amount: 59500, currency: 'BRL' }), 'R$595.00');
    assert.equal(render(Money, { amount: 100, currency: 'JPY' }), '¥100');
    assert.equal(
        render(Money, { amount: 12345, currency: 'KWD' }),
        'KWD 12.345',
    );
    assert.equal(
        render(Money, { amount: 11900, currency: 'USD' }, 'pt_BR'),
        'US$ 119,00',
    );
    assert.equal(
        render(Money, { amount: 11900, currency: 'USD' }, 'es'),
        '119,00 US$',
    );
});

await test('actual review keeps server quote money, destination, seller and terms visible; one-time and duration remain distinct', () => {
    const once = render(ReviewQuote, {
        quote,
        destination: 'Original authorized destination',
    });
    for (const value of [
        '$119.00',
        'USD',
        'One-time payment',
        quote.renewal,
        quote.seller,
        'Original authorized destination',
    ])
        assert.ok(once.includes(value), value);
    assert.ok(!once.includes('<button'));
    assert.ok(!once.includes('<form'));
    assert.ok(!once.includes('href='));
    const duration = render(ReviewQuote, { quote: { ...quote, months: 6 } });
    assert.ok(!duration.includes('One-time payment'));
    assert.ok(duration.includes('6 months'));
    assert.ok(duration.includes(quote.renewal));
});

await test('sandbox/reference notices resolve through actual LanguagePacks/CatalogRegistry aliases in EN/PT-BR/ES and honor operator wording', () => {
    const expected = {
        en: 'Private sandbox offer',
        pt_BR: 'Oferta privada de teste',
        es: 'Oferta privada del entorno de pruebas',
    };
    for (const locale of Object.keys(expected)) {
        const markup = render(
            ReviewQuote,
            {
                quote: {
                    ...quote,
                    test_only: true,
                    price_reference: {
                        amount: 11900,
                        currency: 'USD',
                        valid_until: 1800000000,
                        synthetic: true,
                    },
                },
            },
            locale,
        );
        assert.ok(markup.includes(expected[locale]), locale);
        assert.ok(!markup.includes('extensions.seller'));
        assert.ok(!markup.includes('extensions.months'));
        assert.ok(markup.includes('119'));
        assert.ok(!markup.includes('NaN'));
    }
    const alias =
        sourceCatalog.aliases[
            'Private sandbox offer\u0000Oferta privada de teste'
        ];
    assert.ok(alias);
    const customized = render(
        ReviewQuote,
        { quote: { ...quote, test_only: true } },
        'es',
        { [alias]: 'Operator-controlled sandbox notice' },
    );
    assert.ok(customized.includes('Operator-controlled sandbox notice'));
    const fixed = render(ReferencePrice, {
        reference: { amount: 11900, currency: 'USD', fixed: true },
    });
    assert.ok(fixed.includes('Reference price'));
    assert.ok(!fixed.includes('Valid for a new purchase until'));
    assert.ok(!fixed.includes('Synthetic exchange'));
});

await test('merchant-controlled labels and destination remain literal React text, never executable links or payment actions', () => {
    const markup = render(ReviewQuote, {
        quote: {
            ...quote,
            name: '<script>fixture</script>',
            seller: '<svg onload=fixture()>',
            renewal: 'javascript:fixture()',
        },
        destination: '<img src=x onerror=fixture()>',
    });
    assert.ok(markup.includes('&lt;script&gt;fixture&lt;/script&gt;'));
    assert.ok(markup.includes('&lt;svg onload=fixture()&gt;'));
    assert.ok(markup.includes('&lt;img src=x onerror=fixture()&gt;'));
    for (const executable of [
        '<script',
        '<svg onload',
        '<img ',
        '<a ',
        '<form',
        '<button',
    ])
        assert.ok(!markup.includes(executable), executable);
    assert.ok(markup.includes('javascript:fixture()')); // Literal text is not promoted into an href/action.
});
