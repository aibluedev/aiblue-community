/** Presentation only: never changes stored messages, dispatch or usage. */
export function greetingName(name: unknown): string | null {
    if (typeof name !== 'string') return null;
    const clean = name.trim().replace(/\s+/gu, ' ');
    if (!clean || clean.length > 80 || /[\p{C}<>@]/u.test(clean)) return null;
    const first = clean.split(' ')[0];
    return first.length <= 32 && /\p{L}/u.test(first) ? first : null;
}
