import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import { test } from 'node:test';
import { unified } from 'unified';
import remarkParse from 'remark-parse';
import remarkGfm from 'remark-gfm';
import {
    richCandidates,
    validateRichPayload,
} from '../../resources/js/lib/rich-response/parse.ts';

const fixtures = new URL('./fixtures/rich-response/', import.meta.url);
const load = (name) => readFile(new URL(name, fixtures), 'utf8');
const parse = (source, role = 'assistant') =>
    richCandidates(
        source,
        unified().use(remarkParse).use(remarkGfm).parse(source),
        role,
    );
const fence = (body) => `\`\`\`aiblue-rich\n${body}\n\`\`\``;
const streamCases = JSON.parse(await load('stream-cases.json')).cases;
const implemented = new Set();
const stream = (id, run) => {
    const spec = streamCases.find((entry) => entry.id === id);
    assert.ok(spec, `Missing authoritative case ${id}`);
    implemented.add(id);
    return test(`${id}: ${spec.input} → ${spec.expected}`, run);
};

for (const directory of ['valid', 'invalid']) {
    for (const name of await readdir(new URL(`${directory}/`, fixtures))) {
        await test(`original corpus ${directory}/${name}`, async () => {
            const body = await load(`${directory}/${name}`);
            assert.equal(validateRichPayload(body).ok, directory === 'valid');
            assert.equal(
                parse(fence(body)).length,
                directory === 'valid' ? 1 : 0,
            );
        });
    }
}

await stream('STR-01', () => {
    const text = 'ordinary טקסט text 👩🏽‍💻 e\u0301';
    let prefix = '';
    for (const point of text) {
        prefix += point;
        assert.deepEqual(parse(prefix), []);
    }
    assert.equal(prefix, text);
});
await stream('STR-02', async () => {
    const source = fence(await load('valid/callout.json'));
    const bytes = new TextEncoder().encode(source);
    for (let split = 0; split <= bytes.length; split++) {
        const decoder = new TextDecoder('utf-8', { fatal: true });
        const first = decoder.decode(bytes.slice(0, split), { stream: true });
        const second = decoder.decode(bytes.slice(split));
        assert.equal(first + second, source);
        assert.equal(parse(first + second).length, 1);
        if (split < bytes.length) assert.equal(parse(first).length, 0);
    }
});
await stream('STR-03', async () => {
    assert.deepEqual(
        parse(`\`\`\`aiblue-rich\n${await load('valid/callout.json')}\n`),
        [],
    );
});
await stream('STR-04', async () => {
    const source = `Before\n\n${fence(await load('invalid/unknown-version.json'))}\n\nAfter`;
    assert.deepEqual(parse(source), []);
    assert.ok(source.startsWith('Before') && source.endsWith('After'));
});
await stream('STR-05', async () => {
    const source = fence(await load('valid/callout.json'));
    for (const nested of [
        `\`\`\`\`text\n${source}\n\`\`\`\``,
        source
            .split('\n')
            .map((line) => `> ${line}`)
            .join('\n'),
        '- Example:\n\n' +
            source
                .split('\n')
                .map((line) => `  ${line}`)
                .join('\n'),
    ]) {
        assert.deepEqual(parse(nested), []);
    }
});
await stream('STR-07', async () => {
    const source = fence(await load('valid/table.json'));
    assert.deepEqual(parse(source), parse(source));
    assert.equal(parse(source).length, 1); // Pure derivation, no retained duplicate state.
});
await stream('STR-08', async () => {
    assert.equal(parse(fence(await load('valid/table.json'))).length, 1);
    assert.deepEqual(parse('replacement'), []);
    assert.deepEqual(parse(''), []);
});
await stream('STR-09', async () => {
    const source = fence(await load('valid/chart.json'));
    assert.deepEqual(parse(source), parse(JSON.parse(JSON.stringify(source))));
});
await stream('STR-12', async () => {
    const source = Array(25)
        .fill(fence(await load('valid/callout.json')))
        .join('\n\n');
    assert.equal(parse(source).length, 24);
    const body = JSON.parse(await load('valid/columns.json'));
    body.panels.forEach((entry) => {
        entry.body = 'x'.repeat(4000);
    });
    const raw = JSON.stringify(body);
    assert.ok(validateRichPayload(raw).ok);
    const admitted = parse(Array(24).fill(fence(raw)).join('\n\n'));
    assert.ok(admitted.length < 24 && admitted.length > 0);
    assert.ok(admitted.length * new TextEncoder().encode(raw).length <= 131072);
});
await stream('STR-13', async () => {
    const source = fence(await load('valid/callout.json'));
    for (const role of ['user', 'tool', 'retrieved'])
        assert.deepEqual(parse(source, role), []);
});
await stream('STR-14', async () => {
    const body = JSON.parse(await load('valid/callout.json'));
    body.body = fence(await load('valid/table.json'));
    assert.equal(parse(fence(JSON.stringify(body))).length, 1);
});
await stream('STR-15', async () => {
    const body = JSON.parse(await load('valid/callout.json'));
    body.body = 'עברית 👩🏽‍💻 e\u0301';
    const source = fence(JSON.stringify(body)).replaceAll('\n', '\r\n');
    const bytes = new TextEncoder().encode(source);
    for (let split = 0; split <= bytes.length; split++) {
        const decoder = new TextDecoder('utf8', { fatal: true });
        const joined =
            decoder.decode(bytes.slice(0, split), { stream: true }) +
            decoder.decode(bytes.slice(split));
        assert.equal(joined, source);
        assert.equal(parse(joined)[0].block.body, body.body);
    }
});

