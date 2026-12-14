import test from 'node:test';
import assert from 'node:assert/strict';
import {
    plainPaste,
    formatSelection,
    decodeDraft,
    folderPath,
    sameText,
} from '../../resources/js/documents/editing.ts';

void test('Canvas paste preserves Portuguese/English text and strips controls without interpreting HTML', () => {
    assert.equal(
        plainPaste('Ação\r\nOlá\u0000\u0007\tworld\r<script>x</script>'),
        'Ação\nOlá\tworld\n<script>x</script>',
    );
});
void test('code formatting cannot prematurely close a selected nested Markdown fence', () => {
    const formatted = formatSelection('abc```\ncode', 0, 11, 'code');
    assert.ok(formatted.text.startsWith('````text\n'));
    assert.ok(formatted.text.endsWith('\n````'));
});
void test('link formatting rejects active protocols and safely encodes destination parentheses', () => {
    assert.throws(() =>
        formatSelection('link', 0, 4, 'link', 'text', 'javascript:alert(1)'),
    );
    assert.equal(
        formatSelection(
            'link',
            0,
            4,
            'link',
            'text',
            'https://example.test/(a)',
        ).text,
        '[link](https://example.test/%28a%29)',
    );
});
void test('draft recovery only accepts bounded structured content; folder rendering terminates cycles', () => {
    assert.equal(decodeDraft('{broken'), null);
    assert.equal(
        decodeDraft(
            JSON.stringify({
                title: 'A',
                content: 'x'.repeat(128001),
                base_version: 1,
                updated_at: 1,
                writer: 'a',
            }),
        ),
        null,
    );
    const draft = {
        title: 'Título',
        content: 'text',
        base_version: 3,
        updated_at: 123,
        writer: 'tab',
    };
    assert.deepEqual(decodeDraft(JSON.stringify(draft)), draft);
    assert.equal(
        sameText(draft, { title: 'Título', content: 'changed' }),
        false,
    );
    assert.equal(
        folderPath(
            [
                { id: 'a', name: 'Root', parent_id: 'b' },
                { id: 'b', name: 'Child', parent_id: 'a' },
            ],
            'a',
        ),
        'Child / Root',
    );
});

import { documentTitle } from '../../resources/js/documents/presentation.ts';
await test('requested documents use a user-facing heading as editable title', () => {
    assert.equal(
        documentTitle('# Weekly report\n\nText', 'Create a report'),
        'Weekly report',
    );
    assert.equal(
        documentTitle('Short text', 'Requested report'),
        'Requested report',
    );
});
