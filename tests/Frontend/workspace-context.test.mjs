import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    emptyInheritance,
    selectContextSection,
    contextError,
} from '../../resources/js/ai/workspace-context.ts';

await test('inheritance starts off and instruction/factual selections stay distinct without duplicate IDs', () => {
    const off = emptyInheritance();
    assert.deepEqual(off, {
        enabled: false,
        version_id: null,
        instruction_sections: [],
        factual_sections: [],
    });
    const instruction = { id: 'writing', kind: 'instructions' };
    const fact = { id: 'organization', kind: 'factual' };
    let enabled = { ...off, enabled: true, version_id: 'pinned-version' };
    enabled = selectContextSection(enabled, instruction, true);
    enabled = selectContextSection(enabled, instruction, true);
    enabled = selectContextSection(enabled, fact, true);
    assert.deepEqual(enabled.instruction_sections, ['writing']);
    assert.deepEqual(enabled.factual_sections, ['organization']);
    assert.deepEqual(off.instruction_sections, []);
    assert.equal(
        selectContextSection(enabled, instruction, false).factual_sections[0],
        'organization',
    );
    assert.notEqual(
        emptyInheritance().instruction_sections,
        off.instruction_sections,
    );
});

await test('conflicts, deactivation and unavailable sections have localized recovery without disclosing payloads', () => {
    assert.match(contextError('workspace_context_changed', true), /Outra aba/);
    assert.match(
        contextError('workspace_context_changed', false),
        /Another tab/,
    );
    assert.match(
        contextError('workspace_context_inactive', true),
        /desativado/,
    );
    assert.match(
        contextError('workspace_context_section_unavailable', false),
        /unavailable/,
    );
    assert.match(
        contextError('profile_context_incompatible_draft_preserved', true),
        /rascunho/,
    );
    assert.doesNotMatch(
        contextError('secret-private-input', false),
        /secret-private-input/,
    );
});
