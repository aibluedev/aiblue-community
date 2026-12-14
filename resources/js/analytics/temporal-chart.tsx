import { useId } from 'react';
import type { Series } from './contracts';
import { AnalyticsTable, seriesStyle } from './components';

const width = 1000;
const height = 220;

export function TemporalChart({
    dates,
    series,
    formatNumber,
    formatDate,
    dateLabel,
    label,
    showData,
    empty,
}: {
    dates: string[];
    series: Series[];
    formatNumber: (number: number) => string;
    formatDate: (date: string) => string;
    dateLabel: string;
    label: string;
    showData: string;
    empty: string;
}) {
    const id = useId();
    const peak = Math.max(
        1,
        ...series.flatMap((line) => line.values.map((value) => value ?? 0)),
    );
    const step = Math.max(1, Math.ceil(peak / 4));
    const ticks = Array.from({ length: 5 }, (_, index) => (4 - index) * step);
    const marks = [
        ...new Set([0, Math.round((dates.length - 1) / 2), dates.length - 1]),
    ];

    if (dates.length === 0 || series.length === 0) {
        return <p className="analytics-empty analytics-chart-empty">{empty}</p>;
    }

    const x = (index: number) =>
        dates.length === 1 ? width / 2 : (index * width) / (dates.length - 1);
    const y = (value: number) => height - (value * height) / (step * 4);

    return (
        <>
            <ul className="analytics-legend" aria-label={label}>
                {series.map((line, index) => (
                    <li key={line.id}>
                        <span
                            aria-hidden="true"
                            data-pattern={index}
                            style={seriesStyle(line)}
                        />
                        {line.label}
                    </li>
                ))}
            </ul>
            <figure className="analytics-figure">
                <div className="analytics-axis" aria-hidden="true">
                    {ticks.map((tick) => (
                        <span key={tick}>{formatNumber(tick)}</span>
                    ))}
                </div>
                <div className="analytics-plot">
                    <svg
                        role="img"
                        aria-labelledby={id}
                        viewBox={`0 0 ${width} ${height}`}
                        preserveAspectRatio="none"
                    >
                        <title id={id}>{label}</title>
                        {ticks.map((tick) => (
                            <line
                                key={tick}
                                x1="0"
                                x2={width}
                                y1={y(tick)}
                                y2={y(tick)}
                                className="analytics-grid-line"
                                vectorEffect="non-scaling-stroke"
                            />
                        ))}
                        {series.map((line, index) => {
                            const path = line.values
                                .map((value, point) => {
                                    if (value === null) return '';
                                    const command =
                                        point === 0 ||
                                        line.values[point - 1] === null
                                            ? 'M'
                                            : 'L';
                                    return command + x(point) + ' ' + y(value);
                                })
                                .join(' ');
                            return (
                                <g key={line.id} style={seriesStyle(line)}>
                                    <path
                                        d={path}
                                        fill="none"
                                        stroke="currentColor"
                                        strokeWidth={index === 0 ? 2.5 : 1.75}
                                        strokeDasharray={
                                            [
                                                '',
                                                '7 4',
                                                '3 4',
                                                '10 3 2 3',
                                                '2 3',
                                            ][index % 5]
                                        }
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        vectorEffect="non-scaling-stroke"
                                    />
                                    {line.values.map(
                                        (value, point) =>
                                            value !== null &&
                                            line.values[point - 1] == null &&
                                            line.values[point + 1] == null && (
                                                <circle
                                                    key={point}
                                                    cx={x(point)}
                                                    cy={y(value)}
                                                    r="4"
                                                    fill="currentColor"
                                                />
                                            ),
                                    )}
                                </g>
                            );
                        })}
                    </svg>
                    <div className="analytics-axis-dates" aria-hidden="true">
                        {marks.map((index) => (
                            <span key={index}>{formatDate(dates[index])}</span>
                        ))}
                    </div>
                </div>
            </figure>
            <details className="analytics-chart-data">
                <summary>{showData}</summary>
                <AnalyticsTable
                    label={showData}
                    empty={empty}
                    rows={dates.map((date, index) => ({ date, index }))}
                    getKey={(row) => row.date}
                    columns={[
                        {
                            id: 'date',
                            label: dateLabel,
                            cell: (row) => formatDate(row.date),
                        },
                        ...series.map((line) => ({
                            id: line.id,
                            label: line.label,
                            cell: (row: { index: number }) => {
                                const value = line.values[row.index];
                                return value == null
                                    ? '—'
                                    : formatNumber(value);
                            },
                        })),
                    ]}
                />
            </details>
        </>
    );
}
