/** Dimensions only: never store project, document, chat or account identifiers. */
export const PANEL_WIDTH_VERSION = 'aiblue-panel-width-v1';
export const SIDEBAR_DEFAULT = 256;
export const SIDEBAR_MIN = 224;
export const SIDEBAR_MAX = 400;
export const CHAT_MIN = 360;
export const CANVAS_MIN = 320;
export const CANVAS_MAX = 960;
export const CANVAS_SPLIT_MIN = 1100;

export function clampWidth(value: number, min: number, max: number): number {
    return Math.round(
        Math.max(
            min,
            Math.min(Number.isFinite(value) ? value : min, Math.max(min, max)),
        ),
    );
}

export function storedWidth(raw: string | null, fallback: number): number {
    if (raw === null || !/^\d{2,4}$/.test(raw)) return fallback;
    const n = Number(raw);
    return n >= 64 && n <= 2000 ? n : fallback;
}

export function sidebarBounds(viewport: number, canvas: boolean) {
    return {
        min: SIDEBAR_MIN,
        max: Math.max(
            SIDEBAR_MIN,
            Math.min(
                SIDEBAR_MAX,
                viewport - CHAT_MIN - (canvas ? CANVAS_MIN : 0),
            ),
        ),
    };
}

export function canvasBounds(available: number) {
    return {
        min: CANVAS_MIN,
        max: Math.max(CANVAS_MIN, Math.min(CANVAS_MAX, available - CHAT_MIN)),
    };
}

/** Direction is the physical side on which the resized panel is anchored. */
export function widthDelta(
    deltaX: number,
    edge: 'start' | 'end',
    rtl: boolean,
): number {
    return deltaX * (edge === 'start' ? 1 : -1) * (rtl ? -1 : 1);
}

export function keyboardWidth(
    key: string,
    width: number,
    min: number,
    max: number,
    initial: number,
    edge: 'start' | 'end',
    rtl: boolean,
    large = false,
): number | null {
    if (key === 'Home') return clampWidth(initial, min, max);
    if (key === 'End') return max;
    if (key !== 'ArrowLeft' && key !== 'ArrowRight') return null;
    return clampWidth(
        width +
            widthDelta(
                (key === 'ArrowRight' ? 1 : -1) * (large ? 40 : 8),
                edge,
                rtl,
            ),
        min,
        max,
    );
}
