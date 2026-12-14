import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { api, ApiError, base, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';

export type RecordingAvailability = {
    ready: boolean;
    can_prepare: boolean;
    reason: string | null;
    model: string;
    provider: string;
    enabled: boolean;
    budget_seconds: number;
    used_seconds: number;
    reserved_seconds: number;
    max_bytes: number;
    max_seconds: number;
    retention_days: number;
    formats: string[];
    languages: string[];
    max_segments: number;
    segment_seconds: number;
};
type Segment = {
    ordinal: number;
    state: string;
    error: string | null;
    start_seconds: number;
    end_seconds: number;
    transcript: string | null;
    dispatch_claimed: boolean;
    detected_languages: string[];
    available_receipt_seconds: number | null;
    usage: {
        units: number;
        reported_seconds: number | null;
        basis: string;
    } | null;
};
export type RecordingView = {
    id: string;
    name: string;
    bytes: number;
    state: string;
    error: string | null;
    selected_language: string;
    model: string;
    provider: string;
    seconds: number | null;
    segments: Segment[];
    transcript: string;
    partial: boolean;
    document_id: string | null;
    required_reservation_seconds: number;
    expires_at: string;
};
const languages: Record<string, string> = {
    auto: 'Automatic detection',
    en: 'English',
    pt: 'Português',
    es: 'Español',
    fr: 'Français',
    it: 'Italiano',
    de: 'Deutsch',
    ru: 'Русский',
    ar: 'العربية',
    hi: 'हिन्दी',
    'zh-cn': '简体中文',
};
const active = ['queued', 'preparing', 'processing', 'cancelling'];
const span = (seconds: number) =>
    `${Math.floor(seconds / 60)}:${(seconds % 60).toFixed(1).padStart(4, '0')}`;

export default function Transcriptions({
    workspace,
    project,
    availability: initialAvailability,
    recordings,
    selected: initial,
}: {
    workspace: Workspace;
    project: { id: string; name: string };
    availability: RecordingAvailability;
    recordings: {
        items: { id: string; name: string; created_at: string }[];
        page: number;
        pages: number;
        total: number;
    };
    selected: RecordingView | null;
}) {
    const translateUi = useT();
    const t = useT();
    const { locale: currentLocale } = usePage().props;
    const locale = (
        typeof currentLocale === 'string' ? currentLocale : 'en'
    ).replace('_', '-');
    const numbers = new Intl.NumberFormat(locale);
    const [availability, setAvailability] = useState(initialAvailability);
    const path = `${base(workspace)}/projects/${project.id}/transcriptions`;
    const [selected, setSelected] = useState(initial);
    const [file, setFile] = useState<File | null>(null);
    const [language, setLanguage] = useState('auto');
    const [authorized, setAuthorized] = useState(false);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');
    const [error, setError] = useState('');
    const [title, setTitle] = useState(
        initial
            ? Array.from(initial.name.replace(/\.[^.]+$/, ''))
                  .slice(0, 160)
                  .join('')
            : '',
    );
    const guard = useRef(false);
    const readVersion = useRef(0);
    const uploadKey = useRef(crypto.randomUUID());
    const selectedId = selected?.id;
    const selectedActive = !!selected && active.includes(selected.state);
    const explain = (e: unknown) =>
        e instanceof ApiError && e.status < 500
            ? t(e.message)
            : t(
                  'The request could not be confirmed. Refresh the saved status; no provider request is automatically repeated.',
              );
    useEffect(() => {
        if (!selectedId || busy) return;
        const controller = new AbortController();
        let stopped = false;
        let failures = 0;
        let timer: ReturnType<typeof setTimeout>;
        const poll = async () => {
            const version = readVersion.current;
            try {
                const next = await api<RecordingView>(
                    `${path}/${selectedId}/status`,
                    undefined,
                    undefined,
                    controller.signal,
                );
                if (stopped || version !== readVersion.current) return;
                setSelected(next);
                failures = 0;
                if (active.includes(next.state))
                    timer = setTimeout(() => void poll(), 5000);
            } catch (e) {
                if (stopped || version !== readVersion.current) return;
                setError(
                    t(
                        'Status refresh failed. Your recording remains on the server; refresh its saved status without resubmitting.',
                    ),
                );
                if (
                    e instanceof ApiError &&
                    [401, 403, 404, 419].includes(e.status)
                )
                    return;
                if (++failures < 4)
                    timer = setTimeout(
                        () => void poll(),
                        Math.max(
                            5000 * 2 ** failures,
                            e instanceof ApiError ? e.retryAfter * 1000 : 0,
                        ),
                    );
            }
        };
        // Inertia back/forward can restore an old ready/completed snapshot. Read
        // current server status once even when that snapshot is not active.
        timer = setTimeout(() => void poll(), 0);
        return () => {
            stopped = true;
            clearTimeout(timer);
            controller.abort();
        };
    }, [path, selectedId, selectedActive, busy, t]);
    const perform = async (f: () => Promise<void>) => {
        if (guard.current) return;
        guard.current = true;
        readVersion.current++;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await f();
        } catch (e) {
            setError(explain(e));
        } finally {
            readVersion.current++;
            guard.current = false;
            setBusy(false);
        }
    };
    const refresh = () =>
        perform(async () => {
            if (selected)
                setSelected(
                    await api<RecordingView>(`${path}/${selected.id}/status`),
                );
            setAvailability(
                await api<RecordingAvailability>(
                    `${base(workspace)}/projects/${project.id}/transcription-availability`,
                ),
            );
        });
    return (
        <PlatformLayout>
            <Head title={t('Audio transcription')} />
            <div className="reading-width space-y-6">
                <header className="space-y-3">
                    <p className="text-sm text-muted-foreground">
                        {project.name}
                    </p>
                    <h1 className="page-title">{t('Audio transcription')}</h1>
                    <div className="flex gap-4 text-sm">
                        <Link
                            className="underline"
                            href={`${base(workspace)}/projects/${project.id}`}
                        >
                            {t('Chat')}
                        </Link>
                        <Link
                            className="underline"
                            href={`${base(workspace)}/projects/${project.id}/documents`}
                        >
                            {t('Documents')}
                        </Link>
                    </div>
                </header>
                <p className="page-description">
                    {t(
                        'Transcribe uploaded recordings in their original language. This is separate from microphone dictation and does not generate summaries, minutes or external actions.',
                    )}
                </p>
                <p className="text-sm text-muted-foreground">
                    OpenAI · {availability.model} ·{' '}
                    {t('Maximum audio duration')}:{' '}
                    {availability.max_seconds / 60} {t('minutes')} ·{' '}
                    {t('Maximum file size')}:{' '}
                    {numbers.format(availability.max_bytes)} {t('bytes')} ·{' '}
                    {availability.formats.join(', ')}.
                </p>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'A full local decode prepares up to six ordered segments, with five seconds of overlap at boundaries. Audio spans are not word timestamps or proof that every word was recognized. Review names, numbers and boundaries.',
                    )}
                </p>
                {!availability.can_prepare && (
                    <p role="status">{t('transcription_worker_unavailable')}</p>
                )}
                {!availability.ready && availability.reason && (
                    <p role="status">{t(availability.reason)}</p>
                )}
                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">{t('Prepare a recording')}</h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Preparation stays local and makes no provider request. Start transcription explicitly after reviewing the prepared recording. Originals and unsaved transcripts expire after the retention period; save a private document to retain reviewed work.',
                        )}{' '}
                        {availability.retention_days} {t('days')}.
                    </p>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (!file) return;
                            void perform(async () => {
                                if (file.size > availability.max_bytes) {
                                    setError(t('transcription_file_limit'));
                                    return;
                                }
                                const data = new FormData();
                                data.set('audio', file);
                                data.set('language', language);
                                const v = await api<RecordingView>(
                                    path,
                                    data,
                                    uploadKey.current,
                                );
                                router.get(
                                    path,
                                    { recording: v.id },
                                    {
                                        preserveState: false,
                                        preserveScroll: true,
                                    },
                                );
                            });
                        }}
                    >
                        <label className="block space-y-2">
                            <span>{t('Audio file')}</span>
                            <input
                                className="block max-w-full text-sm"
                                name="audio"
                                type="file"
                                required
                                accept={availability.formats
                                    .map((f) => `.${f}`)
                                    .join(',')}
                                disabled={busy}
                                onChange={(e) => {
                                    setFile(e.target.files?.[0] ?? null);
                                    uploadKey.current = crypto.randomUUID();
                                }}
                            />
                        </label>
                        <div className="space-y-2">
                            <Label htmlFor="recording-language">
                                {t('Source language')}
                            </Label>
                            <select
                                id="recording-language"
                                className="h-10 w-full rounded-md border bg-background px-3 text-sm"
                                value={language}
                                onChange={(e) => {
                                    setLanguage(e.target.value);
                                    uploadKey.current = crypto.randomUUID();
                                }}
                            >
                                {availability.languages.map((code) => (
                                    <option key={code} value={code}>
                                        {t(languages[code] ?? code)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button
                            disabled={
                                busy || !file || !availability.can_prepare
                            }
                            aria-busy={busy}
                        >
                            {t(busy ? 'Working…' : 'Upload and prepare audio')}
                        </Button>
                    </form>
                </section>
                {error && (
                    <p role="alert" className="status-message text-destructive">
                        {error}
                    </p>
                )}
                {notice && (
                    <p role="status" className="status-message">
                        {notice}
                    </p>
                )}
                {selected && (
                    <section
                        className="surface space-y-4 p-5"
                        aria-label={t('Recording status')}
                    >
                        <h2 className="font-medium break-words">
                            {selected.name}
                        </h2>
                        <p role="status">
                            {t(`recording_state_${selected.state}`)}
                            {selected.seconds !== null && (
                                <>
                                    {' '}
                                    ·{' '}
                                    <bdi dir="ltr">
                                        {span(selected.seconds)}
                                    </bdi>
                                </>
                            )}
                        </p>
                        {selected.error && (
                            <p role="alert" className="text-destructive">
                                {t(selected.error)}
                            </p>
                        )}
                        <p className="text-sm text-muted-foreground">
                            {numbers.format(selected.bytes)} {t('bytes')}{' '}
                            {translateUi('· OpenAI ·')} {selected.model} ·{' '}
                            {t('Source language')}:{' '}
                            {t(
                                languages[selected.selected_language] ??
                                    selected.selected_language,
                            )}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t('Available until')}:{' '}
                            {new Intl.DateTimeFormat(locale, {
                                dateStyle: 'short',
                                timeStyle: 'short',
                            }).format(new Date(selected.expires_at))}
                        </p>
                        <div className="flex flex-wrap gap-3">
                            <Button
                                variant="outline"
                                onClick={() => void refresh()}
                                disabled={busy}
                            >
                                {t('Refresh saved status')}
                            </Button>
                            {[
                                'queued',
                                'preparing',
                                'ready',
                                'processing',
                                'cancelling',
                            ].includes(selected.state) && (
                                <Button
                                    variant="outline"
                                    disabled={
                                        busy || selected.state === 'cancelling'
                                    }
                                    onClick={() =>
                                        void perform(async () =>
                                            setSelected(
                                                await api<RecordingView>(
                                                    `${path}/${selected.id}/cancel`,
                                                    {},
                                                ),
                                            ),
                                        )
                                    }
                                >
                                    {t('Cancel transcription')}
                                </Button>
                            )}
                        </div>
                        {selected.state === 'ready' && (
                            <form
                                className="space-y-4"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    void perform(async () => {
                                        setSelected(
                                            await api<RecordingView>(
                                                `${path}/${selected.id}/start`,
                                                {
                                                    authorize_transcription:
                                                        authorized,
                                                },
                                            ),
                                        );
                                        setAuthorized(false);
                                    });
                                }}
                            >
                                <p className="text-sm">
                                    {t(
                                        'Required reservation, including overlap and rounding',
                                    )}
                                    : {selected.required_reservation_seconds}{' '}
                                    {t('audio seconds')}.{' '}
                                    {t('Available workspace allowance')}:{' '}
                                    {Math.max(
                                        0,
                                        availability.budget_seconds -
                                            availability.used_seconds -
                                            availability.reserved_seconds,
                                    )}{' '}
                                    {t('audio seconds')}.
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'Each segment is processed sequentially through the configured provider. A failed or uncertain segment stops later requests. No automatic paid retry. Cancellation cannot guarantee immediate provider stop or zero charges.',
                                    )}
                                </p>
                                <label className="flex items-start gap-3 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={authorized}
                                        onChange={(e) =>
                                            setAuthorized(e.target.checked)
                                        }
                                        required
                                    />
                                    <span>
                                        {t(
                                            'I authorize sending this recording to the configured OpenAI transcription provider within the available spending policy.',
                                        )}
                                    </span>
                                </label>
                                <Button
                                    disabled={
                                        busy ||
                                        !authorized ||
                                        !availability.ready
                                    }
                                >
                                    {t('Start transcription')}
                                </Button>
                            </form>
                        )}
                        {selected.segments.length > 0 && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr>
                                            <th className="p-2 text-start">
                                                {t('Segment')}
                                            </th>
                                            <th className="p-2 text-start">
                                                {t('Source audio span')}
                                            </th>
                                            <th className="p-2 text-start">
                                                {t('Status')}
                                            </th>
                                            <th className="p-2 text-start">
                                                {t('Reported usage')}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {selected.segments.map((s) => (
                                            <tr
                                                className="border-t"
                                                key={s.ordinal}
                                            >
                                                <td className="p-2">
                                                    {s.ordinal}
                                                </td>
                                                <td className="p-2 whitespace-nowrap">
                                                    <bdi dir="ltr">
                                                        {span(s.start_seconds)}–
                                                        {span(s.end_seconds)}
                                                    </bdi>
                                                </td>
                                                <td className="p-2">
                                                    {t(
                                                        `recording_state_${s.state}`,
                                                    )}
                                                    {s.error && (
                                                        <p className="text-xs text-destructive">
                                                            {t(s.error)}
                                                        </p>
                                                    )}
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            'Detected languages',
                                                        )}
                                                        :{' '}
                                                        {s.detected_languages
                                                            .length
                                                            ? s.detected_languages
                                                                  .map(
                                                                      (code) =>
                                                                          languages[
                                                                              code
                                                                          ] ??
                                                                          code,
                                                                  )
                                                                  .join(', ')
                                                            : t('Not reported')}
                                                    </p>
                                                </td>
                                                <td className="p-2">
                                                    {s.usage
                                                        ? `${s.usage.units} ${t('audio seconds')}`
                                                        : s.available_receipt_seconds !==
                                                            null
                                                          ? `${s.available_receipt_seconds} ${t('audio seconds')} · ${t('Unresolved')}`
                                                          : t(
                                                                s.state ===
                                                                    'reconciling'
                                                                    ? 'Unresolved'
                                                                    : 'Not reported',
                                                            )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        {selected.partial && (
                            <p role="alert" className="status-message">
                                {t(
                                    'This transcript is partial or has an uncertain processing outcome. Available text is preserved; do not treat it as a complete verified meeting record.',
                                )}
                            </p>
                        )}
                        {selected.transcript !== '' && (
                            <>
                                <h3 className="font-medium">
                                    {t('Machine transcript')}
                                </h3>
                                <pre
                                    className="max-h-[32rem] overflow-auto rounded-md border bg-background p-4 font-sans text-sm break-words whitespace-pre-wrap"
                                    dir="auto"
                                >
                                    {selected.transcript}
                                </pre>
                                <div className="flex flex-wrap items-center gap-4">
                                    <Button
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            void perform(async () => {
                                                await navigator.clipboard.writeText(
                                                    selected.transcript,
                                                );
                                                setNotice(
                                                    t('Transcript copied.'),
                                                );
                                            })
                                        }
                                    >
                                        {t('Copy transcript')}
                                    </Button>
                                    <a
                                        className="underline"
                                        href={`${path}/${selected.id}/export`}
                                    >
                                        {t('Download TXT')}
                                    </a>
                                </div>
                                {selected.document_id ? (
                                    <Link
                                        className="inline-block underline"
                                        href={`${base(workspace)}/projects/${project.id}/documents/${selected.document_id}`}
                                    >
                                        {t('Open saved document')}
                                    </Link>
                                ) : (
                                    <form
                                        className="space-y-3"
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            void perform(async () => {
                                                const d = await api<{
                                                    id: string;
                                                }>(
                                                    `${path}/${selected.id}/document`,
                                                    { title },
                                                );
                                                setSelected({
                                                    ...selected,
                                                    document_id: d.id,
                                                });
                                                setNotice(
                                                    t(
                                                        'Saved as a private document. Knowledge and memory were not changed.',
                                                    ),
                                                );
                                            });
                                        }}
                                    >
                                        <Label htmlFor="transcript-title">
                                            {t('Document title')}
                                        </Label>
                                        <Input
                                            id="transcript-title"
                                            value={title}
                                            required
                                            maxLength={160}
                                            onChange={(e) =>
                                                setTitle(e.target.value)
                                            }
                                        />
                                        <Button
                                            variant="outline"
                                            disabled={busy}
                                        >
                                            {t('Save private transcript')}
                                        </Button>
                                    </form>
                                )}
                            </>
                        )}
                    </section>
                )}
                <section className="surface space-y-3 p-5">
                    <h2 className="font-medium">
                        {t('Your recordings in this project')}
                    </h2>
                    {recordings.items.length === 0 && (
                        <p>{t('No recordings yet.')}</p>
                    )}
                    <ul className="space-y-2">
                        {recordings.items.map((r) => (
                            <li key={r.id}>
                                <Link
                                    className="break-words underline"
                                    href={`${path}?recording=${r.id}`}
                                >
                                    {r.name}
                                </Link>
                            </li>
                        ))}
                    </ul>
                    <nav aria-label={t('Pagination')} className="flex gap-4">
                        {recordings.page > 1 && (
                            <Link href={`${path}?page=${recordings.page - 1}`}>
                                {t('Previous')}
                            </Link>
                        )}
                        <span>
                            {t('Page')} {recordings.page}/{recordings.pages}
                        </span>
                        {recordings.page < recordings.pages && (
                            <Link href={`${path}?page=${recordings.page + 1}`}>
                                {t('Next')}
                            </Link>
                        )}
                    </nav>
                </section>
            </div>
        </PlatformLayout>
    );
}
