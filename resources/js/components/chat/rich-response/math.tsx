import { createElement as element, type ReactNode } from 'react';

const symbols: Record<string, string> = {
    sum: '∑',
    int: '∫',
    alpha: 'α',
    beta: 'β',
    gamma: 'γ',
    delta: 'δ',
    theta: 'θ',
    lambda: 'λ',
    mu: 'μ',
    pi: 'π',
    sigma: 'σ',
    phi: 'φ',
    omega: 'ω',
    times: '×',
    cdot: '·',
    leq: '≤',
    geq: '≥',
    neq: '≠',
    infty: '∞',
};

/** Local bounded MathML subset. Unknown TeX stays exact source, never HTML or executable macros. */
export function mathExpression(source: string): ReactNode | null {
    if (source.length > 2000) return null;
    let index = 0;
    const failure = (): never => {
        throw new Error('unsupported_math');
    };
    const space = () => {
        while (/\s/.test(source[index] ?? '') && index < source.length) index++;
    };
    function group(depth: number): ReactNode {
        space();
        if (source[index++] !== '{') return failure();
        return row(depth + 1, true);
    }
    function atom(depth: number): ReactNode {
        if (depth > 16 || index >= source.length) return failure();
        space();
        const char = source[index++];
        if (char === '{') return row(depth + 1, true);
        if (char === '\\') {
            const name = /^[A-Za-z]+/.exec(source.slice(index))?.[0];
            if (!name) return failure();
            index += name.length;
            if (name === 'frac')
                return element('mfrac', null, group(depth), group(depth));
            if (name === 'sqrt') return element('msqrt', null, group(depth));
            if (name === 'bar')
                return element(
                    'mover',
                    null,
                    group(depth),
                    element('mo', null, '¯'),
                );
            if (symbols[name]) return element('mo', null, symbols[name]);
            return failure();
        }
        if (/[0-9]/.test(char)) {
            const suffix = /^[0-9]*(?:\.[0-9]+)?/.exec(source.slice(index))![0];
            index += suffix.length;
            return element('mn', null, char + suffix);
        }
        if (/[A-Za-z\u0370-\u03ff]/.test(char))
            return element('mi', null, char);
        if ('+-=()[]<>/,:;|!'.includes(char)) return element('mo', null, char);
        return failure();
    }
    function row(depth: number, grouped = false): ReactNode {
        const nodes: ReactNode[] = [];
        while (index < source.length) {
            space();
            if (index === source.length) break;
            if (source[index] === '}') {
                if (!grouped) return failure();
                index++;
                return element('mrow', null, ...nodes);
            }
            let node = atom(depth);
            const scripts: Partial<Record<'_' | '^', ReactNode>> = {};
            space();
            while (source[index] === '_' || source[index] === '^') {
                const kind = source[index++] as '_' | '^';
                if (scripts[kind]) return failure();
                scripts[kind] = atom(depth + 1);
                space();
            }
            if (scripts._ && scripts['^'])
                node = element('msubsup', null, node, scripts._, scripts['^']);
            else if (scripts._) node = element('msub', null, node, scripts._);
            else if (scripts['^'])
                node = element('msup', null, node, scripts['^']);
            nodes.push(node);
        }
        if (grouped) return failure();
        return element('mrow', null, ...nodes);
    }
    try {
        return row(0);
    } catch {
        return null;
    }
}