await test('terminal fence must really close and metadata never grants eligibility', async () => {
    const raw = await load('valid/callout.json');
    for (const source of [
        `\`\`\`\`aiblue-rich\n${raw}\n\`\`\``,
        fence(raw).replace('aiblue-rich', 'aiblue-rich other'),
        fence(raw).replace(/```$/, '~~~'),
    ])
        assert.deepEqual(parse(source), []);
    assert.equal(parse(`~~~aiblue-rich\n${raw}\n~~~~`).length, 1);
});
await test('depth, duplicate keys and forbidden keys are rejected before schema validation', () => {
    for (const key of ['__proto__', 'constructor', 'prototype'])
        assert.equal(validateRichPayload(`{"${key}":1}`).reason, 'json');
    assert.equal(validateRichPayload('{"a":1,"a":2}').reason, 'json');
    assert.equal(
        validateRichPayload('['.repeat(9) + '0' + ']'.repeat(9)).reason,
        'json',
    );
});
await test('opaque source IDs cannot smuggle newline, URL, or executable associations', async () => {
    const body = JSON.parse(await load('valid/sources.json'));
    for (const reference of [
        'source\n',
        'https://example.invalid',
        '__proto__',
    ]) {
        body.source_refs = [reference];
        assert.equal(validateRichPayload(JSON.stringify(body)).ok, false);
    }
});
await test('original wire example preserves all seven supplied typed blocks', async () => {
    const source = await load('wire-example.md');
    const candidates = parse(source);
    assert.equal(candidates.length, 7);
    assert.deepEqual(
        candidates.map((entry) => entry.block.type),
        [
            'columns',
            'callout',
            'chart',
            'diagram',
            'sequence',
            'timeline',
            'math',
        ],
    );
    for (const candidate of candidates)
        assert.ok(
            source
                .slice(candidate.start, candidate.end)
                .startsWith('```aiblue-rich'),
        );
});
await test('explicit original stream-case coverage; remaining cases require renderer/runtime integration', () => {
    assert.deepEqual(
        streamCases
            .filter((entry) => !implemented.has(entry.id))
            .map((entry) => entry.id),
        ['STR-06', 'STR-10', 'STR-11', 'STR-16'],
    );
});
