/** Eight focused real-source Rich tests. Run: node --test tests/Frontend/rich-memo-acceptance.test.mjs */
import assert from 'node:assert/strict';
import { test, after } from 'node:test';
import {
    mkdtemp,
    mkdir,
    readFile,
    writeFile,
    symlink,
    rm,
    copyFile,
} from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup, renderToPipeableStream } from 'react-dom/server';
import { Writable } from 'node:stream';
import { createHash } from 'node:crypto';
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
            transformers: {
                before: [
                    (context) => {
                        const visit = (node) => {
                            if (
                                name.endsWith('parse.ts') &&
                                ts.isFunctionDeclaration(node) &&
                                ['strictJson', 'matches'].includes(
                                    node.name?.text,
                                )
                            ) {
                                const key =
                                    node.name.text === 'strictJson'
                                        ? 'parse'
                                        : 'schema';
                                const counter =
                                    ts.factory.createExpressionStatement(
                                        ts.factory.createPostfixUnaryExpression(
                                            ts.factory.createPropertyAccessExpression(
                                                ts.factory.createPropertyAccessExpression(
                                                    ts.factory.createIdentifier(
                                                        'globalThis',
                                                    ),
                                                    '__richCounts',
                                                ),
                                                key,
                                            ),
                                            ts.SyntaxKind.PlusPlusToken,
                                        ),
                                    );
                                return ts.factory.updateFunctionDeclaration(
                                    node,
                                    node.modifiers,
                                    node.asteriskToken,
                                    node.name,
                                    node.typeParameters,
                                    node.parameters,
                                    node.type,
                                    ts.factory.updateBlock(node.body, [
                                        counter,
                                        ...node.body.statements,
                                    ]),
                                );
                            }
                            if (
                                name.endsWith('presentation.tsx') &&
                                ts.isClassDeclaration(node) &&
                                node.name?.text === 'LocalFallback'
                            ) {
                                return ts.factory.updateClassDeclaration(
                                    node,
                                    [
                                        ts.factory.createModifier(
                                            ts.SyntaxKind.ExportKeyword,
                                        ),
                                        ...(node.modifiers ?? []),
                                    ],
                                    node.name,
                                    node.typeParameters,
                                    node.heritageClauses,
                                    node.members,
                                );
                            }
                            return ts.visitEachChild(node, visit, context);
                        };
                        return (tree) => ts.visitNode(tree, visit);
                    },
                ],
            },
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
            '../components/chat/rich-response/presentation',
        )
        .replaceAll('@/lib/rich-response/', '../lib/rich-response/')
        .replace(
            /(from ['"])(\.\.?\/[^'"]+)(['"])/g,
            (_, before, path, after) =>
                `${before}${path.endsWith('.json') ? path : `${path}.js`}${after}`,
        )
        .replaceAll(
            "() => import('./view')",
            "() => { globalThis.__richImports++; return import('./intentionally-unavailable-view.js'); }",
        );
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
globalThis.__richCounts = { parse: 0, schema: 0 };
globalThis.__richImports = 0;
const { RichValidationCache, richCandidates, RICH_LIMITS } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/parse.js'))
);
const { richRemark } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/remark.js'))
);
const { default: SafeMarkdown } = await import(
    pathToFileURL(join(runtime, 'ai/markdown.js'))
);
const { default: Presentation, LocalFallback } = await import(
    pathToFileURL(
        join(runtime, 'components/chat/rich-response/presentation.js'),
    )
);
const { default: NativeView } = await import(
    pathToFileURL(join(runtime, 'components/chat/rich-response/view.js'))
);
const corpus = resolve(root, 'tests/Frontend/fixtures/rich-response');
const manifest = JSON.parse(
    await readFile(join(corpus, 'memo-acceptance-sha256.json'), 'utf8'),
);
assert.equal(manifest.schema, 'aiblue.rich-memo-acceptance-fixtures.v1');
const fixture = async (name) => {
    const raw = await readFile(join(corpus, name), 'utf8');
    const digest = createHash('sha256').update(raw).digest('hex');
    assert.equal(
        digest,
        manifest.files[name],
        `Authenticated original fixture ${name}`,
    );
    return raw;
};
const streamCases = JSON.parse(await fixture('stream-cases.json')).cases;
const spec = (id) => {
    const c = streamCases.find((c) => c.id === id);
    assert.ok(c);
    return c.input;
};
const fence = (raw) => `\`\`\`aiblue-rich\n${raw}\n\`\`\``;
const tree = (text) => unified().use(remarkParse).use(remarkGfm).parse(text);
const admission = (source, cache, origin = 'assistant') =>
    richCandidates(source, tree(source), origin, cache);
const reset = () => {
    globalThis.__richCounts = { parse: 0, schema: 0 };
};
const counts = () => ({ ...globalThis.__richCounts });

