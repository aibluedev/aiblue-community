import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';
import { unified } from 'unified';
import remarkParse from 'remark-parse';
import remarkGfm from 'remark-gfm';
import { StreamPresentation } from '../../resources/js/ai/stream-presentation.ts';
import {
    chatMessages,
    isStopped,
} from '../../resources/js/ai/chat-run-behavior.ts';
import { searchPresentationState } from '../../resources/js/ai/search-presentation-state.ts';
import { richCandidates } from '../../resources/js/lib/rich-response/parse.ts';
import { richText } from '../../resources/js/lib/rich-response/projection.ts';

const source = (path) =>
    readFile(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');
const fixture = (path) =>
    readFile(
        new URL(`./fixtures/rich-response/${path}`, import.meta.url),
        'utf8',
    );
const cases = JSON.parse(await fixture('stream-cases.json')).cases;
const spec = (id) => {
    const found = cases.find((entry) => entry.id === id);
    assert.ok(found);
    return found.input;
};
const rich = (text) =>
    richCandidates(
        text,
        unified().use(remarkParse).use(remarkGfm).parse(text),
        'assistant',
    );
const fence = (raw) => `\`\`\`aiblue-rich\n${raw}\n\`\`\``;

await test(`STR-06 exact presentation boundary: ${spec('STR-06')}`, async () => {
    const full = `Already visible prose.\n\n${fence(await fixture('valid/chart.json'))}`;
    const interrupted = full.slice(0, -2);
    const buffer = new StreamPresentation('', 0);
    buffer.receive(interrupted, 0);
    buffer.advance(16);
    assert.equal(buffer.receive(interrupted, 17, true), interrupted);
    assert.equal(buffer.pending(), false);
    assert.equal(buffer.advance(10000), interrupted);
    assert.equal(rich(interrupted).length, 0);
    const messages = Object.freeze([
        Object.freeze({
            id: 'q',
            role: 'user',
            content: 'Question',
            run_id: 'run',
        }),
        Object.freeze({
            id: 'partial',
            role: 'assistant',
            content: interrupted,
            run_id: 'run',
        }),
    ]);
    const original = Object.freeze({
        id: 'run',
        state: 'cancelled',
        cancel_requested: true,
        output: interrupted,
    });
    const lateAccountingSnapshot = Object.freeze({
        ...original,
        state: 'failed',
        error_code: 'operator_resolved_unknown_outcome',
    });
    assert.equal(isStopped(lateAccountingSnapshot), true);
    assert.deepEqual(
        chatMessages(messages, [original]),
        chatMessages(messages, [lateAccountingSnapshot]),
    );
    assert.equal(
        chatMessages(messages, [lateAccountingSnapshot])[1].content,
        interrupted,
    );
    // Actual ledger/provider settlement is outside these pure presentation APIs; no fabricated receipt assertion.
});

await test(`STR-08 reconnect/replacement uses existing stream and history logic: ${spec('STR-08')}`, async () => {
    const content = fence(await fixture('valid/table.json'));
    const buffer = new StreamPresentation('', 0);
    buffer.receive(content, 0);
    assert.equal(buffer.advance(240), content);
    for (let poll = 0; poll < 10; poll++)
        assert.equal(buffer.receive(content, 250 + poll), content);
    assert.equal(rich(content).length, 1);
    const question = {
        id: 'q',
        role: 'user',
        content: 'Question',
        run_id: 'run',
    };
    const run = { id: 'run', state: 'reconciling', output: content };
    const pending = chatMessages([question], [run]);
    const saved = { id: 'saved', role: 'assistant', content, run_id: 'run' };
    assert.equal(
        pending.filter((message) => message.role === 'assistant').length,
        1,
    );
    assert.deepEqual(chatMessages([question, saved], [run]), [question, saved]);
    assert.equal(
        buffer.receive('Replacement response', 1000),
        'Replacement response',
    );
    assert.equal(rich(buffer.advance(2000)).length, 0);
});

await test(`STR-10 exact source expiry/revocation immediately hides derivatives: ${spec('STR-10')}`, () => {
    const html = '<div>Authorized suggestions</div>';
    assert.equal(
        searchPresentationState(html, html, 101, false, 100000).valid,
        true,
    );
    for (const expiration of [
        100,
        99,
        0,
        -1,
        NaN,
        Infinity,
        Number.MAX_VALUE,
    ]) {
        assert.deepEqual(
            searchPresentationState(html, html, expiration, false, 100000),
            { liveHtml: null, valid: false },
        );
    }
    assert.deepEqual(searchPresentationState(null, html, 101, false, 100000), {
        liveHtml: null,
        valid: false,
    });
    assert.equal(
        searchPresentationState(
            '<div>New source</div>',
            html,
            101,
            false,
            100000,
        ).valid,
        false,
    );
    assert.equal(
        searchPresentationState(html, html, 101, true, 100000).valid,
        false,
    );
});

await test('actual SearchPresentation wires synchronous clock expiry and gates both response/citations', async () => {
    const raw = await source('ai/search-presentation.tsx');
    const tree = ts.createSourceFile(
        'search-presentation.tsx',
        raw,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const expressions = [];
    function visit(node) {
        if (
            ts.isCallExpression(node) &&
            node.expression.getText(tree) === 'searchPresentationState'
        )
            expressions.push(node);
        ts.forEachChild(node, visit);
    }
    visit(tree);
    assert.equal(expressions.length, 1);
    assert.equal(expressions[0].arguments.at(-1).getText(tree), 'Date.now()');
    assert.ok(raw.includes('{valid && children}'));
    assert.ok(raw.includes('{valid && citations.length > 0'));
    assert.ok(raw.includes('if (!liveHtml) return;'));
});

await test(`STR-11 fallback retains all authored fields without reprocessing generation: ${spec('STR-11')}`, async () => {
    for (const name of await readdir(
        new URL('./fixtures/rich-response/valid/', import.meta.url),
    )) {
        const text = fence(await fixture(`valid/${name}`));
        const candidate = rich(text)[0];
        assert.ok(candidate);
        assert.ok(richText(candidate.block).trim());
    }
    const raw = await source('components/chat/rich-response/presentation.tsx');
    assert.ok(raw.includes('getDerivedStateFromError'));
    assert.ok(raw.includes('<Suspense fallback={fallback}>'));
    assert.ok(raw.includes('richText('));
});

await test(`STR-16 exact presentation dependency guard: ${spec('STR-16')}`, async () => {
    const modules = [
        'ai/stream-presentation.ts',
        'ai/chat-run-behavior.ts',
        'lib/rich-response/parse.ts',
        'lib/rich-response/projection.ts',
        'lib/rich-response/semantic.ts',
        'components/chat/rich-response/use-rich-text.ts',
        'lib/rich-response/remark.ts',
        'components/chat/rich-response/presentation.tsx',
        'components/chat/rich-response/view.tsx',
        'components/chat/rich-response/math.tsx',
        'components/chat/rich-response/flow.tsx',
    ];
    const forbiddenCalls = new Set([
        'fetch',
        'XMLHttpRequest',
        'WebSocket',
        'EventSource',
        'sendBeacon',
        'api',
        'submit',
        'reserve',
        'charge',
        'mutate',
        'setTimeout',
        'setInterval',
    ]);
    for (const path of modules) {
        const raw = await source(path);
        const tree = ts.createSourceFile(
            path,
            raw,
            ts.ScriptTarget.Latest,
            true,
            path.endsWith('.tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
        );
        function visit(node) {
            if (ts.isImportDeclaration(node)) {
                const target = node.moduleSpecifier.text;
                assert.ok(
                    target === 'react' ||
                        target.startsWith('./') ||
                        target.startsWith('../'),
                    `${path}: ${target}`,
                );
            }
            if (ts.isCallExpression(node) || ts.isNewExpression(node)) {
                const expression = node.expression;
                const name = ts.isIdentifier(expression)
                    ? expression.text
                    : ts.isPropertyAccessExpression(expression)
                      ? expression.name.text
                      : '';
                assert.ok(!forbiddenCalls.has(name), `${path}: ${name}`);
            }
            ts.forEachChild(node, visit);
        }
        visit(tree);
    }
    // This is an exact-source no-effect guard, not live provider/accounting acceptance.
});
