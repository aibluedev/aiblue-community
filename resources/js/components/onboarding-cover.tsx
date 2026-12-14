import { useState } from 'react';

export const DEFAULT_ONBOARDING_COVER = '/images/onboarding-cover.webp';

export function localCoverSource(
    value?: string | null,
    preview = false,
): string {
    if (
        value === DEFAULT_ONBOARDING_COVER ||
        (typeof value === 'string' &&
            /^\/branding\/onboarding-cover\/[a-f0-9]{64}$/.exec(value)?.[0] ===
                value) ||
        (preview && value?.startsWith('blob:'))
    )
        return value!;
    return DEFAULT_ONBOARDING_COVER;
}

export function coverCandidates(source: string): string[] {
    return source === DEFAULT_ONBOARDING_COVER
        ? [source]
        : [source, DEFAULT_ONBOARDING_COVER];
}

function CoverImage({ source }: { source: string }) {
    const [attempt, setAttempt] = useState(0);
    const sources = coverCandidates(source);
    const src = sources[attempt];
    return src ? (
        <img
            src={src}
            alt=""
            aria-hidden="true"
            decoding="async"
            loading="lazy"
            width={1672}
            height={941}
            className="absolute inset-0 size-full object-cover"
            onError={() => setAttempt((current) => current + 1)}
        />
    ) : null;
}

/** Decoration is never an authentication dependency. A missing custom/default image leaves a local gradient. */
export default function OnboardingCover({
    url,
    className = '',
    preview = false,
}: {
    url?: string | null;
    className?: string;
    preview?: boolean;
}) {
    const source = localCoverSource(url, preview);
    return (
        <div
            aria-hidden="true"
            className={`relative min-w-0 overflow-hidden bg-slate-950 bg-gradient-to-br from-slate-950 via-blue-950 to-indigo-950 ${className}`}
        >
            <CoverImage key={source} source={source} />
        </div>
    );
}
