import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    pagePreparationLabel,
    preparationSummary,
    preparationProblem,
} from '../../resources/js/ai/source-preparation.ts';

await test('PDF rejection explains the actual cause in place of a zero-text summary', () => {
    for (const [reason, expected] of [
        ['active_pdf_not_supported', /unsupported attachment/],
        ['encrypted_or_invalid_pdf', /encrypted or invalid/],
        ['pdf_structure_limit', /processing limit/],
        [
            'pdf_page_coverage_unverifiable',
            /page coverage could not be verified/,
        ],
    ]) {
        const coverage = { reason, pages: 0, characters: 0 };
        const summary = preparationSummary(coverage, false);
        assert.match(summary, expected);
        assert.doesNotMatch(summary, /0 extracted characters/);
        assert.equal(preparationProblem(coverage, false), summary);
    }
});
await test('retained native text, blank pages and failed OCR are not conflated', () => {
    assert.equal(
        pagePreparationLabel(
            {
                status: 'partial',
                page: 6,
                method: 'native_text_with_incomplete_ocr',
                usable_characters: 1225,
            },
            true,
        ),
        'Texto disponível; OCR de imagens incompleto',
    );
    assert.equal(
        pagePreparationLabel(
            { status: 'blank', page: 2, method: 'blank' },
            false,
        ),
        'Blank page',
    );
    assert.match(
        pagePreparationLabel(
            { status: 'failed', page: 6, method: 'page_ocr' },
            true,
        ),
        /não comprova/,
    );
    assert.match(
        pagePreparationLabel(
            {
                status: 'failed',
                state: 'ocr_required',
                page: 1,
                method: 'page_ocr',
            },
            false,
        ),
        /processing limit/,
    );
});
await test('summary describes text availability, not successful analysis or complete OCR', () => {
    const c = { extracted_pages: 6, pages: 6, characters: 45745 };
    assert.match(
        preparationSummary(c, true),
        /Texto disponível em 6 de 6 páginas/,
    );
    assert.match(
        preparationSummary(c, false),
        /Text available on 6 of 6 pages/,
    );
    assert.doesNotMatch(
        preparationSummary(c, false),
        /analyzed|complete review/,
    );
    assert.match(
        preparationSummary({ ...c, blank_pages: [2] }, true),
        /1 em branco/,
    );
});
await test('unknown or failed page detection cannot imply complete zero-of-zero coverage', () => {
    for (const coverage of [
        {},
        { pages: 0, extracted_pages: 0, characters: 0 },
        { pages: 0, characters: 42 },
    ]) {
        assert.match(
            preparationSummary(coverage, true),
            /indisponível.*cobertura não comprovada/,
        );
        assert.match(
            preparationSummary(coverage, false),
            /count unavailable.*coverage not established/,
        );
        assert.doesNotMatch(preparationSummary(coverage, true), /0 de 0/);
        assert.doesNotMatch(preparationSummary(coverage, false), /0 of 0/);
    }
});

await test('Word uses logical segments and actionable localized failures, never invented pages', () => {
    const coverage = {
        page_unit: 'word_text_segment',
        pages: 2,
        extracted_pages: 2,
        characters: 7800,
    };
    assert.match(preparationSummary(coverage, true), /segmentos/);
    assert.doesNotMatch(preparationSummary(coverage, true), /páginas/);
    assert.match(preparationSummary(coverage, false), /segments/);
    assert.match(
        preparationProblem({ reason: 'word_encrypted_not_supported' }, true),
        /senha/,
    );
    assert.match(
        preparationProblem(
            { reason: 'word_content_not_fully_extractable' },
            false,
        ),
        /blocked/,
    );
    assert.match(
        preparationProblem({ reason: 'word_processing_timeout' }, true),
        /prazo/,
    );
});

await test('Preparation outage preserves originals and directs PT/EN recovery to the worker without blaming format', () => {
    const pt = preparationProblem({ reason: 'parser_unavailable' }, true);
    const en = preparationProblem({ reason: 'parser_unavailable' }, false);
    assert.match(pt, /original foi preservado/);
    assert.match(pt, /fila e o processador/);
    assert.match(en, /original was preserved/);
    assert.match(en, /queue and worker/);
    assert.doesNotMatch(pt + en, /criptograf|encrypt|PDF/);
});
