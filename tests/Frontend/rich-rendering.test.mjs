import assert from 'node:assert/strict';
import { test, after } from 'node:test';
import {
    mkdtemp,
    mkdir,
    readFile,
    writeFile,
    readdir,
    symlink,
    rm,
    copyFile,
} from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { unified } from 'unified';
import remarkParse from 'remark-parse';
import remarkGfm from 'remark-gfm';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const runtime = await mkdtemp(join(tmpdir(), 'aiblue-rich-render-test-'));
await symlink(resolve(root, 'node_modules'), join(runtime, 'node_modules'));
await writeFile(join(runtime, 'package.json'), '{"type":"module"}');
after(async () => {
    await rm(runtime, { recursive: true, force: true });
});
const modules = [
    'lib/rich-response/parse.ts',
    'lib/rich-response/semantic.ts',
    'lib/locale-catalog.ts',
    'platform/ui-localization.tsx',
    'components/chat/rich-response/use-rich-text.ts',
    'lib/rich-response/projection.ts',
    'lib/rich-response/remark.ts',
    'components/chat/rich-response/math.tsx',
    'components/chat/rich-response/flow.tsx',
    'components/chat/rich-response/view.tsx',
    'components/chat/rich-response/presentation.tsx',
    'ai/markdown.tsx',
];
for (const name of modules) {
    const source = await readFile(join(root, 'resources/js', name), 'utf8');
    const output = ts
        .transpileModule(source, {
            compilerOptions: {
                jsx: ts.JsxEmit.ReactJSX,
                target: ts.ScriptTarget.ESNext,
                module: ts.ModuleKind.ESNext,
            },
        })
        .outputText.replace("import './rich-palette.css';", '')
        .replaceAll('@/components/code-block', './code-block-stub')
        .replaceAll('@/platform/i18n', './locale-stub')
        .replaceAll('@/lib/locale-catalog', '../lib/locale-catalog')
        .replaceAll('@/hooks/use-chat-typography', './typography-stub')
        .replaceAll(
            '@/components/chat/rich-response/presentation',
            '../components/chat/rich-response/view',
        )
        .replaceAll('@/lib/rich-response/', '../lib/rich-response/')
        .replace(
            /(from ['"])(\.\.?\/[^'"]+)(['"])/g,
            (_, before, path, after) =>
                `${before}${path.endsWith('.json') ? path : `${path}.js`}${after}`,
        )
        .replaceAll("import('./view')", "import('./view.js')");
    const destination = join(runtime, name.replace(/\.tsx?$/, '.js'));
    await mkdir(dirname(destination), { recursive: true });
    await writeFile(destination, output);
}
await copyFile(
    join(root, 'resources/js/lib/rich-response/rich-block.schema.json'),
    join(runtime, 'lib/rich-response/rich-block.schema.json'),
);
await writeFile(
    join(runtime, 'ai/locale-stub.js'),
    'export const useLocale = () => "en";',
);
await writeFile(
    join(runtime, 'ai/code-block-stub.js'),
    'import {createElement} from "react";export default ({children})=>createElement("pre", null, children);',
);
await writeFile(
    join(runtime, 'ai/typography-stub.js'),
    'export const useChatTypography = () => ({style: {fontSize: "18px"}});',
);
const { default: Presentation } = await import(
    pathToFileURL(
        join(runtime, 'components/chat/rich-response/presentation.js'),
    )
);
const { default: View } = await import(
    pathToFileURL(join(runtime, 'components/chat/rich-response/view.js'))
);
const { default: SafeMarkdown } = await import(
    pathToFileURL(join(runtime, 'ai/markdown.js'))
);
const { validateRichPayload } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/parse.js'))
);
const { richText } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/projection.js'))
);
const { richRemark } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/remark.js'))
);
const { mathExpression } = await import(
    pathToFileURL(join(runtime, 'components/chat/rich-response/math.js'))
);
const corpus = resolve(root, 'tests/Frontend/fixtures/rich-response');
const load = (name) => readFile(join(corpus, name), 'utf8');
const markdown = (body) => React.createElement(SafeMarkdown, null, body);
const render = (block, locale = 'en') =>
    renderToStaticMarkup(
        React.createElement(View, { block, markdown, locale }),
    );
const fenced = (raw) => `\`\`\`aiblue-rich\n${raw}\n\`\`\``;

