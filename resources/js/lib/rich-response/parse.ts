import contract from './rich-block.schema.json' with { type: 'json' };

type Json = null | boolean | number | string | Json[] | { [key: string]: Json };
type ObjectValue = { [key: string]: Json };
export type RichBlock = ObjectValue & {
    schema: 'aiblue.rich/1';
    type:
        | 'callout'
        | 'cards'
        | 'columns'
        | 'table'
        | 'chart'
        | 'diagram'
        | 'sequence'
        | 'timeline'
        | 'math';
};
type Schema = {
    $ref?: string;
    oneOf?: Schema[];
    anyOf?: Schema[];
    const?: Json;
    enum?: Json[];
    type?: string;
    properties?: Record<string, Schema>;
    required?: string[];
    additionalProperties?: boolean;
    items?: Schema;
    minItems?: number;
    maxItems?: number;
    uniqueItems?: boolean;
    minLength?: number;
    maxLength?: number;
    pattern?: string;
    minimum?: number;
    maximum?: number;
};
export const RICH_LIMITS = Object.freeze({
    bytes: 32768,
    depth: 8,
    blocks: 24,
    messageBytes: 131072,
});
export type Validation =
    | { ok: true; block: RichBlock }
    | { ok: false; reason: 'bytes' | 'json' | 'schema' | 'semantic' };
const byteLength = (text: string) => new TextEncoder().encode(text).length;
const object = (value: Json): value is ObjectValue =>
    typeof value === 'object' && value !== null && !Array.isArray(value);

/** Bounded strict JSON: JSON.parse's reviver cannot detect duplicate object keys. */
function strictJson(raw: string): Json {
    let offset = 0;
    const fail = (): never => {
        throw new Error('invalid_rich_json');
    };
    const whitespace = () => {
        while (/[\t\n\r ]/.test(raw[offset] ?? '') && offset < raw.length)
            offset++;
    };
    function string(): string {
        const start = offset++;
        while (offset < raw.length) {
            const char = raw[offset++];
            if (char === '"') {
                const decoded = JSON.parse(raw.slice(start, offset)) as string;
                // JSON escapes must represent valid Unicode, matching the UTF-8 server boundary.
                for (let index = 0; index < decoded.length; index++) {
                    const unit = decoded.charCodeAt(index);
                    if (unit >= 0xd800 && unit <= 0xdbff) {
                        const next = decoded.charCodeAt(++index);
                        if (!(next >= 0xdc00 && next <= 0xdfff)) return fail();
                    } else if (unit >= 0xdc00 && unit <= 0xdfff) return fail();
                }
                return decoded;
            }
            if (char === '\\') offset++;
        }
        return fail();
    }
    function value(depth: number): Json {
        if (depth > RICH_LIMITS.depth) return fail();
        whitespace();
        const char = raw[offset];
        if (char === '"') return string();
        if (char === '{') {
            offset++;
            const result: ObjectValue = Object.create(null) as ObjectValue;
            whitespace();
            if (raw[offset] === '}') {
                offset++;
                return result;
            }
            while (offset < raw.length) {
                whitespace();
                if (raw[offset] !== '"') return fail();
                const key = string();
                if (
                    ['__proto__', 'constructor', 'prototype'].includes(key) ||
                    Object.hasOwn(result, key)
                )
                    return fail();
                whitespace();
                if (raw[offset++] !== ':') return fail();
                result[key] = value(depth + 1);
                whitespace();
                const delimiter = raw[offset++];
                if (delimiter === '}') return result;
                if (delimiter !== ',') return fail();
            }
            return fail();
        }
        if (char === '[') {
            offset++;
            const result: Json[] = [];
            whitespace();
            if (raw[offset] === ']') {
                offset++;
                return result;
            }
            while (offset < raw.length) {
                result.push(value(depth + 1));
                whitespace();
                const delimiter = raw[offset++];
                if (delimiter === ']') return result;
                if (delimiter !== ',') return fail();
            }
            return fail();
        }
        for (const [token, literal] of [
            ['true', true],
            ['false', false],
            ['null', null],
        ] as const) {
            if (raw.startsWith(token, offset)) {
                offset += token.length;
                return literal;
            }
        }
        const number = /^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?/.exec(
            raw.slice(offset),
        );
        if (!number || !Number.isFinite(Number(number[0]))) return fail();
        offset += number[0].length;
        return Number(number[0]);
    }
    const parsed = value(0);
    whitespace();
    if (offset !== raw.length) return fail();
    return parsed;
}

