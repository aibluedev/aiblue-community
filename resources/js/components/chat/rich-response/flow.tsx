import { useRichSemanticLabel } from './use-rich-text';
import type { RichBlock } from '../../../lib/rich-response/parse';
import {
    semanticKind,
    semanticStyles,
    type Semantic,
} from '../../../lib/rich-response/semantic';

/** Deterministic topological layout of the already validated small DAG, never model SVG. */
export default function Flow({
    block,
    locale = 'en',
}: {
    block: RichBlock;
    locale?: string;
}) {
    const semanticText = useRichSemanticLabel(locale);
    const nodes = block.nodes as {
        id: string;
        label: string;
        kind: string;
        semantic?: Semantic;
    }[];
    const edges = block.edges as { from: string; to: string; label?: string }[];
    const rank = new Map(nodes.map((node) => [node.id, 0]));
    // At most 16 passes, each edge relaxes toward a deeper topological row.
    for (let pass = 0; pass < nodes.length; pass++)
        for (const edge of edges)
            rank.set(
                edge.to,
                Math.max(rank.get(edge.to)!, rank.get(edge.from)! + 1),
            );
    const levels = Array.from(
        { length: Math.max(...rank.values()) + 1 },
        (_, index) => nodes.filter((node) => rank.get(node.id) === index),
    );
    const width = Math.max(600, ...levels.map((level) => level.length * 240));
    const height = levels.length * 190;
    const position = new Map(
        levels.flatMap((level, row) =>
            level.map(
                (node, column) =>
                    [
                        node.id,
                        {
                            x: ((column + 0.5) / level.length) * width,
                            y: row * 190 + 70,
                        },
                    ] as const,
            ),
        ),
    );
    const caption = nodes
        .map(
            (node) =>
                `${node.id}: ${node.label}${semanticKind(node.semantic) ? ` [${semanticText(node.semantic!)}]` : ''}`,
        )
        .join('; ');
    return (
        <div>
            <div className="max-w-full overflow-x-auto">
                <svg
                    width={width}
                    height={height}
                    viewBox={`0 0 ${width} ${height}`}
                    role="img"
                    aria-label={caption}
                    className="text-foreground"
                >
                    {edges.map((edge, index) => {
                        const from = position.get(edge.from)!;
                        const to = position.get(edge.to)!;
                        const path = `M${from.x},${from.y + 55} V${from.y + 100} H${to.x} V${to.y - 60}`;
                        return (
                            <g key={index}>
                                <path
                                    d={path}
                                    fill="none"
                                    stroke="currentColor"
                                    strokeWidth="1.5"
                                />
                                <path
                                    d={`M${to.x - 4},${to.y - 66} L${to.x},${to.y - 60} L${to.x + 4},${to.y - 66}`}
                                    fill="none"
                                    stroke="currentColor"
                                />
                                <title>{`${edge.from} → ${edge.to}${edge.label ? `: ${edge.label}` : ''}`}</title>
                            </g>
                        );
                    })}
                    {nodes.map((node) => {
                        const point = position.get(node.id)!;
                        const lines = node.label.match(/.{1,24}/gu) ?? [];
                        return (
                            <g
                                key={node.id}
                                data-rich-semantic={semanticKind(node.semantic)}
                            >
                                {semanticKind(node.semantic) && (
                                    <title>{`${node.label} · ${semanticText(node.semantic!)}`}</title>
                                )}
                                {node.kind === 'decision' ? (
                                    <polygon
                                        points={`${point.x},${point.y - 56} ${point.x + 108},${point.y} ${point.x},${point.y + 56} ${point.x - 108},${point.y}`}
                                        fill="var(--background, white)"
                                        stroke={
                                            semanticKind(node.semantic)
                                                ? semanticStyles[node.semantic!]
                                                      .color
                                                : 'currentColor'
                                        }
                                        strokeWidth={
                                            semanticKind(node.semantic)
                                                ? 2.5
                                                : 1
                                        }
                                    />
                                ) : (
                                    <rect
                                        x={point.x - 108}
                                        y={point.y - 55}
                                        width="216"
                                        height="110"
                                        rx={
                                            node.kind === 'start' ||
                                            node.kind === 'end'
                                                ? 40
                                                : 8
                                        }
                                        fill="var(--background, white)"
                                        stroke={
                                            semanticKind(node.semantic)
                                                ? semanticStyles[node.semantic!]
                                                      .color
                                                : 'currentColor'
                                        }
                                        strokeWidth={
                                            semanticKind(node.semantic)
                                                ? 2.5
                                                : 1
                                        }
                                    />
                                )}
                                <text
                                    x={point.x}
                                    y={point.y - ((lines.length - 1) * 15) / 2}
                                    textAnchor="middle"
                                    fontSize="12"
                                    fill="currentColor"
                                >
                                    {lines.map((line, index) => (
                                        <tspan
                                            key={index}
                                            x={point.x}
                                            dy={index === 0 ? 0 : 15}
                                        >
                                            {line}
                                        </tspan>
                                    ))}
                                </text>
                                {semanticKind(node.semantic) && (
                                    <text
                                        x={point.x}
                                        y={point.y + 48}
                                        textAnchor="middle"
                                        fontSize="10"
                                        fill="currentColor"
                                        className={
                                            semanticStyles[node.semantic!].text
                                        }
                                    >
                                        {semanticText(node.semantic!)}
                                    </text>
                                )}
                            </g>
                        );
                    })}
                </svg>
            </div>
            {nodes.some((node) => semanticKind(node.semantic)) && (
                <ul className="mt-3 space-y-1 text-sm">
                    {nodes.map((node) => (
                        <li key={node.id}>
                            {node.label}
                            {semanticKind(node.semantic) && (
                                <span
                                    className={`ml-2 ${semanticStyles[node.semantic!].text}`}
                                >
                                    {semanticText(node.semantic!)}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <ul className="mt-3 space-y-1 text-sm">
                {edges.map((edge, index) => (
                    <li key={index}>
                        {edge.from} → {edge.to}
                        {edge.label ? ` — ${edge.label}` : ''}
                    </li>
                ))}
            </ul>
        </div>
    );
}
