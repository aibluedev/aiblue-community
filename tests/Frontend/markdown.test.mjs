import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { existsSync, readFileSync } from 'node:fs';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const resources = new URL('../../resources/js/', import.meta.url);
const hook = registerHooks({
    resolve(specifier, context, nextResolve) {
        // This server-rendered test has no Inertia page. Other imports use the actual source.
        if (specifier === '@/hooks/use-chat-typography') {
            return {
                url: 'data:text/javascript,export const useChatTypography = () => ({ style: {} });',
                shortCircuit: true,
            };
        }
        const target = specifier.startsWith('@/')
            ? new URL(specifier.slice(2), resources)
            : context.parentURL?.startsWith(resources.href) &&
                specifier.startsWith('.')
              ? new URL(specifier, context.parentURL)
              : null;
        if (target) {
            for (const suffix of ['', '.ts', '.tsx']) {
                const file = new URL(target.href + suffix);
                if (
                    /\.(tsx?|json|css)$/.test(file.pathname) &&
                    existsSync(file)
                ) {
                    return nextResolve(
                        file.href,
                        file.pathname.endsWith('.json')
                            ? { ...context, importAttributes: { type: 'json' } }
                            : context,
                    );
                }
            }
        }
        return nextResolve(specifier, context);
    },
    load(url, context, nextLoad) {
        if (url.startsWith(resources.href) && /\.tsx?$/.test(url)) {
            return {
                format: 'module',
                source: ts.transpileModule(readFileSync(new URL(url), 'utf8'), {
                    compilerOptions: {
                        module: ts.ModuleKind.ESNext,
                        jsx: ts.JsxEmit.ReactJSX,
                        target: ts.ScriptTarget.ES2022,
                    },
                }).outputText,
                shortCircuit: true,
            };
        }
        if (url.startsWith(resources.href) && url.endsWith('.css')) {
            return { format: 'module', source: '', shortCircuit: true };
        }
        if (url === new URL('../../lang/catalogs/packs.json', resources).href) {
            return nextLoad(url, {
                ...context,
                importAttributes: { type: 'json' },
            });
        }
        return nextLoad(url, context);
    },
});
after(() => hook.deregister());
const { default: SafeMarkdown } = await import(
    new URL('ai/markdown.tsx', resources).href
);
const { UiLocalizationContext } = await import(
    new URL('platform/ui-localization.tsx', resources).href
);

await test('untrusted Markdown cannot execute HTML, unsafe URLs or remote images', () => {
    const html = renderToStaticMarkup(
        React.createElement(SafeMarkdown, {
            children:
                '<script>alert(1)</script>\n\n<img src="https://tracker.invalid/pixel" onerror="alert(1)">\n\n[bad](javascript:alert%281%29)\n![private image](https://tracker.invalid/secret)\n[ok](https://example.com)',
        }),
    );
    for (const bad of [
        '<script',
        '<img',
        'onerror=',
        'javascript:',
        'tracker.invalid',
    ])
        assert.equal(html.includes(bad), false);
    assert.match(html, /rel="noopener noreferrer"/);
    assert.match(html, /href="https:\/\/example.com"/);
});
await test('assistant Markdown preserves readable code, tables and escaped text', () => {
    const html = renderToStaticMarkup(
        React.createElement(SafeMarkdown, {
            children:
                '```js\nconst x = "<safe>";\n```\n\n| Stage | Fact |\n| --- | --- |\n| End | ZENITH-93 |',
        }),
    );
    assert.match(html, /<pre[^>]*><code/);
    assert.match(html, /&lt;safe&gt;/);
    assert.match(html, /<table>/);
    assert.match(html, /ZENITH-93/);
});
await test('the actual portable code renderer receives published Arabic labels without translating authored code', async () => {
    const render = (locale) =>
        renderToStaticMarkup(
            React.createElement(
                UiLocalizationContext.Provider,
                {
                    value: {
                        locale,
                        catalog: {
                            messages: {
                                community: {
                                    copy:
                                        locale === 'ar'
                                            ? 'نسخ الكود'
                                            : 'Copiar código',
                                },
                            },
                            aliases: { community: { 'Copy code': 'copy' } },
                            locale,
                            direction: locale === 'ar' ? 'rtl' : 'ltr',
                        },
                    },
                },
                React.createElement(SafeMarkdown, {
                    children: '```txt\nSIMULATED authored :name <safe>\n```',
                }),
            ),
        );
    assert.match(render('ar'), /نسخ الكود/);
    assert.match(render('pt_BR'), /Copiar código/);
    assert.match(render('ar'), /SIMULATED authored :name &lt;safe&gt;/);
    assert.match(
        renderToStaticMarkup(
            React.createElement(SafeMarkdown, {
                children: '```txt\nSIMULATED source\n```',
            }),
        ),
        /Copy code/,
    );
});
