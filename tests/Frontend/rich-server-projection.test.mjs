import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile, readdir } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { validateRichPayload } from '../../resources/js/lib/rich-response/parse.ts';
import { richMarkdown } from '../../resources/js/lib/rich-response/projection.ts';

const fixtures = new URL('./fixtures/rich-response/', import.meta.url);
const fixture = (name) => readFile(new URL(name, fixtures), 'utf8');
const php = process.env.AIBLUE_TEST_PHP || 'php';
function probe(cases) {
    const child = spawnSync(
        php,
        [
            fileURLToPath(
                new URL(
                    '../Fixtures/rich-projection-probe.php',
                    import.meta.url,
                ),
            ),
        ],
        { input: JSON.stringify(cases), encoding: 'utf8', maxBuffer: 4194304 },
    );
    assert.equal(
        child.error,
        undefined,
        'Existing PHP8.4 and locked vendor are required; set AIBLUE_TEST_PHP if PHP is not on PATH',
    );
    assert.equal(child.status, 0, child.stderr);
    assert.equal(child.stderr, '');
    return JSON.parse(child.stdout);
}
const fence = (raw) => `\`\`\`aiblue-rich\n${raw}\n\`\`\``;
const file = (path) =>
    readFile(new URL(`../../${path}`, import.meta.url), 'utf8');

for (const name of await readdir(new URL('valid/', fixtures))) {
    await test(`exact TS/PHP/original Markdown golden: ${name}`, async () => {
        const raw = await fixture(`valid/${name}`);
        const parsed = validateRichPayload(raw);
        assert.equal(parsed.ok, true);
        const expected = await fixture(
            `expected-text/${name.replace(/\.json$/, '.md')}`,
        );
        const references = 'Unresolved fixture source references';
        assert.equal(
            richMarkdown(parsed.block, 'Unavailable', references),
            expected,
        );
        const [result] = probe([{ operation: 'validate', raw, references }]);
        assert.equal(result.valid, true);
        assert.equal(result.markdown, expected);
        const [normal] = probe([{ operation: 'validate', raw }]);
        assert.equal(normal.markdown, richMarkdown(parsed.block));
    });
}

await test('both actual validators reject every original invalid fixture', async () => {
    const cases = [];
    for (const name of await readdir(new URL('invalid/', fixtures))) {
        const raw = await fixture(`invalid/${name}`);
        assert.equal(validateRichPayload(raw).ok, false, name);
        cases.push({ operation: 'validate', raw });
    }
    assert.ok(
        probe(cases).every(
            (result) => !result.valid && result.markdown === null,
        ),
    );
});

await test('server root AST projection preserves all surrounding canonical bytes and leaves nested/unfinished/unknown content inert', async () => {
    const raw = await fixture('valid/callout.json');
    const block = fence(raw);
    const ordinary = 'Before\r\n\r\n';
    const tail = '\r\n\r\nAfter 👩🏽‍💻';
    const projected = probe([
        { operation: 'project', raw: ordinary + block + tail },
    ])[0];
    assert.equal(
        projected.content,
        ordinary +
            richMarkdown(validateRichPayload(raw).block).trimEnd() +
            tail,
    );
    assert.equal(projected.rich, true);
    const inert = [
        `\`\`\`\`text\n${block}\n\`\`\`\``,
        block
            .split('\n')
            .map((line) => `> ${line}`)
            .join('\n'),
        '- Example:\n\n' +
            block
                .split('\n')
                .map((line) => `  ${line}`)
                .join('\n'),
        block.slice(0, -2),
        fence(await fixture('invalid/unknown-version.json')),
    ];
    probe(inert.map((raw) => ({ operation: 'project', raw }))).forEach(
        (result, index) => {
            assert.equal(result.rich, false);
            assert.equal(result.content, inert[index]);
        },
    );
});

await test('server reuses frontend budgets and never converts excess blocks into a partial truth claim', async () => {
    const raw = await fixture('valid/callout.json');
    const many = Array(25).fill(fence(raw)).join('\n\n');
    const result = probe([{ operation: 'project', raw: many }])[0];
    assert.equal((result.content.match(/```aiblue-rich/g) || []).length, 1);
    const large = JSON.parse(await fixture('valid/columns.json'));
    large.panels.forEach((panel) => (panel.body = 'x'.repeat(4000)));
    const payload = JSON.stringify(large);
    const twentyFour = Array(24).fill(fence(payload)).join('\n\n');
    const bounded = probe([{ operation: 'project', raw: twentyFour }])[0];
    assert.ok((bounded.content.match(/```aiblue-rich/g) || []).length > 0);
});

await test('escaped aliases of duplicate and prototype keys are rejected, including overflows and unknown keys', () => {
    const values = [
        '{"schema":"aiblue.rich/1","schema":"aiblue.rich/1"}',
        '{"a":1,"\\u0061":2}',
        '{"\\u005f_proto__":1}',
        '{"constructor":1}',
        '{"prototype":1}',
        '['.repeat(9) + '0' + ']'.repeat(9),
        '{"n":1e999}',
    ];
    for (const value of values)
        assert.equal(validateRichPayload(value).ok, false);
    assert.ok(
        probe(values.map((raw) => ({ operation: 'validate', raw }))).every(
            (result) => !result.valid,
        ),
    );
});

