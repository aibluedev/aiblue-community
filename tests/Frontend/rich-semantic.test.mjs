import assert from 'node:assert/strict';
import { test, after } from 'node:test';
import { spawnSync } from 'node:child_process';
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
const { default: View } = await import(
    pathToFileURL(join(runtime, 'components/chat/rich-response/view.js'))
);
const { default: SafeMarkdown } = await import(
    pathToFileURL(join(runtime, 'ai/markdown.js'))
);
const { validateRichPayload, RICH_LIMITS } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/parse.js'))
);
const { richMarkdown, richText } = await import(
    pathToFileURL(join(runtime, 'lib/rich-response/projection.js'))
);
const { chartColor, semanticStyles, categoricalPalette, richPaint } =
    await import(pathToFileURL(join(runtime, 'lib/rich-response/semantic.js')));
const { UiLocalizationContext } = await import(
    pathToFileURL(join(runtime, 'platform/ui-localization.js'))
);
const corpus = join(root, 'tests/Frontend/fixtures/rich-semantic');
const existing = join(root, 'tests/Frontend/fixtures/rich-response');
const load = (name) => readFile(join(corpus, name), 'utf8');
const block = async (name) => JSON.parse(await load(`valid/${name}.json`));
const markdown = (body) => React.createElement(SafeMarkdown, null, body);
const show = (value, locale = 'en') =>
    renderToStaticMarkup(
        React.createElement(View, { block: value, locale, markdown }),
    );
const php = process.env.AIBLUE_TEST_PHP || 'php';
const probe = (cases) => {
    const result = spawnSync(
        php,
        [join(root, 'tests/Fixtures/rich-projection-probe.php')],
        { input: JSON.stringify(cases), encoding: 'utf8', maxBuffer: 4194304 },
    );
    assert.equal(result.error, undefined);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stderr, '');
    return JSON.parse(result.stdout);
};

for (const name of ['table', 'cards', 'chart', 'line', 'diagram', 'callout']) {
    await test(`new original semantic fixture ${name}: actual TS/PHP schema and Markdown golden parity`, async () => {
        const raw = await load(`valid/${name}.json`),
            expected = await load(`expected-text/${name}.md`);
        const checked = validateRichPayload(raw);
        assert.equal(checked.ok, true);
        assert.equal(richMarkdown(checked.block), expected);
        const [server, projected] = probe([
            { operation: 'validate', raw },
            {
                operation: 'project',
                raw: `Before\n\n\`\`\`aiblue-rich\n${raw}\n\`\`\`\n\nAfter`,
            },
        ]);
        assert.equal(server.valid, true);
        assert.equal(server.markdown, expected);
        assert.ok(projected.content.includes(expected.trim()));
        assert.ok(projected.content.startsWith('Before'));
        assert.ok(projected.content.endsWith('After'));
        const original = JSON.stringify(checked.block);
        assert.ok(richText(checked.block).trim());
        show(checked.block);
        assert.equal(
            JSON.stringify(checked.block),
            original,
            'Presentation does not mutate canonical payload',
        );
    });
}

await test('all fourteen existing no-new-field fixtures retain original TS/PHP Markdown goldens', async () => {
    const names = await readdir(join(existing, 'valid'));
    const raws = await Promise.all(
        names.map((name) => readFile(join(existing, 'valid', name), 'utf8')),
    );
    const servers = probe(
        raws.map((raw) => ({
            operation: 'validate',
            raw,
            references: 'Unresolved fixture source references',
        })),
    );
    assert.equal(names.length, 14);
    for (let i = 0; i < names.length; i++) {
        const expected = await readFile(
            join(existing, 'expected-text', names[i].replace(/\.json$/, '.md')),
            'utf8',
        );
        const checked = validateRichPayload(raws[i]);
        assert.equal(checked.ok, true, names[i]);
        assert.equal(
            richMarkdown(
                checked.block,
                'Unavailable',
                'Unresolved fixture source references',
            ),
            expected,
            names[i],
        );
        assert.equal(servers[i].valid, true);
        assert.equal(servers[i].markdown, expected, names[i]);
    }
});

