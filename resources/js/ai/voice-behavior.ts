export function appendDictation(
    draft: string,
    transcript: string,
    maximum = 6000,
): string | null {
    const text = transcript.trim();
    if (!text) return draft;
    const combined = draft + (draft && !/\s$/.test(draft) ? ' ' : '') + text;
    return combined.length <= maximum ? combined : null;
}

export function recordingMime(
    supported: (type: string) => boolean,
): string | null {
    return (
        ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus'].find(
            supported,
        ) ?? null
    );
}

export function microphoneError(name: string): string {
    return (
        (
            {
                NotAllowedError: 'voice_permission_denied',
                NotFoundError: 'voice_no_device',
                NotReadableError: 'voice_device_busy',
                SecurityError: 'voice_permission_denied',
            } as Record<string, string>
        )[name] ?? 'voice_recording_failed'
    );
}
