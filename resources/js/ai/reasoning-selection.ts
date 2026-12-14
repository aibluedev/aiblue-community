export function modelReasoningPreference(
    saved: string | undefined,
    choices: Record<string, unknown> | undefined,
) {
    return saved && Object.hasOwn(choices ?? { default: {} }, saved)
        ? saved
        : 'default';
}
