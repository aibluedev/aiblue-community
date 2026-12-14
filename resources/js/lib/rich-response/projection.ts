import type { RichBlock } from './parse';
import type { Semantic } from './semantic';

type Item = Record<string, unknown>;
const items = (value: unknown) => value as Item[];
const displayScalar = (value: unknown): string => {
    if (typeof value === 'string') return value;
    if (
        typeof value === 'number' ||
        typeof value === 'boolean' ||
        value == null
    )
        return String(value);
    return '';
};
const scalar = (value: unknown, missing: string) =>
    value === null ? missing : displayScalar(value);

const recognizedSemantic = (value: unknown): Semantic | undefined =>
    typeof value === 'string' &&
    ['success', 'danger', 'warning', 'pending', 'info', 'neutral'].includes(
        value,
    )
        ? (value as Semantic)
        : undefined;
export function pointSemantic(
    series: Record<string, unknown>,
    index: number,
): Semantic | undefined {
    return recognizedSemantic(
        (series.point_semantics as unknown[] | undefined)?.[index] ??
            series.semantic,
    );
}
function semanticValue(
    value: unknown,
    status: unknown,
    missing: string,
): string | number | null {
    const kind = recognizedSemantic(status);
    if (!kind)
        return value === null || typeof value === 'number'
            ? value
            : displayScalar(value);
    return `${value === null ? missing : typeof value === 'number' ? JSON.stringify(value) : displayScalar(value)} [${kind}]`;
}
function progressText(item: Record<string, unknown>): string {
    const progress = item.progress as
        | { value: number; max: number }
        | undefined;
    return progress
        ? ` · ${JSON.stringify(progress.value)} / ${JSON.stringify(progress.max)}`
        : '';
}

/** Literal, deterministic alternative. Never resolve links or invoke models from presentation. */
export function richText(block: RichBlock, missing = 'Unavailable'): string {
    const lines = block.title ? [displayScalar(block.title), ''] : [];
    const append = (value: unknown) => {
        lines.push(displayScalar(value));
    };
    switch (block.type) {
        case 'callout':
            if (block.tone === 'danger' || block.tone === 'pending')
                append(`[${block.tone}]`);
            append(block.body);
            break;
        case 'cards':
            items(block.items).forEach((item) =>
                append(
                    `${displayScalar(item.label)}: ${scalar(semanticValue(item.value, item.semantic, missing), missing)}${progressText(item)}${item.description ? ` — ${displayScalar(item.description)}` : ''}`,
                ),
            );
            break;
        case 'columns':
            items(block.panels).forEach((item) => {
                append(item.title);
                append(item.body);
            });
            break;
        case 'table':
            if (block.caption) append(block.caption);
            append((block.headers as string[]).join(' | '));
            (block.rows as unknown[][]).forEach((row, i) =>
                append(
                    row
                        .map((cell, j) =>
                            scalar(
                                semanticValue(
                                    cell,
                                    (
                                        block.cell_semantics as
                                            | unknown[][]
                                            | undefined
                                    )?.[i]?.[j],
                                    missing,
                                ),
                                missing,
                            ),
                        )
                        .join(' | '),
                ),
            );
            break;
        case 'chart': {
            append(
                `${displayScalar(block.x_label)}; ${displayScalar(block.y_label)} (${displayScalar(block.unit)})`,
            );
            if (block.caption) append(block.caption);
            const series = items(block.series);
            append(
                [block.x_label, ...series.map((item) => item.label)].join(
                    ' | ',
                ),
            );
            (block.labels as string[]).forEach((label, index) =>
                append(
                    [
                        label,
                        ...series.map((item) =>
                            scalar(
                                semanticValue(
                                    (item.values as unknown[])[index],
                                    pointSemantic(item, index),
                                    missing,
                                ),
                                missing,
                            ),
                        ),
                    ].join(' | '),
                ),
            );
            break;
        }
        case 'diagram':
            items(block.nodes).forEach((node) =>
                append(
                    `${displayScalar(node.id)}: ${scalar(semanticValue(node.label, node.semantic, missing), missing)}`,
                ),
            );
            items(block.edges).forEach((edge) =>
                append(
                    `${displayScalar(edge.from)} → ${displayScalar(edge.to)}${edge.label ? ` — ${displayScalar(edge.label)}` : ''}`,
                ),
            );
            break;
        case 'sequence':
            items(block.participants).forEach((node) =>
                append(
                    `${displayScalar(node.id)}: ${displayScalar(node.label)}`,
                ),
            );
            items(block.messages).forEach((item, index) =>
                append(
                    `${index + 1}. ${displayScalar(item.from)} → ${displayScalar(item.to)}: ${displayScalar(item.label)} (${displayScalar(item.kind)})`,
                ),
            );
            break;
        case 'timeline':
            items(block.items).forEach((item, index) =>
                append(
                    `${index + 1}. ${displayScalar(item.label)}${item.when ? ` — ${displayScalar(item.when)}` : ''}${item.status ? ` [${displayScalar(item.status)}]` : ''}: ${displayScalar(item.body)}`,
                ),
            );
            break;
        case 'math':
            append(block.expression);
            break;
    }
    if (block.source_refs) append((block.source_refs as string[]).join(', '));
    return lines.join('\n');
}

