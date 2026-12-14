import { sourceText, type UiText } from './source-preparation';
export type SourceLimits = Record<string, number>;

export function sourceFileLimit(name: string, limits: SourceLimits): number {
    if (/\.(jpg|jpeg|png|webp)$/i.test(name)) return 5242880;
    if (/\.(doc|docx)$/i.test(name)) return limits.word_bytes;
    return /\.pdf$/i.test(name) ? limits.pdf_bytes : limits.text_bytes;
}

export function sourceLimitsText(
    limits: SourceLimits,
    pt: boolean,
    t: UiText = sourceText(pt),
    locale = pt ? 'pt-BR' : 'en-US',
): string {
    const n = (value: number) => value.toLocaleString(locale);
    const summary = t(
        'PDF: {pdf} MiB, {pages} pages. TXT/MD: {text} MiB. DOC/DOCX: {word} MiB; structural references, no verified page mapping. JPEG/PNG/WebP: 5 MiB, 12 MP. Up to {characters} extracted Unicode characters per source. OCR has bounded time and resources and may not complete all pages. Model context also limits what can be sent. Preparation does not prove complete model analysis.',
        'PDF: {pdf} MiB, {pages} páginas. TXT/MD: {text} MiB. DOC/DOCX: {word} MiB; referências estruturais, sem paginação verificada. JPEG/PNG/WebP: 5 MiB, 12 MP. Até {characters} caracteres Unicode extraídos por fonte. OCR tem prazo e recursos limitados e pode não concluir todas as páginas. O contexto do modelo também limita o envio. Preparação não comprova análise completa pelo modelo.',
        {
            pdf: n(limits.pdf_bytes / 1048576),
            pages: n(limits.pdf_pages),
            text: n(limits.text_bytes / 1048576),
            word: n(limits.word_bytes / 1048576),
            characters: n(limits.extracted_characters),
        },
    );
    return (
        summary +
        (limits.analysis_text_bytes
            ? t(
                  ' Single-pass analysis: up to {size} MiB of extracted text on this installation, also subject to model context.',
                  ' Análise única: até {size} MiB de texto extraído nesta instalação, sujeito também ao contexto do modelo.',
                  { size: n(limits.analysis_text_bytes / 1048576) },
              )
            : '')
    );
}