await test('strict new-field rejection keeps arbitrary colors, actions, mismatched matrices and unsafe progress inert in both actual validators', async () => {
    const table = await block('table'),
        cards = await block('cards'),
        chart = await block('chart'),
        diagram = await block('diagram');
    const invalid = [];
    const add = (original, change) => {
        const value = structuredClone(original);
        change(value);
        invalid.push(JSON.stringify(value));
    };
    add(table, (v) => (v.cell_semantics[0][1] = 'red'));
    add(table, (v) => (v.cell_semantics[0][1] = 'javascript:alert(1)'));
    add(table, (v) => v.cell_semantics.pop());
    add(table, (v) => v.cell_semantics[0].pop());
    add(cards, (v) => (v.items[0].semantic = 'PASS'));
    add(cards, (v) => (v.items[0].style = { color: 'red' }));
    add(cards, (v) => (v.items[0].progress.max = 0));
    add(cards, (v) => (v.items[0].progress.value = -1));
    add(cards, (v) => (v.items[0].progress.value = 101));
    add(cards, (v) => (v.items[0].progress.max = -1));
    add(cards, (v) => (v.items[0].progress.value = 1e16));
    add(chart, (v) => v.series[0].point_semantics.pop());
    add(chart, (v) => (v.series[0].semantic = 'url(https://bad.test)'));
    add(chart, (v) => (v.palette = ['red']));
    add(diagram, (v) => (v.nodes[0].semantic = 'failed'));
    add(diagram, (v) => (v.nodes[0].html = '<script/>'));
    invalid.push((await load('valid/cards.json')).replace('96,', '1e309,'));
    for (const name of [
        'duplicate-key.json',
        'prototype-key.json',
        'executable-action.json',
    ])
        invalid.push(await readFile(join(existing, 'invalid', name), 'utf8'));
    for (const raw of invalid) assert.equal(validateRichPayload(raw).ok, false);
    assert.ok(
        probe(invalid.map((raw) => ({ operation: 'validate', raw }))).every(
            (result) => !result.valid,
        ),
    );
    assert.deepEqual(RICH_LIMITS, {
        bytes: 32768,
        depth: 8,
        blocks: 24,
        messageBytes: 131072,
    });
});

await test('status cells/cards and finite progress show explicit meaning, icons, numbers and controlled colors; no label heuristic', async () => {
    const table = await block('table'),
        cards = await block('cards');
    const html = show(table);
    for (const kind of [
        'success',
        'danger',
        'warning',
        'pending',
        'info',
        'neutral',
    ])
        assert.ok(html.includes(`data-rich-semantic="${kind}"`));
    assert.ok(
        html.includes('NO-GO') &&
            html.includes('Danger') &&
            html.includes('Pending'),
    );
    delete table.cell_semantics;
    assert.ok(!show(table).includes('data-rich-semantic'));
    const metrics = show(cards);
    assert.equal((metrics.match(/role="progressbar"/g) || []).length, 3);
    assert.match(metrics, /aria-valuenow="96"/);
    assert.match(metrics, /aria-valuemax="100"/);
    assert.match(metrics, /width:96%/);
    assert.match(metrics, /96 \/ 100/);
    assert.ok(!metrics.includes('NaN') && !metrics.includes('Infinity'));
    cards.items[0].progress = { value: 1.23456, max: 10 };
    assert.ok(show(cards).includes('1.23456 / 10'));
    assert.ok(show(cards, 'es').includes('1,23456 / 10'));
    cards.items[0].progress = { value: 1e-300, max: 1 };
    assert.ok(show(cards).includes('1E-300'));
    assert.equal(
        probe([{ operation: 'validate', raw: JSON.stringify(cards) }])[0]
            .markdown,
        richMarkdown(cards),
    );
    for (const item of cards.items) {
        delete item.semantic;
        delete item.progress;
        item.label = 'PASS danger failed PENDING';
    }
    assert.ok(!show(cards).includes('data-rich-semantic'));
});

