/** Authorized delivery-buffer state only; never changes generation, usage or source grants. */
export function searchPresentationState(
    html: string | null,
    acceptedHtml: string | null,
    expiresAt: number | null | undefined,
    expired: boolean,
    now: number,
): { liveHtml: string | null; valid: boolean } {
    // Prop expiry must take effect in this render, not one effect/paint later.
    const deadline =
        expiresAt === null || expiresAt === undefined ? null : expiresAt * 1000;
    const due =
        deadline !== null && (!Number.isFinite(deadline) || deadline <= now);
    const liveHtml = expired || due ? null : html;

    return { liveHtml, valid: !!liveHtml && acceptedHtml === liveHtml };
}