await test('existing authorization, run, managed-origin, grounding and live source guards precede projection', async () => {
    const bridge = await file('app/Platform/AI/DocumentBridge.php');
    const completed = bridge.slice(
        bridge.indexOf('public function completedResponse'),
        bridge.indexOf('private function responseReferences'),
    );
    const projectAt = completed.indexOf('->project(');
    for (const guard of [
        '->conversation(',
        'managedOrigin(',
        'response_not_completed',
        'grounded_result_document_reuse_unavailable',
        'responseReferences(',
    ])
        assert.ok(
            completed.indexOf(guard) >= 0 &&
                completed.indexOf(guard) < projectAt,
            guard,
        );
    const working = bridge.slice(
        bridge.indexOf('public function workingResponse'),
        bridge.indexOf('public function conversations'),
    );
    for (const guard of [
        '->conversation(',
        'managedOrigin(',
        'grounded_result_document_reuse_unavailable',
        'document_not_requested',
        'document_generation_incomplete',
        'responseReferences(',
    ])
        assert.ok(
            working.indexOf(guard) >= 0 &&
                working.indexOf(guard) < working.indexOf('->project('),
            guard,
        );
    assert.ok(
        bridge.includes(
            'substr_count($normalize($rendered), $normalize($selection)) === 1',
        ),
    );
    assert.ok(
        bridge.includes(
            "->source($w, $project, $d['source_version'], $conversation)",
        ),
    );
});

await test('projection endpoint is an existing guarded read-only document operation and copy never falls back after rejection', async () => {
    const routes = await file('routes/documents.php');
    assert.ok(
        routes.includes(
            "Route::get('/response-projection', [DocumentController::class, 'responseProjection'])",
        ),
    );
    assert.ok(
        routes.indexOf("AIRequestLimits::class.':document_read'") <
            routes.indexOf("'/response-projection'"),
    );
    const controller = await file(
        'app/Http/Controllers/DocumentController.php',
    );
    const method = controller.slice(
        controller.indexOf('public function responseProjection'),
        controller.indexOf('public function save'),
    );
    assert.ok(
        method.includes('->completedResponse(') &&
            method.includes("'private, no-store'"),
    );
    for (const forbidden of ['->create(', '->save(', '->fromRun(', '->submit('])
        assert.ok(!method.includes(forbidden));
    const copy = await file('resources/js/ai/copy-message.tsx');
    assert.ok(
        copy
            .replace(/\s+/g, ' ')
            .includes('loadContent ? await loadContent() : content'),
    );
    assert.ok(copy.includes("setStatus('failed')") && copy.includes('finally'));
    const actions = await file('resources/js/documents/response-actions.tsx');
    assert.ok(
        actions
            .replace(/\s+/g, ' ')
            .includes(
                "restricted || !message.content.includes('aiblue-rich') ? undefined",
            ),
    );
});

await test('schema resides in the existing resources runtime COPY boundary', async () => {
    const docker = await file('docker/production/Dockerfile');
    assert.ok(
        docker.includes(
            'COPY --from=build --chown=root:root /var/www/html/resources ./resources',
        ),
    );
    const backend = await file('app/Platform/AI/RichResponseProjection.php');
    assert.ok(
        backend.includes(
            '/resources/js/lib/rich-response/rich-block.schema.json',
        ),
    );
});

await test('numeric and escaped-Unicode parity follows the same strict wire contract', async () => {
    const table = JSON.parse(await fixture('valid/table.json'));
    const numbers = [
        0, -0, 1e-6, 1e-7, -1e-7, 1e15, -1e15, 0.30000000000000004,
    ];
    table.headers = ['Value', 'Repeated'];
    table.rows = numbers.map((number) => [number, number]);
    const raw = JSON.stringify(table);
    assert.equal(
        probe([{ operation: 'validate', raw }])[0].markdown,
        richMarkdown(validateRichPayload(raw).block),
    );
    const callout = await fixture('valid/callout.json');
    for (const escape of ['\\ud800', '\\udc00', '\\ud800x']) {
        const body = JSON.parse(callout);
        body.body = 'PLACEHOLDER';
        const raw = JSON.stringify(body).replace('PLACEHOLDER', escape);
        assert.equal(validateRichPayload(raw).ok, false);
        assert.equal(probe([{ operation: 'validate', raw }])[0].valid, false);
    }
    const valid = JSON.parse(callout);
    valid.body = '😀 ה e\u0301';
    assert.equal(
        probe([{ operation: 'validate', raw: JSON.stringify(valid) }])[0]
            .markdown,
        richMarkdown(validateRichPayload(JSON.stringify(valid)).block),
    );
});
