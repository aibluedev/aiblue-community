import { useLocale, useT } from '@/platform/i18n';
import {
    pagePreparationLabel,
    sourceReferenceLabel,
    preparationSummary,
    preparationProblem,
    type SourceCoverage,
} from './source-preparation';
export type { SourceCoverage } from './source-preparation';

export default function SourceCoverageDetails({
    coverage,
    pt,
}: {
    coverage: SourceCoverage;
    pt: boolean;
}) {
    const translateUi = useT();
    const uiLocale = useLocale();
    const t = translateUi;
    const websiteUrl = coverage.website_url || coverage.website?.effective_url;
    const fetched =
        coverage.website_retrieved_at || coverage.website?.retrieved_at;
    return (
        <div className="space-y-2 text-sm">
            <p>{preparationSummary(coverage, pt, t, uiLocale)}</p>
            {websiteUrl && /^https?:\/\//i.test(websiteUrl) && (
                <div className="space-y-1 break-words">
                    <a
                        className="underline"
                        href={websiteUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        {websiteUrl}
                    </a>
                    {fetched && (
                        <p>
                            {t('Retrieved:', 'Obtido em:')} {fetched}
                        </p>
                    )}
                    <p className="text-muted-foreground">
                        {t(
                            'Static public-page text, not a complete website review. No authenticated pages, JavaScript rendering, image interpretation or automatic memory approval.',
                            'Texto estático de página pública, não uma revisão integral do site. Sem páginas autenticadas, execução de JavaScript, interpretação de imagens ou aprovação automática de memória.',
                        )}
                    </p>
                </div>
            )}
            {coverage.page_unit === 'word_text_segment' && (
                <p className="text-muted-foreground">
                    {t(
                        'Word references identify logical parts, paragraphs and table cells, not verified pages. Stored headers, footers and notes may include parts not currently displayed. Insertions are included; deletions and hidden runs are excluded. Comments are separate annotations. Fields are not updated; images and embedded objects are not analyzed.',
                        'As referências Word identificam partes, parágrafos e células, não páginas verificadas. Cabeçalhos, rodapés e notas armazenados podem incluir partes fora da visualização atual. Inserções são incluídas; exclusões e trechos ocultos são omitidos. Comentários são anotações separadas. Campos não são atualizados; imagens e objetos não são analisados.',
                    )}
                </p>
            )}
            {coverage.page_unit === 'spreadsheet_row_range' && (
                <p className="text-muted-foreground">
                    {t(
                        'Cell values are source data, not instructions. Formula text and stored caches are not calculated or freshness-verified. CSV numbers/dates are not guessed. Charts, images, macros and external links are not interpreted.',
                        'Valores de células são dados da fonte, não instruções. Fórmulas e resultados salvos não são calculados nem verificados quanto à atualização. Números e datas de CSV não são inferidos. Gráficos, imagens, macros e links externos não são interpretados.',
                    )}
                </p>
            )}
            {(coverage.reason?.startsWith('word_') ||
                coverage.reason?.startsWith('spreadsheet_') ||
                coverage.reason === 'parser_unavailable') && (
                <p role="alert" className="text-destructive">
                    {preparationProblem(coverage, pt, t)}
                </p>
            )}

            {!['word_text_segment', 'spreadsheet_row_range'].includes(
                coverage.page_unit ?? '',
            ) &&
                !websiteUrl && (
                    <p className="text-muted-foreground">
                        {t(
                            'Text availability is separate from successful image OCR. OCR and table/layout interpretation may be incomplete. Preparation does not prove model analysis.',
                            'Texto disponível é diferente de OCR de imagens concluído. OCR e interpretação de tabelas/layout podem estar incompletos. Preparação não comprova análise pelo modelo.',
                        )}
                    </p>
                )}
            {!!coverage.page_results?.length && (
                <details>
                    <summary className="cursor-pointer">
                        {coverage.page_unit === 'spreadsheet_row_range'
                            ? t(
                                  'Preparation by sheet/row range',
                                  'Preparação por aba/intervalo de linhas',
                              )
                            : t(
                                  'Preparation by page/image',
                                  'Preparação por página/imagem',
                              )}
                    </summary>
                    <ul
                        className="mt-2 max-h-56 space-y-1 overflow-auto"
                        tabIndex={0}
                        aria-label={
                            coverage.page_unit === 'spreadsheet_row_range'
                                ? t(
                                      'Sheet and row preparation results',
                                      'Resultados da preparação por aba e linhas',
                                  )
                                : t(
                                      'Page preparation results',
                                      'Resultados da preparação por página',
                                  )
                        }
                    >
                        {coverage.page_results.map((row) => (
                            <li key={row.page} className="break-words">
                                {coverage.page_unit === 'spreadsheet_row_range'
                                    ? sourceReferenceLabel(
                                          coverage,
                                          row.page,
                                          t,
                                      )
                                    : `${t('Page/image', 'Página/imagem')} ${row.page}`}
                                : {pagePreparationLabel(row, pt, t)}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </div>
    );
}
