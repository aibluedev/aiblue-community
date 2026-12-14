import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    appendDictation,
    recordingMime,
    microphoneError,
} from '../../resources/js/ai/voice-behavior.ts';

await test('dictation appends without replacing current typed text or silently truncating', () => {
    assert.equal(
        appendDictation('Meu rascunho', '  Nova frase.  '),
        'Meu rascunho Nova frase.',
    );
    assert.equal(
        appendDictation('Meu rascunho\n', 'Nova frase.'),
        'Meu rascunho\nNova frase.',
    );
    assert.equal(appendDictation('x'.repeat(5999), 'voz'), null);
    assert.equal(appendDictation('draft', '   '), 'draft');
});
await test('recording formats support WebM and Safari MP4 with explicit unsupported outcome', () => {
    assert.equal(
        recordingMime((t) => t === 'audio/mp4'),
        'audio/mp4',
    );
    assert.equal(
        recordingMime(() => false),
        null,
    );
    assert.equal(microphoneError('NotAllowedError'), 'voice_permission_denied');
    assert.equal(microphoneError('NotFoundError'), 'voice_no_device');
});
