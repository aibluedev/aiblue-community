import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    needsPasteAttachment,
    pastedTextFile,
} from '../../resources/js/ai/large-paste.ts';

await test('short paste stays inline, including when replacing selected text', () => {
    assert.equal(needsPasteAttachment('Olá', 'Compare: ', 9, 9), false);
    const draft = 'a'.repeat(6000);
    assert.equal(needsPasteAttachment('ABC', draft, 0, 3), false);
    assert.equal(needsPasteAttachment('ABC', draft, 0, 2), true);
});

for (const [name, text] of [
    [
        '466 Markdown lines',
        Array.from({ length: 466 }, (_, i) => `- ${i}: ação e 🧪  `).join(
            '\r\n',
        ),
    ],
    ['50,000 Unicode characters', 'á界🧪\t\r\n'.repeat(8333) + 'Ω\n'],
]) {
    await test(`${name} is attached without changing any UTF-8 bytes`, async () => {
        const instruction = 'Compare the conclusions.';
        assert.equal(
            needsPasteAttachment(text, instruction, 0, instruction.length),
            true,
        );
        const file = pastedTextFile(text, 'fixture');
        assert.equal(file.name, 'pasted-text-fixture.md');
        const data = new FormData();
        data.append('file', file);
        assert.deepEqual(
            new Uint8Array(await data.get('file').arrayBuffer()),
            new TextEncoder().encode(text),
        );
    });
}
