import type { PrivacyState } from './types';

/** Public projection is an advisory browser gate; server effects also require TrackingConsent. */
export function optionalTrackingAllowed(
    state: PrivacyState | null | undefined,
    purpose: string,
): boolean {
    return Boolean(
        state?.version &&
        !state.inventory_review_required &&
        state.choice_current &&
        Object.hasOwn(state.purposes, purpose) &&
        state.choices[purpose] === true,
    );
}

/** Extensions return cleanup that removes their controlled listeners/storage; no remote script is inserted here. */
export function startOptionalTracking(
    state: PrivacyState | null | undefined,
    purpose: string,
    start: () => void | (() => void),
): () => void {
    if (!optionalTrackingAllowed(state, purpose)) return () => {};
    const cleanup = start();
    let stopped = false;
    return () => {
        if (!stopped) {
            stopped = true;
            cleanup?.();
        }
    };
}