await test(`STR-07 actual parser/schema calls and completed block identity stay fixed across 300 appended tokens: ${spec('STR-07')}`, async () => {
    const source = fence(await fixture('valid/table.json'));
    const cache = new RichValidationCache();
    reset();
    const first = admission(source, cache)[0].block;
    const baseline = counts();
    assert.equal(baseline.parse, 1);
    assert.ok(baseline.schema > 0);
    for (let token = 1; token <= 300; token++) {
        const text = source + '\n\n' + 'ordinary '.repeat(token);
        let registered;
        richRemark(
            text,
            true,
            (_, block) => {
                registered = block;
            },
            cache,
        )()(tree(text));
        assert.equal(registered, first);
    }
    assert.deepEqual(counts(), baseline);
});

await test('memo keys exact payload bytes, caches invalid distinctly, stays per-instance and never authorizes a non-assistant origin', async () => {
    const valid = await fixture('valid/table.json');
    const invalid = await fixture('invalid/unknown-version.json');
    const malformed = await fixture('invalid/malformed.json');
    const cache = new RichValidationCache();
    reset();
    const good = cache.validate(valid);
    assert.equal(good.ok, true);
    const bad = cache.validate(invalid);
    assert.equal(bad.ok, false);
    const broken = cache.validate(malformed);
    assert.equal(broken.ok, false);
    const baseline = counts();
    assert.equal(cache.validate(valid), good);
    assert.equal(cache.validate(invalid), bad);
    assert.equal(cache.validate(malformed), broken);
    assert.deepEqual(counts(), baseline);
    assert.equal(cache.validate(valid + ' ').ok, true);
    assert.equal(counts().parse, baseline.parse + 1);
    assert.equal(new RichValidationCache().validate(valid).ok, true);
    assert.equal(counts().parse, baseline.parse + 2);
    const beforeRole = counts();
    for (const role of ['user', 'tool', 'retrieved'])
        assert.deepEqual(admission(fence(valid), cache, role), []);
    assert.deepEqual(counts(), beforeRole);
    cache.clear();
    cache.validate(valid);
    assert.equal(counts().parse, beforeRole.parse + 1);
});

await test('valid completed prefix remains stable when many distinct inert invalid blocks follow it', async () => {
    const raw = await fixture('valid/table.json');
    const bad = JSON.parse(await fixture('invalid/unknown-version.json'));
    const source =
        fence(raw) +
        '\n\n' +
        Array.from({ length: 30 }, (_, i) =>
            fence(JSON.stringify({ ...bad, title: 'Invalid ' + i })),
        ).join('\n\n');
    const cache = new RichValidationCache();
    const first = admission(source, cache)[0].block;
    for (let poll = 0; poll < 8; poll++)
        assert.equal(
            admission(source + '\n\nordinary ' + poll, cache)[0].block,
            first,
        );
    assert.ok(cache.entries.size <= RICH_LIMITS.blocks);
    assert.ok(cache.bytes <= RICH_LIMITS.messageBytes);
});

await test('LRU is bounded by original 24-entry/128KiB budgets, counts UTF8 bytes, and evicts rather than retaining oversize', async () => {
    const raw = await fixture('valid/table.json');
    const cache = new RichValidationCache();
    for (let i = 0; i < 25; i++) cache.validate(raw + ' '.repeat(i));
    assert.equal(cache.entries.size, RICH_LIMITS.blocks);
    reset();
    cache.validate(raw);
    assert.equal(counts().parse, 1, 'Oldest entry was evicted');
    const largeCache = new RichValidationCache();
    for (let i = 0; i < 30; i++)
        largeCache.validate(raw + ' '.repeat(9000 + i));
    assert.ok(largeCache.entries.size < RICH_LIMITS.blocks);
    assert.ok(largeCache.bytes <= RICH_LIMITS.messageBytes);
    const utf8 = 'עברית 👩🏽‍💻 é';
    const before = largeCache.bytes;
    largeCache.clear();
    largeCache.validate(utf8);
    assert.equal(largeCache.bytes, new TextEncoder().encode(utf8).length);
    assert.ok(before > 0);
    const huge = await fixture('invalid/oversize.json');
    const first = largeCache.validate(huge),
        second = largeCache.validate(huge);
    assert.equal(first.reason, 'bytes');
    assert.notEqual(first, second);
    assert.equal(largeCache.entries.size, 1);
});

await test(`STR-02/15 real AST admission across every UTF8 delimiter/escape/CRLF split, memo validation once: ${spec('STR-02')}`, async () => {
    const block = JSON.parse(await fixture('valid/callout.json'));
    block.body = 'עברית 👩🏽‍💻 é "quoted" \\ path';
    const source = fence(JSON.stringify(block)).replaceAll('\n', '\r\n');
    const bytes = new TextEncoder().encode(source);
    const cache = new RichValidationCache();
    reset();
    for (let split = 0; split < bytes.length; split++) {
        const decoder = new TextDecoder('utf-8', { fatal: true });
        const prefix = decoder.decode(bytes.slice(0, split), { stream: true });
        assert.deepEqual(admission(prefix, cache), []);
        const joined = prefix + decoder.decode(bytes.slice(split));
        assert.equal(joined, source);
        assert.equal(admission(joined, cache)[0].block.body, block.body);
    }
    assert.equal(counts().parse, 1);
});

