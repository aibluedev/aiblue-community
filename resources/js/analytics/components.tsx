import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useId, type CSSProperties, type ReactNode } from 'react';
import { Card } from '@/components/ui/card';
import type { BreakdownRow, Coverage, Provenance, Series } from './contracts';

export function AnalyticsFilter({
    label,
    value,
    options,
    onChange,
    disabled,
}: {
    label: string;
    value: string;
    options: { value: string; label: string }[];
    onChange: (value: string) => void;
    disabled?: boolean;
}) {
    return (
        <label className="analytics-control">
            <span>{label}</span>
            <select
                value={value}
                disabled={disabled}
                onChange={(event) => onChange(event.target.value)}
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        </label>
    );
}

export function AnalyticsKpi({
    label,
    value,
    caption,
    selected,
    onSelect,
}: {
    label: string;
    value: string;
    caption: string;
    selected?: boolean;
    onSelect?: () => void;
}) {
    const contents = (
        <>
            <span className="analytics-kpi-label">{label}</span>
            <span className="analytics-kpi-value">{value}</span>
            <span className="analytics-kpi-caption">{caption}</span>
        </>
    );

    return onSelect ? (
        <button
            className="analytics-kpi"
            type="button"
            aria-pressed={selected}
            onClick={onSelect}
        >
            {contents}
        </button>
    ) : (
        <div className="analytics-kpi">{contents}</div>
    );
}

export function AnalyticsPanel({
    title,
    description,
    action,
    children,
    footer,
}: {
    title: string;
    description?: string;
    action?: ReactNode;
    children: ReactNode;
    footer?: ReactNode;
}) {
    const id = useId();

    return (
        <Card className="analytics-panel" role="region" aria-labelledby={id}>
            <div className="analytics-panel-heading">
                <div>
                    <h2 id={id}>{title}</h2>
                    {description && <p>{description}</p>}
                </div>
                {action}
            </div>
            <div className="analytics-panel-body">{children}</div>
            {footer && (
                <footer className="analytics-panel-footer">{footer}</footer>
            )}
        </Card>
    );
}

export function MetricSource({
    metric,
    labels,
    formatDate,
}: {
    metric: Provenance;
    labels: Record<Coverage, string>;
    formatDate: (date: string) => string;
}) {
    return (
        <div className="analytics-source">
            <span data-coverage={metric.coverage}>
                {labels[metric.coverage]}
            </span>
            <span>{metric.source}</span>
            <time dateTime={metric.asOf}>{formatDate(metric.asOf)}</time>
            {metric.note && <p>{metric.note}</p>}
        </div>
    );
}

export function AnalyticsBars({
    rows,
    denominator,
    formatNumber,
    empty,
}: {
    rows: BreakdownRow[];
    denominator: number;
    formatNumber: (value: number) => string;
    empty: string;
}) {
    if (!rows.length) return <p className="analytics-empty">{empty}</p>;

    return (
        <ul className="analytics-bars">
            {rows.map((row) => (
                <li key={row.id}>
                    <div className="analytics-bar-label">
                        <span>{row.label}</span>
                        <strong>{formatNumber(row.value)}</strong>
                    </div>
                    <div className="analytics-bar" aria-hidden="true">
                        <div
                            data-series={row.color}
                            style={{
                                width:
                                    denominator > 0
                                        ? Math.min(
                                              100,
                                              (row.value / denominator) * 100,
                                          ) + '%'
                                        : '0%',
                            }}
                        />
                    </div>
                    {row.description && <small>{row.description}</small>}
                </li>
            ))}
        </ul>
    );
}

export function AnalyticsTable<Row>({
    columns,
    rows,
    getKey,
    label,
    empty,
}: {
    columns: { id: string; label: string; cell: (row: Row) => ReactNode }[];
    rows: Row[];
    getKey: (row: Row) => string;
    label: string;
    empty: string;
}) {
    if (!rows.length) return <p className="analytics-empty">{empty}</p>;

    return (
        <div
            className="analytics-table-scroll"
            tabIndex={0}
            role="region"
            aria-label={label}
        >
            <table className="analytics-table">
                <thead>
                    <tr>
                        {columns.map((column) => (
                            <th key={column.id} scope="col">
                                {column.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={getKey(row)}>
                            {columns.map((column) => (
                                <td key={column.id}>{column.cell(row)}</td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function AnalyticsPagination({
    page,
    previous,
    next,
    label,
    onPrevious,
    onNext,
}: {
    page: number;
    previous: string;
    next: string;
    label: string;
    onPrevious?: () => void;
    onNext?: () => void;
}) {
    if (!onPrevious && !onNext) return null;

    return (
        <nav className="analytics-pager" aria-label={label}>
            <button
                type="button"
                aria-label={previous}
                disabled={!onPrevious}
                onClick={onPrevious}
            >
                <ChevronLeft size={15} />
            </button>
            <span aria-current="page">{page}</span>
            <button
                type="button"
                aria-label={next}
                disabled={!onNext}
                onClick={onNext}
            >
                <ChevronRight size={15} />
            </button>
        </nav>
    );
}

export function seriesStyle(series: Series): CSSProperties {
    return { color: 'var(--analytics-series-' + series.color + ')' };
}
