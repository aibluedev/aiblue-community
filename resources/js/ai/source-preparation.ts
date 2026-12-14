/** Extraction receipts only. Never infer model comprehension from preparation. */
export type SourceCoverage = {
    website_url?: string;
    website_retrieved_at?: string;
    website_version?: string;
    untrusted_website_evidence?: boolean;
    website?: {
        effective_url: string;
        retrieved_at: string;
        version_id: string;
    };
    word_structure?: Record<string, string | number>;
    word_content_policy?: Record<string, string>;
    conversion?: {
        engine: string;
        engine_version: string;
        source_format: string;
        converted_format: string;
        source_sha256: string;
        converted_sha256: string;
    };
    verified_page_mapping?: boolean;
    pages?: number;
    extracted_pages?: number;
    characters?: number;
    reason?: string;
    page_unit?: string;
    spreadsheet_policy?: {
        complete_cell_extraction: boolean;
        aggregate_verified: false;
        formula_execution: false;
        model_analysis_verified: false;
    };
    spreadsheet_reference?: SpreadsheetReference;
    spreadsheet?: {
        format: string;
        rows_extracted: number;
        cells_extracted: number;
        complete_cell_extraction: boolean;
        formula_cells_without_cache: number;
        limitations: string[];
    };
    ocr?: boolean;
    blank_pages?: number[];
    incomplete_visual_pages?: number[];
    page_results?: {
        page: number;
        method: string;
        sheet_index?: number;
        sheet?: string;
        row_start?: number;
        row_end?: number;
        status: string;
        state?: string;
        reason?: string;
        native_characters?: number;
        usable_characters?: number;
    }[];
};

export type UiText = (
    en: string,
    pt?: string,
    variables?: Record<string, string | number>,
) => string;
// Legacy pure helper fallback for consumers without React; runtime UI supplies useT.
export function sourceText(pt: boolean): UiText {
    return (en, br, variables = {}) =>
        (pt ? (br ?? en) : en).replace(/\{([a-z]+)\}/g, (token, key) =>
            Object.hasOwn(variables, key) ? String(variables[key]) : token,
        );
}

export function pagePreparationLabel(
    row: NonNullable<SourceCoverage['page_results']>[number],
    pt: boolean,
    t: UiText = sourceText(pt),
): string {
    if (row.status === 'blank') return t('Blank page', 'Página em branco');
    if (row.status === 'text_extracted')
        return t('Text available', 'Texto disponível');
    if (row.status === 'partial' || (row.usable_characters ?? 0) > 0)
        return t(
            'Text available; image OCR incomplete',
            'Texto disponível; OCR de imagens incompleto',
        );
    if (row.state === 'ocr_required')
        return t(
            'OCR required; processing limit reached',
            'OCR necessário; limite de processamento atingido',
        );
    // Historical v3 metadata did not distinguish retained native text from failed OCR.
    if (row.status === 'failed')
        return t(
            'OCR failed; this result does not establish that the page has no text',
            'OCR falhou; este resultado não comprova que a página não tem texto',
        );
    return t('No readable text obtained', 'Nenhum texto legível obtido');
}

export function preparationSummary(
    coverage: SourceCoverage,
    pt: boolean,
    t: UiText = sourceText(pt),
    locale = pt ? 'pt-BR' : 'en-US',
): string {
    const pdfFailure = pdfPreparationProblem(coverage, t);
    if (pdfFailure) return pdfFailure;
    if (coverage.page_unit === 'spreadsheet_row_range') {
        return t(
            'Spreadsheet: {rows} rows and {cells} cells extracted. Extraction and model-context coverage are separate; no verified aggregate.',
            'Planilha: {rows} linhas e {cells} células extraídas. Extração e cobertura no contexto do modelo são distintas; nenhum total foi verificado.',
            {
                rows: coverage.spreadsheet?.rows_extracted ?? 0,
                cells: coverage.spreadsheet?.cells_extracted ?? 0,
            },
        );
    }
    const n = (value: number) => value.toLocaleString(locale);
    const segmented = ['logical_text_segment', 'word_text_segment'].includes(
        coverage.page_unit ?? '',
    );
    const unit = segmented ? t('segments', 'segmentos') : t('pages', 'páginas');
    const characters = n(coverage.characters ?? 0);
    if (!(typeof coverage.pages === 'number' && coverage.pages > 0))
        return t(
            '{unit} count unavailable · {characters} extracted characters; coverage not established',
            'Contagem de {unit} indisponível · {characters} caracteres extraídos; cobertura não comprovada',
            {
                unit: pt
                    ? unit
                    : segmented
                      ? t('Segment', 'Segmento')
                      : t('Page', 'Página'),
                characters,
            },
        );
    const blanks = coverage.blank_pages?.length ?? 0;
    return t(
        'Text available on {extracted} of {total} {unit}{blank} · {characters} characters',
        'Texto disponível em {extracted} de {total} {unit}{blank} · {characters} caracteres',
        {
            extracted: n(coverage.extracted_pages ?? 0),
            total: n(coverage.pages),
            unit,
            blank: blanks
                ? t('; {count} blank', '; {count} em branco', {
                      count: n(blanks),
                  })
                : '',
            characters,
        },
    );
}

