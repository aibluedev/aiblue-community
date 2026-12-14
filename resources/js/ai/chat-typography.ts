export const CHAT_TEXT_PRESETS = {
    compact: { fontSize: '0.833125rem', lineHeight: 1.6 },
    standard: { fontSize: '0.875rem', lineHeight: 1.65 },
    large: { fontSize: '1rem', lineHeight: 1.7 },
    'extra-large': { fontSize: '1.125rem', lineHeight: 1.7 },
} as const;

export type ChatTextSize = keyof typeof CHAT_TEXT_PRESETS;

export function chatTextSize(value: unknown): ChatTextSize {
    return typeof value === 'string' && Object.hasOwn(CHAT_TEXT_PRESETS, value)
        ? (value as ChatTextSize)
        : 'standard';
}
