import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import { readFile, writeFile, mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
import { createHash } from 'node:crypto';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const root = new URL('../../', import.meta.url);
const raw = await readFile(
    new URL('resources/js/components/onboarding-cover.tsx', root),
    'utf8',
);
const temporary = await mkdtemp(join(tmpdir(), 'aiblue-cover-component-'));
after(async () => rm(temporary, { recursive: true, force: true }));
const require = createRequire(import.meta.url);
const compiled = ts
    .transpileModule(raw, {
        compilerOptions: {
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ESNext,
            module: ts.ModuleKind.ESNext,
        },
    })
    .outputText.replaceAll(
        '"react"',
        JSON.stringify(pathToFileURL(require.resolve('react')).href),
    )
    .replaceAll(
        "'react'",
        JSON.stringify(pathToFileURL(require.resolve('react')).href),
    )
    .replaceAll(
        '"react/jsx-runtime"',
        JSON.stringify(
            pathToFileURL(require.resolve('react/jsx-runtime')).href,
        ),
    );
await writeFile(join(temporary, 'cover.mjs'), compiled);
const {
    default: Cover,
    DEFAULT_ONBOARDING_COVER,
    localCoverSource,
    coverCandidates,
} = await import(pathToFileURL(join(temporary, 'cover.mjs')));
const sha = (bytes) => createHash('sha256').update(bytes).digest('hex');

await test('owner-supplied default is retained byte-for-byte as a local public asset', async () => {
    const bytes = await readFile(
        new URL('public/images/onboarding-cover.webp', root),
    );
    assert.equal(bytes.length, 29598);
    assert.equal(
        sha(bytes),
        '6c51ced7cecf1f8e10c9f86f40f27e13e83b696549862f48b1cb77a8abcdcfb1',
    );
    assert.equal(DEFAULT_ONBOARDING_COVER, '/images/onboarding-cover.webp');
});

await test('only fixed local branding URLs are accepted by authentication decoration', () => {
    const local = '/branding/onboarding-cover/' + 'a'.repeat(64);
    assert.equal(localCoverSource(local), local);
    for (const value of [
        null,
        undefined,
        '',
        'https://example.invalid/x.webp',
        '//example.invalid/image',
        'data:image/svg+xml,<svg/>',
        'javascript:alert(1)',
        '/storage/private-file',
        local + '\n',
        local + '?token=secret',
        'blob:local-preview',
    ])
        assert.equal(localCoverSource(value), DEFAULT_ONBOARDING_COVER);
    assert.equal(
        localCoverSource('blob:local-preview', true),
        'blob:local-preview',
    );
});

await test('custom, default and exhausted image attempts are bounded and preserve local fallback', () => {
    const local = '/branding/onboarding-cover/' + 'a'.repeat(64);
    const choices = coverCandidates(local);
    assert.deepEqual(choices, [local, DEFAULT_ONBOARDING_COVER]);
    assert.deepEqual(coverCandidates(DEFAULT_ONBOARDING_COVER), [
        DEFAULT_ONBOARDING_COVER,
    ]);
    assert.equal(choices[2], undefined);
    assert.ok(raw.includes('const src = sources[attempt]'));
    assert.ok(raw.includes('onError=') && raw.includes('current + 1'));
});

await test('native cover is decorative, nonblocking, locally rendered and has no motion or external transport', () => {
    const html = renderToStaticMarkup(
        React.createElement(Cover, { className: 'h-20' }),
    );
    assert.ok(html.includes('alt=""') && html.includes('aria-hidden="true"'));
    assert.ok(
        html.includes('loading="lazy"') && html.includes('decoding="async"'),
    );
    assert.ok(
        html.includes('bg-slate-950') &&
            html.includes('src="/images/onboarding-cover.webp"'),
    );
    assert.ok(!html.includes('<script') && !html.includes('<iframe'));
    for (const forbidden of [
        'fetch(',
        'XMLHttpRequest',
        'WebSocket',
        'setInterval(',
        'animate-',
        'https://',
    ])
        assert.ok(!raw.includes(forbidden));
});

await test('auth composition keeps the actual form/title outside decoration and uses a short mobile band', async () => {
    const layout = await readFile(
        new URL('resources/js/layouts/auth/auth-simple-layout.tsx', root),
        'utf8',
    );
    assert.equal((layout.match(/\{children\}/g) || []).length, 1);
    assert.ok(
        layout.includes('page-title') && layout.includes('page-description'),
    );
    assert.ok(layout.includes('h-20') && layout.includes('lg:min-h-[34rem]'));
    assert.ok(layout.includes('max-w-md') && layout.includes('bg-background'));
    for (const forbidden of [
        'router.',
        'api(',
        'submit(',
        'password_confirmed',
        'two_factor',
    ])
        assert.ok(!layout.includes(forbidden));
});

await test('cover-only form uses the existing protected action without resetting identity or accepting external assets', async () => {
    const form = await readFile(
        new URL(
            'resources/js/pages/management/onboarding-cover-form.tsx',
            root,
        ),
        'utf8',
    );
    assert.ok(form.includes('/operator/installation/branding/cover'));
    assert.ok(!form.includes('/branding/reset'));
    assert.ok(form.includes('image/png,image/jpeg,image/webp'));
    assert.ok(
        form.includes('min-h-11') && form.includes('URL.revokeObjectURL'),
    );
    assert.ok(form.includes('512 KiB') && form.includes('2048 px'));
});

await test('all new labels use valid EN/PT-BR/ES source hashes and immutable pack digests', async () => {
    const source = JSON.parse(
        await readFile(
            new URL('lang/catalogs/community.source.json', root),
            'utf8',
        ),
    );
    const registry = JSON.parse(
        await readFile(new URL('lang/catalogs/packs.json', root), 'utf8'),
    );
    const keys = Object.keys(source.messages).filter((key) =>
        key.startsWith('branding.cover.'),
    );
    assert.equal(keys.length, 16);
    for (const locale of ['en', 'pt_BR', 'es']) {
        const bytes = await readFile(
            new URL(`lang/packs/${locale}.json`, root),
        );
        assert.equal(sha(bytes), registry[locale].sha256);
        const pack = JSON.parse(bytes);
        for (const key of keys) {
            assert.ok(pack.messages.community[key]);
            assert.equal(
                pack.source_hashes.community[key],
                sha(source.messages[key]),
            );
        }
    }
});
