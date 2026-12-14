import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { startOptionalTracking } from './tracking-consent';
import type { PrivacyState } from './types';

/** Use a stable callback. Effects stop on withdrawal, material config change and SPA navigation/unmount. */
export function useOptionalTracking(
    purpose: string,
    start: () => void | (() => void),
) {
    const { privacy } = usePage<{ privacy?: PrivacyState }>().props;
    useEffect(
        () => startOptionalTracking(privacy, purpose, start),
        [privacy, purpose, start],
    );
}