for (const name of await readdir(join(corpus, 'valid'))) {
    await test(`native render and literal projection: original ${name}`, async () => {
        const { block } = validateRichPayload(await load(`valid/${name}`));
        const markup = render(block);
        assert.ok(markup.includes(`data-rich-kind="${block.type}"`));
        assert.ok(richText(block).trim());
        assert.ok(!/<script|<iframe|<img|<[a-z][^>]*\sonerror=/i.test(markup));
    });
}
await test('actual SafeMarkdown integration enhances only assistant root fences and preserves prose', async () => {
    const source = `Before\n\n${fenced(await load('valid/callout.json'))}\n\nAfter`;
    const inert = renderToStaticMarkup(
        React.createElement(SafeMarkdown, null, source),
    );
    const enhanced = renderToStaticMarkup(
        React.createElement(SafeMarkdown, { assistant: true }, source),
    );
    assert.ok(!inert.includes('data-rich-kind'));
    assert.ok(enhanced.includes('data-rich-kind="callout"'));
    assert.ok(enhanced.includes('Before') && enhanced.includes('After'));
    for (const nested of [
        source
            .split('\n')
            .map((line) => `> ${line}`)
            .join('\n'),
        `\`\`\`\`text\n${source}\n\`\`\`\``,
    ])
        assert.ok(
            !renderToStaticMarkup(
                React.createElement(SafeMarkdown, { assistant: true }, nested),
            ).includes('data-rich-kind'),
        );
});
await test('all original invalid fixtures remain inert in actual Markdown pipeline', async () => {
    for (const name of await readdir(join(corpus, 'invalid'))) {
        const markup = renderToStaticMarkup(
            React.createElement(
                SafeMarkdown,
                { assistant: true },
                fenced(await load(`invalid/${name}`)),
            ),
        );
        assert.ok(!markup.includes('data-rich-kind'), name);
        assert.ok(markup.includes('<pre>'), name);
    }
});
await test('Markdown bodies cannot recursively expand rich blocks, HTML, image transports or unsafe links', async () => {
    const block = JSON.parse(await load('valid/callout.json'));
    block.body = `${fenced(await load('valid/table.json'))}\n\n<script>alert(1)</script>\n\n![remote](https://example.invalid/image)\n\n[unsafe](javascript:alert(1))`;
    const markup = render(block);
    assert.equal((markup.match(/data-rich-kind/g) ?? []).length, 1);
    assert.ok(!/<script|<img|href="javascript:/i.test(markup));
});
await test('chart keeps negative values, zero and null gaps in complete accessible data', async () => {
    const block = JSON.parse(await load('valid/chart-null-negative.json'));
    const markup = render(block);
    assert.ok(markup.includes('<svg') && markup.includes('<table'));
    assert.ok(
        markup.includes('Unavailable') &&
            markup.includes('-2') &&
            markup.includes('>0<'),
    );
    block.kind = 'line';
    const line = render(block);
    assert.equal((line.match(/<polyline/g) ?? []).length, 2);
    assert.equal((line.match(/<circle/g) ?? []).length, 3);
    assert.ok(!line.includes('NaN') && !line.includes('Infinity'));
});
await test('text projection preserves original cells and math exactly; no HTML interpretation', async () => {
    const block = JSON.parse(await load('valid/literal-markup.json'));
    assert.ok(richText(block).includes('<img'));
    const markup = render(block);
    assert.ok(markup.includes('&lt;img') && !markup.includes('<img'));
    const math = JSON.parse(await load('valid/math-fence.json'));
    assert.ok(richText(math).includes(math.expression));
    assert.equal(mathExpression(math.expression), null);
    assert.ok(render(math).includes('<pre'));
});
await test('supported local mathematics emits MathML; macros and external input remain source only', () => {
    assert.ok(
        renderToStaticMarkup(
            React.createElement(
                'math',
                null,
                mathExpression('\\bar{x}=\\frac{1}{n}\\sum_{i=1}^{n}x_i'),
            ),
        ).includes('<mfrac>'),
    );
    for (const expression of [
        '\\href{https://example.invalid}{x}',
        '\\input{file}',
        '\\html{<script/>}',
        '{'.repeat(30) + 'x' + '}'.repeat(30),
    ])
        assert.equal(mathExpression(expression), null);
});
await test('unresolved source references remain literal IDs without links', async () => {
    const markup = render(JSON.parse(await load('valid/sources.json')));
    assert.ok(markup.includes('unresolved'));
    assert.ok(!markup.includes('<a '));
});
await test('public labels support the existing EN, PT-BR and ES locales', async () => {
    const block = JSON.parse(await load('valid/table.json'));
    assert.ok(render(block, 'en').includes('Text view'));
    assert.ok(render(block, 'pt-BR').includes('Ver como texto'));
    assert.ok(render(block, 'es').includes('Ver como texto'));
});
await test('remark admission keeps original AST/source content; no model-authored metadata grants admission', async () => {
    const source = fenced(await load('valid/callout.json'));
    const root = unified().use(remarkParse).use(remarkGfm).parse(source);
    const before = root.children[0].value;
    let admitted = 0;
    richRemark(source, true, () => admitted++)()(root);
    assert.equal(admitted, 1);
    assert.equal(root.children[0].value, before);
    assert.equal(root.children[0].data.hProperties.dataRichIndex, 0);
});

await test('lazy renderer immediately supplies a complete inert text fallback', async () => {
    const block = JSON.parse(await load('valid/table.json'));
    const markup = renderToStaticMarkup(
        React.createElement(Presentation, { block, locale: 'en', markdown }),
    );
    assert.ok(markup.includes('<pre'));
    assert.ok(!markup.includes('aiblue-rich'));
    for (const row of block.rows)
        for (const cell of row)
            if (cell !== null) assert.ok(markup.includes(String(cell)));
});

await test('literal projections retain every authored content scalar in the original valid corpus', async () => {
    const metadata = new Set([
        'schema',
        'type',
        'kind',
        'tone',
        'icon',
        'display',
        'direction',
    ]);
    for (const name of await readdir(join(corpus, 'valid'))) {
        const block = JSON.parse(await load(`valid/${name}`));
        const projection = richText(block);
        function check(value, key = '') {
            if (metadata.has(key)) return;
            if (Array.isArray(value)) value.forEach((child) => check(child));
            else if (value && typeof value === 'object')
                Object.entries(value).forEach(([property, child]) =>
                    check(child, property),
                );
            else
                assert.ok(
                    projection.includes(
                        value === null ? 'Unavailable' : String(value),
                    ),
                    `${name}: ${key}`,
                );
        }
        check(block);
    }
});

await test('typography hook and scoped wrapper style are preserved in native and inert views', async () => {
    const source = fenced(await load('valid/callout.json'));
    for (const assistant of [false, true]) {
        const output = renderToStaticMarkup(
            React.createElement(SafeMarkdown, { assistant }, source),
        );
        assert.ok(
            output.includes('class="chat-markdown" style="font-size:18px"'),
        );
    }
});