await test('point > series > reviewed categorical palette governs bars, points, lines and legend; labels never choose colors', async () => {
    const chart = await block('chart');
    const series = chart.series[0];
    assert.deepEqual(
        [0, 1, 2].map((i) => chartColor(series, i, i)),
        [
            semanticStyles.success.color,
            semanticStyles.pending.color,
            semanticStyles.danger.color,
        ],
    );
    const html = show(chart);
    for (const color of [
        semanticStyles.success.color,
        semanticStyles.pending.color,
        semanticStyles.danger.color,
    ]) {
        assert.ok(html.includes(`fill="${color}"`));
        assert.ok(html.includes(`background-color:${color}`));
    }
    delete series.semantic;
    delete series.point_semantics;
    const categorical = [0, 1, 2].map((i) => chartColor(series, i, i));
    assert.equal(new Set(categorical).size, 3);
    assert.deepEqual(categorical, categoricalPalette.slice(0, 3));
    assert.ok(!categorical.includes(semanticStyles.danger.color));
    const line = show(await block('line'));
    assert.ok(line.includes(`stroke="${semanticStyles.danger.color}"`));
    assert.ok(line.includes(`fill="${semanticStyles.danger.color}"`));
    assert.ok(line.includes(`stroke="${semanticStyles.neutral.color}"`));
    assert.ok(line.includes('Unavailable'));
    const legend = line.match(/<ul[^>]*>[\s\S]*?<\/ul>/)[0];
    for (const kind of ['success', 'danger', 'pending', 'neutral'])
        assert.ok(legend.includes(`data-rich-semantic="${kind}"`));
});

await test('diagram semantic accents have visible labels and complete text alternatives in EN/PT/ES without model SVG', async () => {
    const diagram = await block('diagram');
    for (const [locale, label] of [
        ['en', 'Pending'],
        ['pt-BR', 'Pendente'],
        ['es', 'Pendiente'],
    ]) {
        const html = show(diagram, locale);
        assert.ok(html.includes(label));
        assert.ok(html.includes(`stroke="${semanticStyles.pending.color}"`));
        assert.ok(html.includes('<ul'));
        assert.match(html, /<svg[^>]*role="img"[^>]*aria-label=/);
        assert.ok(!html.includes('<script'));
    }
});

await test('operator catalog wording wins for Rich labels while semantic mapping and authored numbers remain unchanged', async () => {
    const table = await block('table');
    const catalog = {
        locale: 'es',
        direction: 'ltr',
        version: 'fixture',
        messages: {
            community: {
                Success: 'Revisión positiva del operador',
                Danger: 'Revisión crítica del operador',
                'Text view': 'Texto elegido por operador',
            },
        },
        aliases: { community: {} },
        languages: [],
    };
    const html = renderToStaticMarkup(
        React.createElement(
            UiLocalizationContext.Provider,
            { value: { locale: 'es', catalog } },
            React.createElement(View, { block: table, locale: 'es', markdown }),
        ),
    );
    assert.ok(html.includes('Revisión positiva del operador'));
    assert.ok(html.includes('Revisión crítica del operador'));
    assert.ok(html.includes('Texto elegido por operador'));
    assert.ok(html.includes('text-emerald-800'));
    assert.ok(html.includes('text-red-700'));
    assert.ok(html.includes('PASS'));
    assert.ok(html.includes('NO-GO'));
    const standalone = show(table, 'pt-BR');
    assert.ok(standalone.includes('Sucesso') && standalone.includes('Perigo'));
});

await test('responsive compact native chart retains all three bars and numeric labels; dense charts own a focusable scroll region', async () => {
    const value = await block('chart');
    const html = show(value);
    assert.ok(html.includes('viewBox="0 0 360 260"'));
    assert.ok(!html.includes('min-w-[600px]'));
    assert.equal((html.match(/<rect/g) || []).length, 3);
    for (const number of ['90', '40', '15'])
        assert.ok(html.includes(`>${number}</text>`));
    assert.ok(html.includes('font-size="16"'));
    value.labels = Array.from({ length: 60 }, (_, i) => `Category ${i + 1}`);
    value.series[0].values = value.labels.map((_, i) => i);
    value.series[0].point_semantics = value.labels.map(() => null);
    assert.equal(validateRichPayload(JSON.stringify(value)).ok, true);
    const dense = show(value);
    assert.ok(dense.includes('viewBox="0 0 3840 260"'));
    assert.match(
        dense,
        /<div[^>]*overflow-x-auto[^>]*tabindex="0"[^>]*role="region"/,
    );
    assert.ok(dense.includes('width="3840"'));
    assert.ok(dense.includes('max-w-none'));
    assert.ok(!dense.match(/<svg[^>]+>/)[0].includes('w-full'));
    assert.ok(dense.includes('<table'));
});