/** Implements only the constraints used by the pinned, bundled contract; no remote refs. */
function matches(value: Json, rule: Schema): boolean {
    if (rule.$ref) {
        if (!rule.$ref.startsWith('#/$defs/')) return false;
        const definition = (contract.$defs as Record<string, Schema>)[
            rule.$ref.slice(8)
        ];
        return !!definition && matches(value, definition);
    }
    if (
        rule.oneOf &&
        rule.oneOf.filter((entry) => matches(value, entry)).length !== 1
    )
        return false;
    if (rule.anyOf && !rule.anyOf.some((entry) => matches(value, entry)))
        return false;
    if (Object.hasOwn(rule, 'const') && value !== rule.const) return false;
    if (rule.enum && !rule.enum.includes(value)) return false;
    if (rule.type === 'object' && !object(value)) return false;
    if (rule.type === 'array' && !Array.isArray(value)) return false;
    if (
        rule.type &&
        !['object', 'array'].includes(rule.type) &&
        (rule.type === 'null' ? value !== null : typeof value !== rule.type)
    )
        return false;
    if (object(value)) {
        if (rule.required?.some((key) => !Object.hasOwn(value, key)))
            return false;
        for (const [key, child] of Object.entries(value)) {
            const property = rule.properties?.[key];
            if (
                property
                    ? !matches(child, property)
                    : rule.additionalProperties === false
            )
                return false;
        }
    }
    if (Array.isArray(value)) {
        if (
            value.length < (rule.minItems ?? 0) ||
            value.length > (rule.maxItems ?? Infinity)
        )
            return false;
        if (
            rule.uniqueItems &&
            new Set(value.map((item) => JSON.stringify(item))).size !==
                value.length
        )
            return false;
        if (rule.items && !value.every((item) => matches(item, rule.items!)))
            return false;
    }
    if (typeof value === 'string') {
        const length = Array.from(value).length;
        if (
            length < (rule.minLength ?? 0) ||
            length > (rule.maxLength ?? Infinity)
        )
            return false;
        // JavaScript '$' can also match before a final newline; opaque IDs require a full match.
        if (
            rule.pattern &&
            new RegExp(rule.pattern, 'u').exec(value)?.[0] !== value
        )
            return false;
    }
    if (
        typeof value === 'number' &&
        (!Number.isFinite(value) ||
            value < (rule.minimum ?? -Infinity) ||
            value > (rule.maximum ?? Infinity))
    )
        return false;
    return true;
}

function semantic(block: RichBlock): boolean {
    if (block.type === 'cards') {
        return (block.items as ObjectValue[]).every((item) => {
            const progress = item.progress as ObjectValue | undefined;
            return (
                !progress ||
                ((progress.max as number) > 0 &&
                    (progress.value as number) <= (progress.max as number))
            );
        });
    }
    if (block.type === 'table') {
        const rows = block.rows as Json[][];
        const statuses = block.cell_semantics as Json[][] | undefined;
        return (
            rows.every(
                (row) => row.length === (block.headers as Json[]).length,
            ) &&
            (!statuses ||
                (statuses.length === rows.length &&
                    statuses.every(
                        (row) =>
                            row.length === (block.headers as Json[]).length,
                    )))
        );
    }
    if (block.type === 'chart') {
        const series = block.series as ObjectValue[];
        return (
            series.every(
                (entry) =>
                    (entry.values as Json[]).length ===
                        (block.labels as Json[]).length &&
                    (!entry.point_semantics ||
                        (entry.point_semantics as Json[]).length ===
                            (entry.values as Json[]).length),
            ) &&
            new Set(series.map((entry) => entry.label)).size === series.length
        );
    }
    if (block.type !== 'diagram' && block.type !== 'sequence') return true;
    const nodes = (
        block.type === 'diagram' ? block.nodes : block.participants
    ) as ObjectValue[];
    const edges = (
        block.type === 'diagram' ? block.edges : block.messages
    ) as ObjectValue[];
    const ids = nodes.map((node) => node.id as string);
    if (
        new Set(ids).size !== ids.length ||
        edges.some(
            (edge) =>
                !ids.includes(edge.from as string) ||
                !ids.includes(edge.to as string) ||
                edge.from === edge.to,
        )
    )
        return false;
    if (block.type === 'sequence') return true;
    const incoming = new Map(ids.map((id) => [id, 0]));
    const adjacency = new Map(ids.map((id) => [id, [] as string[]]));
    for (const edge of edges) {
        incoming.set(edge.to as string, incoming.get(edge.to as string)! + 1);
        adjacency.get(edge.from as string)!.push(edge.to as string);
    }
    const pending = ids.filter((id) => incoming.get(id) === 0);
    let visited = 0;
    while (pending.length) {
        const id = pending.pop()!;
        visited++;
        for (const target of adjacency.get(id)!) {
            incoming.set(target, incoming.get(target)! - 1);
            if (incoming.get(target) === 0) pending.push(target);
        }
    }
    return visited === ids.length;
}

