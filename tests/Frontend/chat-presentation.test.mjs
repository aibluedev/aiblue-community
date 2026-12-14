import test from 'node:test';
import assert from 'node:assert/strict';
import { greetingName } from '../../resources/js/ai/chat-presentation.ts';
import { StreamPresentation } from '../../resources/js/ai/stream-presentation.ts';

void test('greeting uses only a suitable authenticated display name with a neutral fallback', () => {
    assert.equal(greetingName('  Will Monteiro '), 'Will');
    assert.equal(greetingName('João da Silva'), 'João');
    for (const bad of [
        null,
        '',
        'a'.repeat(81),
        'x@example.test',
        '<script>',
        'Control\u0000',
        '1234',
    ])
        assert.equal(greetingName(bad), null);
});
void test('visual streaming retains exact Unicode bytes and ordering and converges without duplication', () => {
    const text = 'Ação 😀\n\n' + '✅内容'.repeat(1000) + '\nFim.';
    const buffer = new StreamPresentation('', 0);
    buffer.receive(text, 0);
    let visible;
    for (let now = 16; now <= 240; now += 16) {
        visible = buffer.advance(now);
        assert.ok(text.startsWith(visible));
        assert.ok(!/[\uD800-\uDBFF]$/u.test(visible));
    }
    assert.equal(visible, text);
    assert.equal(buffer.pending(), false);
    assert.equal(buffer.receive('Another run', 300), 'Another run');
});

void test('a burst is paced by elapsed time and backlog, not the entire historical answer', () => {
    const old = 'x'.repeat(90000);
    const buffer = new StreamPresentation(old, 0);
    const next = old + 'y'.repeat(240);
    buffer.receive(next, 0);
    assert.equal(buffer.advance(16).length - old.length, 16);
    assert.equal(buffer.advance(96).length - old.length, 96);
    assert.equal(buffer.advance(240), next);
    for (const hz of [30, 60, 120]) {
        const b = new StreamPresentation('', 0);
        b.receive('a'.repeat(24000), 0);
        for (let now = 1000 / hz; now < 240; now += 1000 / hz) b.advance(now);
        assert.equal(b.advance(240).length, 24000);
    }
});

void test('new chunks cannot postpone the current catch-up deadline; background pause catches up', () => {
    const b = new StreamPresentation('', 0);
    b.receive('A'.repeat(300), 0);
    assert.equal(b.advance(80).length, 100);
    b.receive('A'.repeat(300) + 'B'.repeat(600), 100);
    b.advance(160);
    b.receive('A'.repeat(300) + 'B'.repeat(600) + 'C'.repeat(900), 239);
    assert.equal(b.advance(240).length, 1800);
    assert.equal(b.pending(), false);
    b.receive('A'.repeat(300) + 'B'.repeat(600) + 'C'.repeat(900) + 'D', 300);
    assert.equal(b.advance(900).length, 1801);
});

void test('Stop, terminal/error and reduced-motion flush only received text; replacements never mix runs', () => {
    for (const mode of ['Stop', 'error', 'completed', 'reduced-motion']) {
        const b = new StreamPresentation('', 0);
        b.receive('## Partial\n\n[source](https://example.test)', 0);
        b.advance(16);
        const partial = b.receive(
            '## Partial\n\n[source](https://example.test)',
            17,
            true,
        );
        assert.equal(
            partial,
            '## Partial\n\n[source](https://example.test)',
            mode,
        );
        assert.equal(b.pending(), false);
        assert.equal(b.advance(1000), partial);
        assert.equal(b.receive('New run', 1001), 'New run');
    }
});