await test('contrast paired paint palette meets 3:1 at actual chart opacity on black and white; semantic text meets 4.5:1', async (t) => {
    const rgb = (hex) =>
        [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255);
    const luminance = (value) =>
        value
            .map((n) =>
                n <= 0.04045 ? n / 12.92 : ((n + 0.055) / 1.055) ** 2.4,
            )
            .reduce((sum, n, i) => sum + n * [0.2126, 0.7152, 0.0722][i], 0);
    const ratio = (a, b) =>
        (Math.max(luminance(a), luminance(b)) + 0.05) /
        (Math.min(luminance(a), luminance(b)) + 0.05);
    const blend = (a, b, alpha) =>
        a.map((n, i) => n * alpha + b[i] * (1 - alpha));
    const css = await readFile(
        join(
            root,
            'resources/js/components/chat/rich-response/rich-palette.css',
        ),
        'utf8',
    );
    const tailwind = await readFile(
        join(root, 'node_modules/tailwindcss/theme.css'),
        'utf8',
    );
    const themeColor = (name) => {
        const match = tailwind.match(
            new RegExp(`--color-${name}:\\s*oklch\\(([^)]+)\\)`),
        );
        assert.ok(match, name);
        const [lightness, chroma, degrees] = match[1]
            .trim()
            .split(/\s+/)
            .map((s, i) => (i === 0 ? parseFloat(s) / 100 : parseFloat(s)));
        const a = chroma * Math.cos((degrees * Math.PI) / 180),
            b = chroma * Math.sin((degrees * Math.PI) / 180);
        const l = (lightness + 0.3963377774 * a + 0.2158037573 * b) ** 3,
            m = (lightness - 0.1055613458 * a - 0.0638541728 * b) ** 3,
            s = (lightness - 0.0894841775 * a - 1.291485548 * b) ** 3;
        return [
            4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
            -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
            -0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s,
        ].map((n) => {
            const v = Math.max(0, Math.min(1, n));
            return v <= 0.0031308 ? v * 12.92 : 1.055 * v ** (1 / 2.4) - 0.055;
        });
    };
    const results = [];
    const texts = [];
    for (const [theme, background] of [
        ['light', [1, 1, 1]],
        ['dark', [0, 0, 0]],
    ]) {
        if (typeof theme !== 'string')
            throw new TypeError('Invalid test theme');
        for (const [key, pair] of [
            ...Object.entries(richPaint.semantic),
            ...richPaint.categorical.map((pair, i) => [
                `category-${i + 1}`,
                pair,
            ]),
        ]) {
            const contrast = ratio(
                blend(rgb(pair[theme]), background, 0.8),
                background,
            );
            assert.ok(contrast >= 3, `${theme}/${key}: ${contrast}`);
            const scoped =
                theme === 'light'
                    ? css.match(/^\[data-rich-kind\]\s*\{([^}]+)\}/m)[1]
                    : css.match(/\.dark \[data-rich-kind\]\s*\{([^}]+)\}/)[1];
            const variable = String(key).startsWith('category-')
                ? `--rich-${key}`
                : `--rich-paint-${key}`;
            assert.ok(scoped.includes(`${variable}: ${pair[theme]};`));
            results.push({ theme, key, ratio: contrast });
        }
        for (const [key, style] of Object.entries(semanticStyles)) {
            const textName = style.text.match(
                theme === 'dark' ? /dark:text-([\w-]+)/ : /^text-([\w-]+)/,
            )[1];
            const surfaceName = style.surface.match(/bg-([\w-]+)\/10/)[1];
            const foreground = themeColor(textName),
                surface = blend(themeColor(surfaceName), background, 0.1),
                nestedSurface = blend(themeColor(surfaceName), surface, 0.1);
            // Real card + chip: two 10% overlays compose to a 19% surface.
            for (const bg of [background, surface, nestedSurface]) {
                const contrast = ratio(foreground, bg);
                assert.ok(contrast >= 4.5, `${theme}/${key} text: ${contrast}`);
                texts.push({ theme, key, ratio: contrast });
            }
        }
    }
    t.diagnostic(
        JSON.stringify({
            backgrounds: 'Main measured actual black/white; sRGB alpha0.8',
            graphical_min: Math.min(...results.map((x) => x.ratio)),
            text_min: Math.min(...texts.map((x) => x.ratio)),
            graphical_pairs: results.length,
            text_pairs: texts.length,
        }),
    );
});
