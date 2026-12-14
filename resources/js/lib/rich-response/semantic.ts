import { pointSemantic } from './projection';
export { pointSemantic } from './projection';
/** Presentation metadata only. Never infer a status from authored labels or grant operational authority. */
export type Semantic =
    | 'success'
    | 'danger'
    | 'warning'
    | 'pending'
    | 'info'
    | 'neutral';
/** Fixed approved paint pairs; CSS class-based dark mode, never model colors or JS theme state. */
export const richPaint = {
    semantic: {
        success: {
            light: '#047857',
            dark: '#34d399',
        },
        danger: {
            light: '#b91c1c',
            dark: '#f87171',
        },
        warning: {
            light: '#92400e',
            dark: '#fbbf24',
        },
        pending: {
            light: '#92400e',
            dark: '#fbbf24',
        },
        info: {
            light: '#1d4ed8',
            dark: '#60a5fa',
        },
        neutral: {
            light: '#475569',
            dark: '#94a3b8',
        },
    },
    categorical: [
        {
            light: '#1d4ed8',
            dark: '#60a5fa',
        },
        {
            light: '#6d28d9',
            dark: '#a78bfa',
        },
        {
            light: '#0e7490',
            dark: '#22d3ee',
        },
        {
            light: '#a21caf',
            dark: '#e879f9',
        },
        {
            light: '#0369a1',
            dark: '#38bdf8',
        },
        {
            light: '#4338ca',
            dark: '#818cf8',
        },
    ],
} as const;
export const semanticStyles = {
    success: {
        text: 'text-emerald-800 dark:text-emerald-300',
        surface: 'border-emerald-500/40 bg-emerald-500/10',
        color: 'var(--rich-paint-success, #047857)',
        icon: '✓',
    },
    danger: {
        text: 'text-red-700 dark:text-red-300',
        surface: 'border-red-500/40 bg-red-500/10',
        color: 'var(--rich-paint-danger, #b91c1c)',
        icon: '×',
    },
    warning: {
        text: 'text-amber-800 dark:text-amber-300',
        surface: 'border-amber-500/40 bg-amber-500/10',
        color: 'var(--rich-paint-warning, #92400e)',
        icon: '!',
    },
    pending: {
        text: 'text-amber-800 dark:text-amber-300',
        surface: 'border-amber-500/40 bg-amber-500/10',
        color: 'var(--rich-paint-pending, #92400e)',
        icon: '…',
    },
    info: {
        text: 'text-blue-700 dark:text-blue-300',
        surface: 'border-blue-500/40 bg-blue-500/10',
        color: 'var(--rich-paint-info, #1d4ed8)',
        icon: 'i',
    },
    neutral: {
        text: 'text-slate-700 dark:text-slate-300',
        surface: 'border-slate-500/40 bg-slate-500/10',
        color: 'var(--rich-paint-neutral, #475569)',
        icon: '—',
    },
} as const;
const labels: Record<string, Record<Semantic, string>> = {
    en: {
        success: 'Success',
        danger: 'Danger',
        warning: 'Warning',
        pending: 'Pending',
        info: 'Information',
        neutral: 'Neutral',
    },
    pt: {
        success: 'Sucesso',
        danger: 'Perigo',
        warning: 'Aviso',
        pending: 'Pendente',
        info: 'Informação',
        neutral: 'Neutro',
    },
    es: {
        success: 'Éxito',
        danger: 'Peligro',
        warning: 'Advertencia',
        pending: 'Pendiente',
        info: 'Información',
        neutral: 'Neutro',
    },
};
export function semanticKind(value: unknown): Semantic | undefined {
    return typeof value === 'string' && Object.hasOwn(semanticStyles, value)
        ? (value as Semantic)
        : undefined;
}
export function semanticLabel(value: Semantic, locale: string): string {
    return labels[
        locale.startsWith('pt') ? 'pt' : locale.startsWith('es') ? 'es' : 'en'
    ][value];
}
/** Reviewed fixed categorical palette. Explicit point > explicit series > categorical; labels never select a color. */
export const categoricalPalette = [
    'var(--rich-category-1, #1d4ed8)',
    'var(--rich-category-2, #6d28d9)',
    'var(--rich-category-3, #0e7490)',
    'var(--rich-category-4, #a21caf)',
    'var(--rich-category-5, #0369a1)',
    'var(--rich-category-6, #4338ca)',
] as const;
export function chartColor(
    series: Record<string, unknown>,
    point: number,
    category: number,
): string {
    const kind = pointSemantic(series, point);
    return kind
        ? semanticStyles[kind].color
        : categoricalPalette[category % categoricalPalette.length];
}
