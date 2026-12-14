import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/ai/api.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
const { humanError, humanRunError } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);

await test('proven-unsent guard refusal differs from uncertain accepted work in PT/EN', () => {
    for (const pt of [true, false]) {
        const refused = humanError('serialized_request_integrity_failed', pt);
        const unknown = humanError('execution_interrupted', pt);
        assert.notEqual(refused, unknown);
        assert.ok(refused.includes(pt ? 'antes do envio' : 'before transport'));
        assert.ok(!refused.includes('serialized_request_integrity_failed'));
        const count = humanError('input_count_unavailable', pt);
        assert.ok(count.includes(pt ? 'administrador' : 'administrator'));
        assert.ok(!count.includes(pt ? 'tente novamente' : 'try again'));
    }
});

await test('connection closure and read timeout explain uncertain receipt without blaming coverage or output limit', () => {
    for (const pt of [true, false]) {
        for (const code of [
            'provider_connection_closed_before_receipt',
            'provider_stream_read_timeout',
        ]) {
            const text = humanError(code, pt);
            assert.ok(text.includes(pt ? 'recibo final' : 'final'));
            assert.ok(text.includes(pt ? 'não reenvie' : 'do not resend'));
            assert.ok(!text.includes(code));
        }
    }
});

await test('run warning is localized once and never duplicates reconciliation guidance', () => {
    for (const pt of [true, false]) {
        for (const code of [
            'provider_connection_closed_before_receipt',
            'provider_stream_read_timeout',
            'execution_interrupted',
            'anthropic_usage_unknown',
            'provider_stream_limit',
            'provider_stream_resource_limit',
            'response_storage_limit',
        ]) {
            const warning = humanRunError(code, 'reconciling', pt);
            assert.equal(
                warning.split(pt ? 'não reenvie' : 'do not resend').length - 1,
                1,
            );
            assert.ok(!warning.includes(code));
        }
        assert.ok(
            !humanRunError(
                'serialized_request_integrity_failed',
                'failed',
                pt,
            ).includes(pt ? 'uso é incerto' : 'Usage is uncertain'),
        );
    }
});

await test('context handoff and Skill failures explain preserved drafts without granting access or automatic retry', () => {
    for (const pt of [true, false]) {
        const model = humanError('model_policy_changed', pt);
        assert.ok(model.includes(pt ? 'rascunho' : 'draft'));
        const history = humanError('history_source_unavailable', pt);
        const skill = humanError('skill_requirements_incompatible', pt);
        assert.ok(history.includes(pt ? 'rascunho' : 'draft'));
        assert.ok(history.includes(pt ? 'automaticamente' : 'automatically'));
        assert.ok(skill.includes(pt ? 'permissões' : 'permissions'));
        assert.ok(!history.includes('history_source_unavailable'));
        assert.ok(!skill.includes('skill_requirements_incompatible'));
    }
});

await test('a settled response limit and an uncertain stream request different operator actions', () => {
    for (const pt of [true, false]) {
        const output = humanRunError(
            'provider_output_limit_reached',
            'failed',
            pt,
        );
        assert.ok(
            output.includes(pt ? 'limite de tokens' : 'response token limit'),
        );
        assert.ok(
            !output.includes(pt ? 'uso é incerto' : 'Usage is uncertain'),
        );
        assert.ok(
            humanError('context_exceeds_verified_limit:1000000', pt).includes(
                pt ? '1.000.000' : '1,000,000',
            ),
        );
    }
});
