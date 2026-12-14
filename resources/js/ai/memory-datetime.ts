export function formatMemoryExpiry(iso: string | null): string {
    if (!iso) return '';
    const date = new Date(iso);
    if (!Number.isFinite(date.getTime())) return '';
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000)
        .toISOString()
        .slice(0, 16);
}

export function serializeMemoryExpiry(
    value: string,
    original: string | null,
): string | null {
    if (!value) return null;
    const date = new Date(
        original && formatMemoryExpiry(original) === value ? original : value,
    );
    if (!Number.isFinite(date.getTime()))
        throw new Error('invalid_memory_expiry');
    return date.toISOString().replace(/\.\d{3}Z$/, '+00:00');
}