await test('actual history Markdown export uses React memo; replacement/context changes clear only local validation memory', async () => {
    assert.equal(SafeMarkdown.$$typeof, Symbol.for('react.memo'));
    const raw = await readFile(
        join(root, 'resources/js/ai/markdown.tsx'),
        'utf8',
    );
    const ast = ts.createSourceFile(
        'markdown.tsx',
        raw,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const exported = [];
    let clearGuard = '';
    function visit(node) {
        if (ts.isExportAssignment(node))
            exported.push(node.expression.getText(ast));
        if (
            ts.isIfStatement(node) &&
            node.thenStatement
                .getText(ast)
                .includes('validation.current.cache.clear()')
        )
            clearGuard = node.expression.getText(ast);
        ts.forEachChild(node, visit);
    }
    visit(ast);
    assert.deepEqual(exported, ['memo(SafeMarkdown)']);
    assert.match(
        clearGuard,
        /!children.startsWith\(validation.current.source\)/,
    );
    assert.match(clearGuard, /assistant !== validation.current.assistant/);
    assert.match(raw, /useChatTypography\(\)/);
    assert.match(raw, /className="chat-markdown" style=\{style\}/);
});

await test(`STR-11 actual lazy import rejection keeps ordinary text and full inert projection: ${spec('STR-11')}`, async () => {
    renderToStaticMarkup(
        React.createElement(SafeMarkdown, null, 'Plain initial response'),
    );
    assert.equal(
        globalThis.__richImports,
        0,
        'Plain message does not start optional import',
    );
    const raw = await fixture('valid/table.json'),
        block = JSON.parse(raw);
    const failures = [];
    let html = '';
    await new Promise((resolve, reject) => {
        const output = new Writable({
            write(chunk, _encoding, done) {
                html += chunk.toString();
                done();
            },
        });
        output.on('finish', resolve);
        output.on('error', reject);
        const stream = renderToPipeableStream(
            React.createElement(
                'div',
                null,
                'Ordinary before',
                React.createElement(Presentation, {
                    block,
                    locale: 'en',
                    markdown: (body) => body,
                }),
                'Ordinary after',
            ),
            {
                onError() {
                    failures.push('optional-import-rejected');
                },
                onAllReady() {
                    stream.pipe(output);
                },
            },
        );
    });
    assert.equal(globalThis.__richImports, 1);
    assert.equal(failures.length, 1);
    assert.match(html, /Ordinary before/);
    assert.match(html, /Ordinary after/);
    assert.match(html, /Synthetic fixture/);
    assert.doesNotMatch(html, /```aiblue-rich|aiblue\.rich\/1/);
    const fallback = React.createElement('pre', null, 'Visible projection');
    const boundary = new LocalFallback({
        fallback,
        children: React.createElement('span', null, 'Native view'),
    });
    assert.equal(boundary.render().type, 'span');
    boundary.state = LocalFallback.getDerivedStateFromError();
    assert.equal(boundary.render(), fallback);
});

await test('native accessible table/visual alternatives expose labels and data without token live announcements', async () => {
    const show = (block) =>
        renderToStaticMarkup(
            React.createElement(NativeView, {
                block,
                locale: 'en',
                markdown: (body) => body,
            }),
        );
    const table = show(JSON.parse(await fixture('valid/table.json')));
    assert.match(table, /<th[^>]*scope="col"/);
    assert.match(table, /<caption/);
    assert.match(table, /<button[^>]*type="button"[^>]*aria-pressed="false"/);
    assert.match(table, /min-h-11 min-w-11/);
    assert.match(table, /focus-visible:ring/);
    const chart = show(JSON.parse(await fixture('valid/chart.json')));
    assert.match(chart, /<svg[^>]*role="img"[^>]*aria-label="[^"]+"/);
    assert.match(chart, /<details>/);
    assert.match(
        chart,
        /<summary[^>]*class="min-h-11[^"]*focus-visible:ring[^"]*">Show data<\/summary>/,
    );
    assert.match(chart, /<table/);
    const diagram = show(JSON.parse(await fixture('valid/diagram.json')));
    assert.match(diagram, /<svg[^>]*role="img"[^>]*aria-label="[^"]+"/);
    assert.match(diagram, /<ul/);
    assert.match(diagram, /<li/);
    for (const html of [table, chart, diagram])
        assert.doesNotMatch(
            html,
            /aria-live|<a |<img |<iframe|onClick=|onerror=/i,
        );
});
