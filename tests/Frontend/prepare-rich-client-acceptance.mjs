import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFile, writeFile, mkdir, lstat } from 'node:fs/promises';
import { dirname, resolve, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

// Test fixture only: no app bootstrap, runtime transaction, network, identity, rights or provider access.
const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const path = join(
    root,
    'resources/js/components/chat/rich-response/presentation.tsx',
);
const source = await readFile(path, 'utf8');
const digest = (raw) => createHash('sha256').update(raw).digest('hex');
const sourceSha =
    '8e1a0c8cc0ca798b3880b827293ace247f2150a309b4c1a91bdb15465077a2a7';
assert.equal(
    digest(source),
    sourceSha,
    'Review the exact accepted public component if its contract changes',
);
const original = "const NativeView = lazy(() => import('./view'));";
assert.equal(
    source.split(original).length,
    2,
    'Exactly one original optional loader is required',
);
const injected = source.replace(
    original,
    `
let failOptionalRenderer;
const controlledView = new Promise((_resolve, reject) => { failOptionalRenderer = reject; });
export const rejectOptionalRenderer = () => failOptionalRenderer(new Error('controlled_local_optional_renderer_failure'));
const NativeView = lazy(() => controlledView);
`,
);
const parse = (text) =>
    ts.createSourceFile(
        'presentation.tsx',
        text,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
const boundary = (text) =>
    parse(text)
        .statements.find(
            (node) =>
                ts.isClassDeclaration(node) &&
                node.name?.text === 'LocalFallback',
        )
        .getText(parse(text));
assert.equal(
    boundary(injected),
    boundary(source),
    'The real client error boundary must remain unchanged',
);
let compiled = ts.transpileModule(injected, {
    compilerOptions: {
        jsx: ts.JsxEmit.ReactJSX,
        target: ts.ScriptTarget.ESNext,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
compiled = compiled.replace(
    "'../../../lib/rich-response/projection'",
    "'/resources/js/lib/rich-response/projection.ts'",
);
assert.ok(
    compiled.includes("from '/resources/js/lib/rich-response/projection.ts'"),
);
const fixture = await readFile(
    join(root, 'tests/Frontend/fixtures/rich-response/valid/table.json'),
);
const manifest = JSON.parse(
    await readFile(
        join(
            root,
            'tests/Frontend/fixtures/rich-response/memo-acceptance-sha256.json',
        ),
        'utf8',
    ),
);
assert.equal(digest(fixture), manifest.files['valid/table.json']);
const directory = join(root, 'tests/Frontend/.rich-client-generated');
await mkdir(directory, { recursive: true });
assert.equal((await lstat(directory)).isSymbolicLink(), false);
for (const name of ['presentation.js', 'presentation.d.ts', 'receipt.json']) {
    const file = await lstat(join(directory, name)).catch((error) =>
        error.code === 'ENOENT' ? null : Promise.reject(error),
    );
    assert.ok(
        file === null || (file.isFile() && !file.isSymbolicLink()),
        'Only regular generated fixture files may be replaced',
    );
}
await writeFile(join(directory, 'presentation.js'), compiled);
await writeFile(
    join(directory, 'presentation.d.ts'),
    `import type { ReactNode } from 'react';
import type { RichBlock } from '../../../resources/js/lib/rich-response/parse';
export declare function rejectOptionalRenderer(): void;
export default function Prepared(props: { block: RichBlock; locale: string; markdown: (value: string) => ReactNode }): ReactNode;
`,
);
await writeFile(
    join(directory, 'receipt.json'),
    JSON.stringify(
        {
            schema: 'aiblue.rich-client-fixture-preparation.v1',
            source_sha256: sourceSha,
            generated_sha256: digest(compiled),
            fixture_sha256: digest(fixture),
            changed_source_boundary:
                'Only the test copy optional loader; real boundary/fallback/projection remain intact',
            browser_executed: false,
            provider_calls: 0,
            database_access: false,
        },
        null,
        2,
    ) + '\n',
);
console.log('rich_client_fixture_prepared; browser acceptance pending');