export function validateRichPayload(raw: string): Validation {
    if (byteLength(raw) > RICH_LIMITS.bytes)
        return { ok: false, reason: 'bytes' };
    let parsed: Json;
    try {
        parsed = strictJson(raw);
    } catch {
        return { ok: false, reason: 'json' };
    }
    if (!matches(parsed, contract as Schema))
        return { ok: false, reason: 'schema' };
    const block = parsed as RichBlock;
    return semantic(block)
        ? { ok: true, block }
        : { ok: false, reason: 'semantic' };
}

/** Structural subset of the existing remark AST. Only direct root children qualify. */
export type MarkdownNode = {
    type: string;
    lang?: string | null;
    meta?: string | null;
    value?: string;
    children?: MarkdownNode[];
    position?: { start: { offset?: number }; end: { offset?: number } };
};
/** Per-message presentation-only validation memo. Exact payload bytes; no shared source/tenant cache. */
export class RichValidationCache {
    private entries = new Map<string, { result: Validation; bytes: number }>();
    private bytes = 0;

    clear(): void {
        this.entries.clear();
        this.bytes = 0;
    }

    validate(raw: string): Validation {
        const hit = this.entries.get(raw);
        if (hit !== undefined) {
            this.entries.delete(raw);
            this.entries.set(raw, hit);
            return hit.result;
        }
        const result = validateRichPayload(raw);
        const bytes = byteLength(raw);
        // Oversize input remains inert and is never retained by the memo.
        if (bytes > RICH_LIMITS.bytes) return result;
        while (
            this.entries.size >= RICH_LIMITS.blocks ||
            this.bytes + bytes > RICH_LIMITS.messageBytes
        ) {
            // Inert malformed tails must not evict already completed valid blocks.
            const oldest =
                [...this.entries].find(([, value]) => !value.result.ok)?.[0] ??
                (result.ok ? this.entries.keys().next().value : undefined);
            if (oldest === undefined) return result;
            this.bytes -= this.entries.get(oldest)!.bytes;
            this.entries.delete(oldest);
        }
        this.entries.set(raw, { result, bytes });
        this.bytes += bytes;
        return result;
    }
}

export type RichCandidate = { start: number; end: number; block: RichBlock };

/** Derived view only: canonical source is never rewritten, and no source IDs are resolved here. */
export function richCandidates(
    source: string,
    root: MarkdownNode,
    origin: 'assistant' | 'user' | 'tool' | 'retrieved',
    cache?: RichValidationCache,
): RichCandidate[] {
    if (origin !== 'assistant' || root.type !== 'root') return [];
    const candidates: RichCandidate[] = [];
    let bytes = 0;
    for (const node of root.children ?? []) {
        if (candidates.length >= RICH_LIMITS.blocks) break;
        if (
            node.type !== 'code' ||
            node.lang !== 'aiblue-rich' ||
            node.meta ||
            typeof node.value !== 'string'
        )
            continue;
        const start = node.position?.start.offset;
        const end = node.position?.end.offset;
        if (
            !Number.isInteger(start) ||
            !Number.isInteger(end) ||
            start! < 0 ||
            end! > source.length ||
            end! <= start!
        )
            continue;
        // CommonMark also emits code nodes for unfinished fences: source positions alone are insufficient.
        const lines = source.slice(start, end).split(/\r\n|\n|\r/);
        const opening = /^ {0,3}(`{3,}|~{3,})aiblue-rich[\t ]*$/.exec(lines[0]);
        if (!opening || lines.length < 3) continue;
        const closing = /^ {0,3}(`{3,}|~{3,})[\t ]*$/.exec(lines.at(-1)!);
        if (
            !closing ||
            closing[1][0] !== opening[1][0] ||
            closing[1].length < opening[1].length
        )
            continue;
        const size = byteLength(node.value);
        if (bytes + size > RICH_LIMITS.messageBytes) continue;
        const result =
            cache?.validate(node.value) ?? validateRichPayload(node.value);
        if (!result.ok) continue;
        bytes += size;
        candidates.push({ start: start!, end: end!, block: result.block });
    }
    return candidates;
}
