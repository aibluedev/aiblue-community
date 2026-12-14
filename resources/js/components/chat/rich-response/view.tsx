import './rich-palette.css';
import { useRichText, useRichSemanticLabel } from './use-rich-text';
import { createElement, memo, useState, type ReactNode } from 'react';
import { richText } from '../../../lib/rich-response/projection';
import type { RichBlock } from '../../../lib/rich-response/parse';
import { mathExpression } from './math';
import Flow from './flow';
import {
    semanticKind,
    semanticStyles,
    pointSemantic,
    chartColor,
    categoricalPalette,
    type Semantic,
} from '../../../lib/rich-response/semantic';

type Item = Record<string, unknown>;
const items = (value: unknown) => value as Item[];
const text = (value: unknown): string =>
    typeof value === 'string' ||
    typeof value === 'number' ||
    typeof value === 'boolean'
        ? String(value)
        : '';
const labels = {
    en: {
        text: 'Text view',
        automatic: 'Automatic view',
        missing: 'Unavailable',
        data: 'Show data',
        source: 'Source reference IDs (unresolved)',
        expression: 'Exact mathematical source',
        neutral: 'Note',
        info: 'Information',
        success: 'Success',
        warning: 'Warning',
        danger: 'Danger',
        pending: 'Pending',
        current: 'Current',
        complete: 'Complete',
    },
    pt: {
        text: 'Ver como texto',
        automatic: 'Visualização automática',
        missing: 'Indisponível',
        data: 'Ver dados',
        source: 'Referências de origem (não resolvidas)',
        expression: 'Expressão matemática original',
        neutral: 'Nota',
        info: 'Informação',
        success: 'Sucesso',
        warning: 'Aviso',
        danger: 'Perigo',
        pending: 'Pendente',
        current: 'Atual',
        complete: 'Concluído',
    },
    es: {
        text: 'Ver como texto',
        automatic: 'Vista automática',
        missing: 'No disponible',
        data: 'Ver datos',
        source: 'Referencias de origen (sin resolver)',
        expression: 'Expresión matemática original',
        neutral: 'Nota',
        info: 'Información',
        success: 'Éxito',
        warning: 'Advertencia',
        danger: 'Peligro',
        pending: 'Pendiente',
        current: 'Actual',
        complete: 'Completado',
    },
};
type Labels = typeof labels.en;
const tones: Record<string, string> = {
    neutral: 'border-border bg-muted/30',
    info: 'border-primary/30 bg-primary/5',
    success: 'border-emerald-500/30 bg-emerald-500/5',
    warning: 'border-amber-500/30 bg-amber-500/5',
    danger: 'border-red-500/30 bg-red-500/5',
    pending: 'border-amber-500/30 bg-amber-500/5',
};
function SemanticMark({ kind, locale }: { kind: Semantic; locale: string }) {
    const style = semanticStyles[kind];
    const semanticText = useRichSemanticLabel(locale);
    return (
        <span
            data-rich-semantic={kind}
            className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-xs ${style.text} ${style.surface}`}
        >
            <span aria-hidden="true">{style.icon}</span>
            {semanticText(kind)}
        </span>
    );
}

function Progress({ item, locale }: { item: Item; locale: string }) {
    const progress = item.progress as
        | { value: number; max: number }
        | undefined;
    if (!progress) return null;
    const kind = semanticKind(item.semantic ?? item.tone) ?? 'neutral';
    const number = (value: number) =>
        new Intl.NumberFormat(locale, {
            maximumSignificantDigits: 16,
            notation: value > 0 && value < 0.000001 ? 'scientific' : 'standard',
        }).format(value);
    return (
        <div className="mt-3 space-y-1">
            <div
                role="progressbar"
                aria-label={text(item.label)}
                aria-valuemin={0}
                aria-valuemax={progress.max}
                aria-valuenow={progress.value}
                aria-valuetext={`${progress.value} / ${progress.max}`}
                className="h-2 overflow-hidden rounded-full bg-muted"
            >
                <span
                    className="block h-full rounded-full"
                    style={{
                        width: `${(progress.value / progress.max) * 100}%`,
                        backgroundColor: semanticStyles[kind].color,
                    }}
                />
            </div>
            <p className={`text-xs ${semanticStyles[kind].text}`}>
                {number(progress.value)} / {number(progress.max)}
            </p>
        </div>
    );
}

function DataTable({
    headers,
    rows,
    caption,
    missing,
    locale,
    semantics,
}: {
    headers: string[];
    rows: unknown[][];
    caption?: string;
    missing: string;
    locale: string;
    semantics?: unknown[][];
}) {
    const display = (cell: unknown) =>
        cell === null
            ? missing
            : typeof cell === 'number'
              ? new Intl.NumberFormat(locale, {
                    maximumSignificantDigits: 16,
                }).format(cell)
              : text(cell);
    return (
        <div className="max-w-full overflow-x-auto">
            <table className="w-full text-left text-sm">
                {caption && <caption className="text-left">{caption}</caption>}
                <thead>
                    <tr>
                        {headers.map((header, i) => (
                            <th key={i} scope="col">
                                {header}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, i) => (
                        <tr key={i}>
                            {row.map((cell, j) => {
                                const kind = semanticKind(semantics?.[i]?.[j]);
                                return (
                                    <td key={j}>
                                        {kind ? (
                                            <span
                                                className={`inline-flex flex-wrap items-center gap-2 ${semanticStyles[kind].text}`}
                                            >
                                                {display(cell)}
                                                <SemanticMark
                                                    kind={kind}
                                                    locale={locale}
                                                />
                                            </span>
                                        ) : (
                                            display(cell)
                                        )}
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Chart({
    block,
    copy,
    locale,
}: {
    block: RichBlock;
    copy: Labels;
    locale: string;
}) {
    const semanticText = useRichSemanticLabel(locale);
    const series = items(block.series);
    const names = block.labels as string[];
    const numbers = series
        .flatMap((entry) => entry.values as (number | null)[])
        .filter((value): value is number => value !== null);
    const low = Math.min(0, ...numbers);
    const high = Math.max(0, ...numbers);
    const span = high - low || 1;
    const compact = names.length * series.length <= 6;
    const svgWidth = compact ? 360 : Math.max(600, names.length * 64);
    const y = (value: number) => 200 - ((value - low) / span) * 150;
    const x = (index: number) =>
        45 + ((index + 0.5) / names.length) * (svgWidth - 100);
    const width = Math.min(40, (svgWidth - 100) / names.length / series.length);
    const color = (entry: Item, point: number, index: number) =>
        chartColor(
            entry,
            point,
            series.length === 1 && block.kind === 'bar' ? point : index,
        );
    const pointStatuses = names.map((_, index) => [
        null,
        ...series.map((entry) => pointSemantic(entry, index)),
    ]);
    const rows = names.map((label, i) => [
        label,
        ...series.map((entry) => (entry.values as (number | null)[])[i]),
    ]);
    return (
        <figure className="max-w-full min-w-0">
            <div
                className="max-w-full overflow-x-auto"
                tabIndex={compact ? undefined : 0}
                role={compact ? undefined : 'region'}
                aria-label={
                    compact
                        ? undefined
                        : `${text(block.y_label)}; ${text(block.x_label)}`
                }
            >
                <svg
                    viewBox={`0 0 ${svgWidth} 260`}
                    width={compact ? undefined : svgWidth}
                    className={
                        compact
                            ? 'h-auto w-full max-w-[480px]'
                            : 'h-auto max-w-none'
                    }
                    role="img"
                    aria-label={`${text(block.y_label)} (${text(block.unit)}); ${text(block.x_label)}`}
                >
                    <line
                        x1="40"
                        x2={svgWidth - 40}
                        y1={y(0)}
                        y2={y(0)}
                        stroke="currentColor"
                        strokeWidth="1"
                    />
                    <text
                        x="40"
                        y="20"
                        fontSize={compact ? 16 : 14}
                        fill="currentColor"
                    >{`${text(block.y_label)} (${text(block.unit)})`}</text>
                    <text x="40" y="233" fontSize="11" fill="currentColor">
                        {text(block.x_label)}
                    </text>
                    {series.map((entry, seriesIndex) => {
                        const values = entry.values as (number | null)[];
                        if (block.kind === 'bar')
                            return values.map((value, index) =>
                                value === null ? null : (
                                    <g key={`${seriesIndex}-${index}`}>
                                        <rect
                                            x={
                                                x(index) +
                                                (seriesIndex -
                                                    series.length / 2) *
                                                    width
                                            }
                                            y={Math.min(y(0), y(value))}
                                            width={width * 0.85}
                                            height={Math.abs(y(value) - y(0))}
                                            fill={color(
                                                entry,
                                                index,
                                                seriesIndex,
                                            )}
                                            opacity={0.8}
                                        >
                                            <title>{`${names[index]} · ${text(entry.label)}: ${value} ${text(block.unit)}${pointSemantic(entry, index) ? ` · ${semanticText(pointSemantic(entry, index)!)}` : ''}`}</title>
                                        </rect>
                                        <text
                                            x={
                                                x(index) +
                                                (seriesIndex -
                                                    series.length / 2) *
                                                    width +
                                                width * 0.425
                                            }
                                            y={
                                                value >= 0
                                                    ? y(value) - 8
                                                    : y(value) + 18
                                            }
                                            textAnchor="middle"
                                            fontSize={compact ? 16 : 14}
                                            fill="currentColor"
                                        >
                                            {new Intl.NumberFormat(locale, {
                                                maximumSignificantDigits: 16,
                                            }).format(value)}
                                        </text>
                                    </g>
                                ),
                            );
                        const segments: string[][] = [[]];
                        values.forEach((value, index) => {
                            if (value === null) segments.push([]);
                            else
                                segments
                                    .at(-1)!
                                    .push(`${x(index)},${y(value)}`);
                        });
                        return (
                            <g key={seriesIndex}>
                                {entry.point_semantics
                                    ? values.slice(1).map((value, offset) => {
                                          const index = offset + 1;
                                          return value === null ||
                                              values[index - 1] ===
                                                  null ? null : (
                                              <polyline
                                                  key={index}
                                                  points={`${x(index - 1)},${y(values[index - 1]!)} ${x(index)},${y(value)}`}
                                                  stroke={color(
                                                      entry,
                                                      index,
                                                      seriesIndex,
                                                  )}
                                                  strokeWidth="2"
                                                  fill="none"
                                              />
                                          );
                                      })
                                    : segments
                                          .filter((segment) => segment.length)
                                          .map((segment, index) => (
                                              <polyline
                                                  key={index}
                                                  points={segment.join(' ')}
                                                  stroke={
                                                      semanticKind(
                                                          entry.semantic,
                                                      )
                                                          ? semanticStyles[
                                                                semanticKind(
                                                                    entry.semantic,
                                                                )!
                                                            ].color
                                                          : categoricalPalette[
                                                                seriesIndex
                                                            ]
                                                  }
                                                  strokeWidth="2"
                                                  strokeDasharray={
                                                      seriesIndex === 1
                                                          ? '6 3'
                                                          : seriesIndex === 2
                                                            ? '2 3'
                                                            : undefined
                                                  }
                                                  fill="none"
                                              />
                                          ))}
                                {values.map((value, index) =>
                                    value === null ? null : (
                                        <circle
                                            key={index}
                                            cx={x(index)}
                                            cy={y(value)}
                                            r="3"
                                            fill={color(
                                                entry,
                                                index,
                                                seriesIndex,
                                            )}
                                        >
                                            <title>{`${names[index]} · ${text(entry.label)}: ${value} ${text(block.unit)}${pointSemantic(entry, index) ? ` · ${semanticText(pointSemantic(entry, index)!)}` : ''}`}</title>
                                        </circle>
                                    ),
                                )}
                            </g>
                        );
                    })}
                    <text
                        x={svgWidth - 40}
                        y="252"
                        textAnchor="end"
                        fontSize="11"
                        fill="currentColor"
                    >{`${low} … ${high}`}</text>
                </svg>
            </div>
            <figcaption>{text(block.caption)}</figcaption>
            <ul className="flex flex-wrap gap-3 text-xs">
                {series.length === 1 && block.kind === 'bar'
                    ? names.map((name, i) => (
                          <li
                              key={i}
                              className="inline-flex items-center gap-1"
                          >
                              <span
                                  aria-hidden="true"
                                  className="inline-block size-2 rounded-full"
                                  style={{
                                      backgroundColor: color(series[0], i, 0),
                                  }}
                              />
                              {name}
                              {pointSemantic(series[0], i) && (
                                  <SemanticMark
                                      kind={pointSemantic(series[0], i)!}
                                      locale={locale}
                                  />
                              )}
                          </li>
                      ))
                    : series.map((entry, i) => (
                          <li
                              key={i}
                              className="inline-flex items-center gap-1"
                          >
                              <span
                                  aria-hidden="true"
                                  className="inline-block size-2 rounded-full"
                                  style={{
                                      backgroundColor: semanticKind(
                                          entry.semantic,
                                      )
                                          ? semanticStyles[
                                                semanticKind(entry.semantic)!
                                            ].color
                                          : categoricalPalette[i],
                                  }}
                              />
                              {i + 1}. {text(entry.label)}
                              {semanticKind(entry.semantic) && (
                                  <SemanticMark
                                      kind={semanticKind(entry.semantic)!}
                                      locale={locale}
                                  />
                              )}
                          </li>
                      ))}
                {!(series.length === 1 && block.kind === 'bar') &&
                    [
                        ...new Set(
                            series.flatMap((entry) =>
                                (
                                    (entry.point_semantics as
                                        | unknown[]
                                        | undefined) ?? []
                                )
                                    .map(semanticKind)
                                    .filter(
                                        (kind): kind is Semantic =>
                                            kind !== undefined,
                                    ),
                            ),
                        ),
                    ].map((kind) => (
                        <li key={`point-${kind}`}>
                            <SemanticMark kind={kind} locale={locale} />
                        </li>
                    ))}
            </ul>
            <details>
                <summary className="min-h-11 cursor-pointer rounded-md px-2 py-3 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none">
                    {copy.data}
                </summary>
                <DataTable
                    headers={[
                        text(block.x_label),
                        ...series.map((entry) => text(entry.label)),
                    ]}
                    rows={rows}
                    semantics={pointStatuses}
                    missing={copy.missing}
                    locale={locale}
                />
            </details>
        </figure>
    );
}

/** Data-only components. No model-provided elements, commands, URLs, CSS or executable math. */
function NativeBlock({
    block,
    copy,
    locale,
    markdown,
}: {
    block: RichBlock;
    copy: Labels;
    locale: string;
    markdown: (value: string) => ReactNode;
}): ReactNode {
    switch (block.type) {
        case 'callout':
            return (
                <aside
                    className={`rounded-lg border p-4 ${tones[text(block.tone)]}`}
                >
                    <p
                        className={`mb-2 text-xs font-medium ${semanticStyles[semanticKind(block.tone) ?? 'neutral'].text}`}
                    >
                        {
                            copy[
                                block.tone as
                                    | 'neutral'
                                    | 'info'
                                    | 'success'
                                    | 'warning'
                                    | 'danger'
                                    | 'pending'
                            ]
                        }
                    </p>
                    {markdown(text(block.body))}
                </aside>
            );
        case 'cards':
            return (
                <div className="grid gap-3 sm:grid-cols-2">
                    {items(block.items).map((item, i) => (
                        <section
                            key={i}
                            className={`min-w-0 rounded-lg border p-4 ${semanticKind(item.semantic) ? semanticStyles[semanticKind(item.semantic)!].surface : (tones[text(item.tone)] ?? tones.neutral)}`}
                        >
                            <p className="text-sm text-muted-foreground">
                                {text(item.label)}
                            </p>
                            <p
                                className={`text-xl font-semibold break-words ${semanticKind(item.semantic ?? item.tone) ? semanticStyles[semanticKind(item.semantic ?? item.tone)!].text : ''}`}
                            >
                                {text(item.value)}
                            </p>
                            {semanticKind(item.semantic) && (
                                <SemanticMark
                                    kind={semanticKind(item.semantic)!}
                                    locale={locale}
                                />
                            )}
                            <Progress item={item} locale={locale} />
                            {item.description ? (
                                <p className="mt-2 text-sm">
                                    {text(item.description)}
                                </p>
                            ) : null}
                        </section>
                    ))}
                </div>
            );
        case 'columns':
            return (
                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {items(block.panels).map((item, i) => (
                        <section
                            key={i}
                            className="min-w-0 rounded-lg border p-4"
                        >
                            <h4 className="font-medium">{text(item.title)}</h4>
                            {markdown(text(item.body))}
                        </section>
                    ))}
                </div>
            );
        case 'table':
            return (
                <DataTable
                    headers={block.headers as string[]}
                    rows={block.rows as unknown[][]}
                    semantics={block.cell_semantics as unknown[][] | undefined}
                    caption={block.caption ? text(block.caption) : undefined}
                    missing={copy.missing}
                    locale={locale}
                />
            );
        case 'chart':
            return <Chart block={block} copy={copy} locale={locale} />;
        case 'diagram':
            return <Flow block={block} locale={locale} />;
        case 'sequence': {
            const names = new Map(
                items(block.participants).map((entry) => [
                    text(entry.id),
                    text(entry.label),
                ]),
            );
            return (
                <div>
                    <div className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                        {[...names].map(([id, label]) => (
                            <span key={id} className="rounded border p-2">
                                {label}
                            </span>
                        ))}
                    </div>
                    <ol className="mt-4 space-y-3">
                        {items(block.messages).map((message, i) => (
                            <li
                                key={i}
                                className={`rounded border p-3 ${message.kind === 'reply' ? 'border-dashed' : ''}`}
                            >
                                <p className="text-xs text-muted-foreground">
                                    {i + 1}. {names.get(text(message.from))} →{' '}
                                    {names.get(text(message.to))}
                                </p>
                                <p>{text(message.label)}</p>
                            </li>
                        ))}
                    </ol>
                </div>
            );
        }
        case 'timeline':
            return (
                <ol className="space-y-4 border-l pl-4">
                    {items(block.items).map((item, i) => (
                        <li key={i}>
                            <p className="font-medium">
                                {i + 1}. {text(item.label)}
                            </p>
                            {item.when ? (
                                <p className="text-xs text-muted-foreground">
                                    {text(item.when)}
                                </p>
                            ) : null}
                            {item.status ? (
                                <p className="text-xs">
                                    {
                                        copy[
                                            item.status as
                                                | 'pending'
                                                | 'current'
                                                | 'complete'
                                        ]
                                    }
                                </p>
                            ) : null}
                            <p>{text(item.body)}</p>
                        </li>
                    ))}
                </ol>
            );
        case 'math': {
            const math = mathExpression(text(block.expression));
            return (
                <div>
                    {math ? (
                        createElement(
                            'math',
                            {
                                display: block.display ? 'block' : 'inline',
                                'aria-label': text(block.expression),
                            },
                            math,
                        )
                    ) : (
                        <pre className="break-words whitespace-pre-wrap">
                            {text(block.expression)}
                        </pre>
                    )}
                    <details>
                        <summary className="min-h-11 cursor-pointer rounded-md px-2 py-3 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none">
                            {copy.expression}
                        </summary>
                        <pre className="break-words whitespace-pre-wrap">
                            {text(block.expression)}
                        </pre>
                    </details>
                </div>
            );
        }
    }
}

function RichBlockView({
    block,
    locale = 'en',
    markdown,
}: {
    block: RichBlock;
    locale?: string;
    markdown: (value: string) => ReactNode;
}) {
    const [plain, setPlain] = useState(false);
    const t = useRichText(locale);
    const copy = Object.fromEntries(
        (Object.keys(labels.en) as (keyof Labels)[]).map((key) => [
            key,
            t(labels.en[key], labels.pt[key], labels.es[key]),
        ]),
    ) as Labels;
    return (
        <section className="my-4 min-w-0" data-rich-kind={block.type}>
            <div className="mb-2 flex items-start justify-between gap-3">
                {block.title ? (
                    <h3 className="text-base font-semibold">
                        {text(block.title)}
                    </h3>
                ) : (
                    <span />
                )}
                <button
                    type="button"
                    className="min-h-11 min-w-11 shrink-0 rounded-md px-2 text-xs text-muted-foreground underline underline-offset-4 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                    onClick={() => setPlain(!plain)}
                    aria-pressed={plain}
                >
                    {plain ? copy.automatic : copy.text}
                </button>
            </div>
            {plain ? (
                <pre className="font-sans text-sm break-words whitespace-pre-wrap">
                    {richText(block, copy.missing)}
                </pre>
            ) : (
                <NativeBlock
                    block={block}
                    copy={copy}
                    locale={locale}
                    markdown={markdown}
                />
            )}
            {block.source_refs && !plain ? (
                <p className="mt-2 text-xs text-muted-foreground">
                    {copy.source}: {(block.source_refs as string[]).join(', ')}
                </p>
            ) : null}
        </section>
    );
}

export default memo(RichBlockView);