const punctuation = `!"#$%&'()*+,-./:;<=>?@[\\]^_\u0060{|}~`;
const markdownLiteral = (value: unknown, missing: string): string => {
    if (value === null) return missing;
    if (typeof value === 'number') return JSON.stringify(value);
    const normalized = displayScalar(value).replace(/\r\n|\r|\n/g, ' ');
    return Array.from(normalized)
        .map((char) => (punctuation.includes(char) ? `\\${char}` : char))
        .join('');
};

/** Authorized channels use this literal-safe Markdown projection, never model HTML or generated links. */
export function richMarkdown(
    block: RichBlock,
    missing = 'Unavailable',
    references = 'Unresolved source references',
): string {
    const literal = (value: unknown) => markdownLiteral(value, missing);
    const table = (headers: unknown[], rows: unknown[][]) =>
        [
            `| ${headers.map(literal).join(' | ')} |`,
            `| ${headers.map(() => '---').join(' | ')} |`,
            ...rows.map((row) => `| ${row.map(literal).join(' | ')} |`),
        ].join('\n');
    const parts: string[] = block.title ? [`### ${literal(block.title)}`] : [];
    switch (block.type) {
        case 'callout':
            if (block.tone === 'danger' || block.tone === 'pending')
                parts.push(literal(`[${block.tone}]`));
            parts.push(displayScalar(block.body));
            break;
        case 'cards':
            parts.push(
                items(block.items)
                    .map(
                        (item) =>
                            `- ${literal(item.label)}: ${literal(semanticValue(item.value, item.semantic, missing))}${literal(progressText(item))}${item.description ? ` — ${literal(item.description)}` : ''}`,
                    )
                    .join('\n'),
            );
            break;
        case 'columns':
            items(block.panels).forEach((item) =>
                parts.push(
                    `#### ${literal(item.title)}\n\n${displayScalar(item.body)}`,
                ),
            );
            break;
        case 'table':
            if (block.caption) parts.push(literal(block.caption));
            parts.push(
                table(
                    block.headers as string[],
                    (block.rows as unknown[][]).map((row, i) =>
                        row.map((cell, j) =>
                            semanticValue(
                                cell,
                                (
                                    block.cell_semantics as
                                        | unknown[][]
                                        | undefined
                                )?.[i]?.[j],
                                missing,
                            ),
                        ),
                    ),
                ),
            );
            break;
        case 'chart': {
            parts.push(
                `${literal(block.x_label)}; ${literal(block.y_label)} (${literal(block.unit)})`,
            );
            if (block.caption) parts.push(literal(block.caption));
            const series = items(block.series);
            parts.push(
                table(
                    [block.x_label, ...series.map((item) => item.label)],
                    (block.labels as string[]).map((label, index) => [
                        label,
                        ...series.map((item) =>
                            semanticValue(
                                (item.values as unknown[])[index],
                                pointSemantic(item, index),
                                missing,
                            ),
                        ),
                    ]),
                ),
            );
            break;
        }
        case 'diagram':
            parts.push(
                `Nodes:\n${items(block.nodes)
                    .map(
                        (node) =>
                            `- ${literal(node.id)}: ${literal(semanticValue(node.label, node.semantic, missing))}`,
                    )
                    .join('\n')}`,
            );
            parts.push(
                `Edges:\n${items(block.edges)
                    .map(
                        (edge) =>
                            `- ${literal(edge.from)} → ${literal(edge.to)}${edge.label ? ` — ${literal(edge.label)}` : ''}`,
                    )
                    .join('\n')}`,
            );
            break;
        case 'sequence':
            parts.push(
                `Participants:\n${items(block.participants)
                    .map(
                        (item) =>
                            `- ${literal(item.id)}: ${literal(item.label)}`,
                    )
                    .join('\n')}`,
            );
            parts.push(
                items(block.messages)
                    .map(
                        (item, index) =>
                            `${index + 1}. ${literal(item.from)} → ${literal(item.to)}: ${literal(item.label)}${item.kind === 'reply' ? ' (reply)' : ''}`,
                    )
                    .join('\n'),
            );
            break;
        case 'timeline':
            parts.push(
                items(block.items)
                    .map(
                        (item, index) =>
                            `${index + 1}. ${literal(item.label)}${item.when ? ` — ${literal(item.when)}` : ''}${item.status ? ` [${literal(item.status)}]` : ''}: ${literal(item.body)}`,
                    )
                    .join('\n'),
            );
            break;
        case 'math': {
            const runs = [
                ...displayScalar(block.expression).matchAll(/`+/g),
            ].map((run) => run[0].length);
            const fence = '`'.repeat(
                Math.max(3, ...runs.map((length) => length + 1)),
            );
            parts.push(
                `${fence}text\n${displayScalar(block.expression)}\n${fence}`,
            );
            break;
        }
    }
    if (block.source_refs)
        parts.push(
            `${references}: ${(block.source_refs as string[]).map(literal).join(', ')}`,
        );
    return `${parts.join('\n\n')}\n`;
}
