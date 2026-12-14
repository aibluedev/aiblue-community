import { test } from 'node:test';
import assert from 'node:assert/strict';
import ts from 'typescript';
import { readFile, writeFile, mkdir, unlink } from 'node:fs/promises';
const base = new URL('../../storage/framework/testing/', import.meta.url);
await mkdir(base, { recursive: true });
const paths = [];
for (const [source, name] of [
    ['resources/js/privacy/choice.ts', 'privacy-choice.mjs'],
    ['resources/js/ai/api.ts', 'privacy-api.mjs'],
]) {
    const path = new URL(name, base);
    paths.push(path);
    const code = (
        await readFile(new URL('../../' + source, import.meta.url), 'utf8')
    ).replace("'../ai/api'", "'./privacy-api.mjs'");
    await writeFile(
        path,
        ts.transpileModule(code, {
            compilerOptions: {
                module: ts.ModuleKind.ESNext,
                target: ts.ScriptTarget.ES2022,
            },
        }).outputText,
    );
}
try {
    const { savePrivacyChoice } = await import(paths[0].href);
    await test('actual browser privacy helper sends data once through existing JSON/CSRF API contract, not nested fetch options', async () => {
        const oldDocument = globalThis.document,
            oldFetch = globalThis.fetch;
        const requests = [];
        globalThis.document = { cookie: 'XSRF-TOKEN=SIMULATED%20csrf' };
        globalThis.fetch = async (url, init) => {
            requests.push({ url, init });
            return {
                ok: true,
                json: async () => ({
                    privacy: { choices: { affiliates: false } },
                }),
            };
        };
        try {
            await savePrivacyChoice(
                'SIMULATED-config',
                { affiliates: false },
                'reject',
            );
            assert.equal(requests.length, 1);
            assert.equal(requests[0].url, '/privacy/preferences');
            assert.equal(requests[0].init.method, 'POST');
            assert.equal(
                requests[0].init.headers['X-XSRF-TOKEN'],
                'SIMULATED csrf',
            );
            assert.deepEqual(JSON.parse(requests[0].init.body), {
                version: 'SIMULATED-config',
                choices: { affiliates: false },
                action: 'reject',
            });
        } finally {
            globalThis.document = oldDocument;
            globalThis.fetch = oldFetch;
        }
    });
} finally {
    await Promise.all(paths.map((p) => unlink(p)));
}