export function pdfPreparationProblem(
    coverage: SourceCoverage,
    t: UiText = sourceText(false),
): string | null {
    switch (coverage.reason) {
        case 'active_pdf_not_supported':
            return t(
                'The PDF contains active content or an unsupported attachment. Export a PDF without those elements and try again.',
                'O PDF contém conteúdo ativo ou um anexo incompatível. Exporte um PDF sem esses elementos e tente novamente.',
            );
        case 'encrypted_or_invalid_pdf':
            return t(
                'The PDF is encrypted or invalid. Upload a valid, authorized unencrypted copy.',
                'O PDF está criptografado ou inválido. Anexe uma cópia válida e autorizada sem criptografia.',
            );
        case 'pdf_structure_limit':
        case 'pdf_page_limit':
            return t(
                'The PDF reached a processing limit. Try a smaller or simpler copy.',
                'O PDF atingiu um limite de processamento. Tente uma cópia menor ou mais simples.',
            );
        case 'pdf_structure_unverifiable':
        case 'pdf_page_coverage_unverifiable':
            return t(
                'The document structure or page coverage could not be verified. Export a fresh PDF from the original document and try again.',
                'Não foi possível verificar a estrutura ou a cobertura das páginas. Exporte um novo PDF a partir do documento original e tente novamente.',
            );
        default:
            return null;
    }
}

export function preparationProblem(
    coverage: SourceCoverage,
    pt: boolean,
    t: UiText = sourceText(pt),
): string {
    const pdfFailure = pdfPreparationProblem(coverage, t);
    if (pdfFailure) return pdfFailure;
    const reason = coverage.reason ?? '';
    if (reason === 'parser_unavailable')
        return t(
            'The preparation service is unavailable. The original was preserved. Ask an administrator to check the document queue and worker; no AI request needs to be resent.',
            'O serviço de preparação está indisponível. O original foi preservado. Peça ao administrador para verificar a fila e o processador; não é necessário reenviar uma solicitação de IA.',
        );
    if (reason.startsWith('spreadsheet_'))
        return t(
            'Spreadsheet preparation is incomplete or unavailable. Review the sheet/row ranges and limits. Use a smaller authorized unencrypted file; formulas are never calculated and cached results may be missing or stale.',
            'A preparação da planilha está incompleta ou indisponível. Confira abas, intervalos de linhas e limites. Use um arquivo menor autorizado e sem criptografia; fórmulas nunca são calculadas e os resultados salvos podem estar ausentes ou desatualizados.',
        );
    if (reason.startsWith('word_')) {
        const messages: Record<string, [string, string]> = {
            word_invalid_format: [
                'This file is not a valid Word document of the selected type. Export a genuine DOCX or DOC file.',
                'Este arquivo não é um documento Word válido do tipo selecionado. Exporte um DOCX ou DOC genuíno.',
            ],
            word_encrypted_not_supported: [
                'Password-protected Word files cannot be prepared. Upload an authorized unencrypted copy.',
                'Arquivos Word protegidos por senha não podem ser preparados. Anexe uma cópia autorizada sem criptografia.',
            ],
            word_active_or_external_content: [
                'Active, embedded executable or externally loaded content was refused. Export a plain DOCX without macros or linked content.',
                'Conteúdo ativo, executável incorporado ou carregado externamente foi recusado. Exporte um DOCX sem macros ou conteúdo vinculado.',
            ],
            word_content_not_fully_extractable: [
                'Some Word images, objects or blocks were not read. Full-text analysis is blocked; export the required content as a supported PDF/text file.',
                'Algumas imagens, objetos ou estruturas Word não foram lidos. A análise integral está bloqueada; exporte o conteúdo necessário em PDF/texto compatível.',
            ],
            word_processing_timeout: [
                'Word conversion reached its time limit. Split or simplify the document and attach a new version.',
                'A conversão Word atingiu seu prazo. Divida ou simplifique o documento e anexe uma nova versão.',
            ],
            word_conversion_failed: [
                'Word conversion failed without changing the original. Export a DOCX copy and attach it.',
                'A conversão Word falhou sem alterar o original. Exporte uma cópia DOCX e anexe-a.',
            ],
        };
        const message = messages[reason] ?? [
            'Word processing reached a format or resource limit. Export a smaller plain DOCX or text copy.',
            'O processamento Word atingiu um limite de formato ou recursos. Exporte uma cópia DOCX simples ou texto menor.',
        ];
        return t(message[0], message[1]);
    }
    return t(
        'Preparation is incomplete or failed. Check the results; replace the file with a readable or smaller version. Encryption, active content and processing limits can prevent preparation.',
        'A preparação está incompleta ou falhou. Confira os resultados; substitua o arquivo por uma versão legível ou menor. Criptografia, conteúdo ativo e limites de processamento podem impedir a preparação.',
    );
}

export type SpreadsheetReference = {
    sheet_index?: number;
    sheet?: string;
    row_start?: number;
    row_end?: number;
};

export function sourceReferenceLabel(
    coverage: SourceCoverage | undefined,
    page: number | undefined,
    t: UiText,
): string {
    if (coverage?.page_unit === 'spreadsheet_row_range') {
        const reference =
            coverage.spreadsheet_reference ??
            coverage.page_results?.find((row) => row.page === page);
        if (reference?.sheet && reference.row_start && reference.row_end)
            return t(
                'Sheet {sheet}, rows {start}–{end}',
                'Aba {sheet}, linhas {start}–{end}',
                {
                    sheet: reference.sheet,
                    start: reference.row_start,
                    end: reference.row_end,
                },
            );
        return t(
            'Spreadsheet range {segment}',
            'Intervalo da planilha {segment}',
            { segment: page ?? 0 },
        );
    }
    return `${['logical_text_segment', 'word_text_segment'].includes(coverage?.page_unit ?? '') ? t('text segment', 'segmento de texto') : t('page', 'página')} ${page ?? 0}`;
}
