import { useT } from '@/platform/i18n';
import { Link } from '@inertiajs/react';
import { Mic, Square, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { api, ApiError, humanError } from './api';
import { microphoneError, recordingMime } from './voice-behavior';
import type { VoiceAvailability } from './voice-settings';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';

type Operation = {
    id: string;
    state: string;
    error: string | null;
    transcript: string | null;
    cancel_requested: boolean;
};
type Phase =
    | 'idle'
    | 'permission'
    | 'recording'
    | 'uploading'
    | 'transcribing'
    | 'uncertain';

export default function VoiceDictation({
    initial,
    path,
    conversation,
    blocked,
    canConfigure,
    onBusy,
    onTranscript,
}: {
    initial: VoiceAvailability;
    path: string;
    conversation: string;
    pt: boolean;
    blocked: boolean;
    canConfigure: boolean;
    onBusy: (value: boolean) => void;
    onTranscript: (text: string) => boolean;
}) {
    const translateUi = useT();
    const [availability, setAvailability] = useState(initial),
        [supported, setSupported] = useState(false),
        [phase, setPhase] = useState<Phase>('idle'),
        [seconds, setSeconds] = useState(0),
        [message, setMessage] = useState(''),
        [recovered, setRecovered] = useState(''),
        [help, setHelp] = useState(false);
    const t = translateUi;
    const scopeKey = `aiblue-voice:${path}:${conversation || 'draft'}`;
    const microphoneButton = useRef<HTMLButtonElement>(null);
    const recorder = useRef<MediaRecorder | null>(null),
        stream = useRef<MediaStream | null>(null),
        clock = useRef<ReturnType<typeof setInterval> | null>(null),
        poll = useRef<ReturnType<typeof setTimeout> | null>(null),
        generation = useRef(0),
        mounted = useRef(true),
        discarded = useRef(false),
        pendingKey = useRef(''),
        operation = useRef(''),
        pollCount = useRef(0),
        phaseRef = useRef<Phase>('idle');
    const onTranscriptRef = useRef(onTranscript),
        onBusyRef = useRef(onBusy);
    onTranscriptRef.current = onTranscript;
    onBusyRef.current = onBusy;
    const setPhaseSafe = (value: Phase) => {
        phaseRef.current = value;
        if (mounted.current) {
            setPhase(value);
            onBusyRef.current(!['idle', 'uncertain'].includes(value));
        }
    };
    const cleanupTracks = () => {
        stream.current?.getTracks().forEach((track) => track.stop());
        stream.current = null;
        if (clock.current) clearInterval(clock.current);
        clock.current = null;
    };
    const done = (r: Operation) => {
        operation.current = r.id;
        if (['completed', 'failed', 'cancelled'].includes(r.state)) {
            setPhaseSafe('idle');
            sessionStorage.removeItem(scopeKey);
            if (
                r.state === 'completed' &&
                r.transcript &&
                !r.cancel_requested &&
                !discarded.current
            ) {
                const insertion = `aiblue-voice-inserted:${r.id}`;
                if (sessionStorage.getItem(insertion)) return;
                if (onTranscriptRef.current(r.transcript)) {
                    sessionStorage.setItem(insertion, '1');
                    setMessage(
                        t(
                            'Transcript added to your draft. Review it before sending.',
                            'Transcrição adicionada ao rascunho. Revise antes de enviar.',
                        ),
                    );
                } else {
                    setRecovered(r.transcript);
                    setMessage(
                        t(
                            'The transcript would exceed the composer limit. Your draft was preserved. Copy the transcript below or shorten your draft and insert it.',
                            'A transcrição excederia o limite do compositor. Seu rascunho foi preservado. Copie o texto abaixo ou reduza o rascunho e insira.',
                        ),
                    );
                }
            } else
                setMessage(
                    r.state === 'cancelled'
                        ? t('Dictation cancelled.', 'Ditado cancelado.')
                        : translateUi(
                              humanError(r.error ?? 'voice_no_speech', false),
                              humanError(r.error ?? 'voice_no_speech', true),
                          ),
                );
            return true;
        }
        if (r.state === 'reconciling') {
            setPhaseSafe('uncertain');
            setMessage(
                translateUi(
                    humanError(r.error ?? 'processing_outcome_unknown', false),
                    humanError(r.error ?? 'processing_outcome_unknown', true),
                ),
            );
            return true;
        }
        return false;
    };
    const recoverRef = useRef<() => Promise<void>>(async () => {});
    const check = async () => {
        if (!mounted.current || !pendingKey.current) return;
        const token = generation.current;
        try {
            const result = await api<{ operation: Operation | null }>(
                `${path}/voice/recover?key=${encodeURIComponent(pendingKey.current)}`,
            );
            if (!mounted.current || token !== generation.current) return;
            if (result.operation && done(result.operation)) return;
            if (++pollCount.current >= 90) {
                setPhaseSafe('uncertain');
                setMessage(
                    translateUi(
                        humanError('processing_outcome_unknown', false),
                        humanError('processing_outcome_unknown', true),
                    ),
                );
                return;
            }
            setPhaseSafe('transcribing');
            poll.current = setTimeout(() => void recoverRef.current(), 2000);
        } catch (error) {
            if (mounted.current && token === generation.current) {
                setPhaseSafe('uncertain');
                setMessage(
                    translateUi(
                        humanError(
                            error instanceof Error
                                ? error.message
                                : 'processing_outcome_unknown',
                            false,
                        ),
                        humanError(
                            error instanceof Error
                                ? error.message
                                : 'processing_outcome_unknown',
                            true,
                        ),
                    ),
                );
            }
        }
    };
    recoverRef.current = check;
    useEffect(() => {
        mounted.current = true;
        setSupported(
            Boolean(
                typeof navigator.mediaDevices?.getUserMedia === 'function' &&
                typeof MediaRecorder !== 'undefined' &&
                recordingMime((type) => MediaRecorder.isTypeSupported(type)),
            ),
        );
        const saved = sessionStorage.getItem(scopeKey);
        if (saved) {
            discarded.current =
                sessionStorage.getItem(scopeKey + ':cancel') === '1';
            pendingKey.current = saved;
            setPhaseSafe('transcribing');
            void recoverRef.current();
        }
        return () => {
            mounted.current = false;
            generation.current++;
            discarded.current = true;
            if (poll.current) clearTimeout(poll.current);
            if (recorder.current?.state === 'recording')
                recorder.current.stop();
            cleanupTracks();
            onBusyRef.current(false);
        };
        // The parent keys this component by project/conversation; a returned transcript never crosses scopes.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [scopeKey]);
    const cancel = async () => {
        generation.current++;
        discarded.current = true;
        sessionStorage.setItem(scopeKey + ':cancel', '1');
        if (poll.current) clearTimeout(poll.current);
        if (recorder.current?.state === 'recording') recorder.current.stop();
        cleanupTracks();
        if (pendingKey.current) {
            // Recover by key if the upload response was lost. Never resend audio to find its status.
            try {
                let id = operation.current;
                if (!id) {
                    const r = await api<{ operation: Operation | null }>(
                        `${path}/voice/recover?key=${encodeURIComponent(pendingKey.current)}`,
                    );
                    id = r.operation?.id ?? '';
                }
                if (id) {
                    const r = await api<Operation>(
                        `${path}/voice/${id}/cancel`,
                        {},
                    );
                    if (
                        !['cancelled', 'completed', 'failed'].includes(r.state)
                    ) {
                        setPhaseSafe('uncertain');
                        setMessage(
                            t(
                                'Cancellation requested. Accepted work may still be charged; check status without resending.',
                                'Cancelamento solicitado. Trabalho aceito pode ser cobrado; confira o estado sem reenviar.',
                            ),
                        );
                        return;
                    }
                } else {
                    setPhaseSafe('uncertain');
                    setMessage(
                        translateUi(
                            humanError('processing_outcome_unknown', false),
                            humanError('processing_outcome_unknown', true),
                        ),
                    );
                    return;
                }
            } catch {
                setPhaseSafe('uncertain');
                setMessage(
                    translateUi(
                        humanError('processing_outcome_unknown', false),
                        humanError('processing_outcome_unknown', true),
                    ),
                );
                return;
            }
        }
        sessionStorage.removeItem(scopeKey);
        pendingKey.current = '';
        setPhaseSafe('idle');
        setMessage(
            t(
                'Recording discarded. Your draft was preserved.',
                'Gravação descartada. Seu rascunho foi preservado.',
            ),
        );
    };
    const start = async () => {
        if (
            phaseRef.current !== 'idle' ||
            blocked ||
            !availability.ready ||
            !supported
        )
            return;
        const token = ++generation.current;
        discarded.current = false;
        sessionStorage.removeItem(scopeKey + ':cancel');
        pendingKey.current = '';
        operation.current = '';
        setMessage('');
        setRecovered('');
        setSeconds(0);
        setPhaseSafe('permission');
        try {
            const source = await navigator.mediaDevices.getUserMedia({
                audio: true,
            });
            if (!mounted.current || token !== generation.current) {
                source.getTracks().forEach((track) => track.stop());
                return;
            }
            stream.current = source;
            const mime = recordingMime((type) =>
                MediaRecorder.isTypeSupported(type),
            );
            if (!mime) throw new Error('voice_browser_unsupported');
            const media = new MediaRecorder(source, { mimeType: mime });
            recorder.current = media;
            const chunks: Blob[] = [];
            let size = 0;
            media.ondataavailable = (event) => {
                if (event.data.size) {
                    chunks.push(event.data);
                    size += event.data.size;
                    if (size > availability.max_bytes) {
                        discarded.current = true;
                        media.stop();
                        cleanupTracks();
                        setPhaseSafe('idle');
                        setMessage(
                            translateUi(
                                humanError('voice_audio_limit', false),
                                humanError('voice_audio_limit', true),
                            ),
                        );
                    }
                }
            };
            media.onerror = () => {
                discarded.current = true;
                cleanupTracks();
                setPhaseSafe('idle');
                setMessage(
                    translateUi(
                        humanError('voice_recording_failed', false),
                        humanError('voice_recording_failed', true),
                    ),
                );
            };
            media.onstop = () => {
                cleanupTracks();
                if (
                    !mounted.current ||
                    discarded.current ||
                    token !== generation.current
                )
                    return;
                const blob = new Blob(chunks, { type: mime });
                if (blob.size < 64) {
                    setPhaseSafe('idle');
                    setMessage(
                        translateUi(
                            humanError('voice_no_speech', false),
                            humanError('voice_no_speech', true),
                        ),
                    );
                    return;
                }
                const key = crypto.randomUUID();
                pendingKey.current = key;
                sessionStorage.setItem(scopeKey, key);
                pollCount.current = 0;
                const data = new FormData();
                data.append(
                    'audio',
                    blob,
                    `dictation.${mime.includes('mp4') ? 'm4a' : mime.includes('ogg') ? 'ogg' : 'webm'}`,
                );
                if (conversation) data.append('conversation_id', conversation);
                setPhaseSafe('uploading');
                void api<Operation>(`${path}/voice`, data, key)
                    .then((result) => {
                        if (!mounted.current || token !== generation.current)
                            return;
                        if (!done(result)) {
                            setPhaseSafe('transcribing');
                            void check();
                        }
                    })
                    .catch((error) => {
                        if (!mounted.current || token !== generation.current)
                            return;
                        const rejected =
                            error instanceof ApiError &&
                            [400, 401, 403, 404, 413, 419, 422, 429].includes(
                                error.status,
                            );
                        if (rejected) {
                            sessionStorage.removeItem(scopeKey);
                            pendingKey.current = '';
                        }
                        setPhaseSafe(rejected ? 'idle' : 'uncertain');
                        setMessage(
                            translateUi(
                                humanError(
                                    error instanceof Error
                                        ? error.message
                                        : 'processing_outcome_unknown',
                                    false,
                                ),
                                humanError(
                                    error instanceof Error
                                        ? error.message
                                        : 'processing_outcome_unknown',
                                    true,
                                ),
                            ),
                        );
                    });
            };
            media.start(1000);
            setPhaseSafe('recording');
            const began = Date.now();
            clock.current = setInterval(() => {
                const elapsed = Math.floor((Date.now() - began) / 1000);
                setSeconds(elapsed);
                if (
                    elapsed >= availability.max_seconds &&
                    media.state === 'recording'
                ) {
                    media.stop();
                    cleanupTracks();
                }
            }, 250);
        } catch (error) {
            cleanupTracks();
            if (mounted.current && token === generation.current) {
                setPhaseSafe('idle');
                setMessage(
                    translateUi(
                        humanError(
                            error instanceof DOMException
                                ? microphoneError(error.name)
                                : 'voice_recording_failed',
                            false,
                        ),
                        humanError(
                            error instanceof DOMException
                                ? microphoneError(error.name)
                                : 'voice_recording_failed',
                            true,
                        ),
                    ),
                );
            }
        }
    };
    return (
        <div
            className="flex max-w-full flex-wrap items-center gap-1"
            aria-label={t('Voice dictation', 'Ditado por voz')}
        >
            <Button
                type="button"
                variant="ghost"
                size="icon"
                aria-label={t('Dictate message', 'Ditar mensagem')}
                aria-describedby={
                    phase !== 'idle' || message ? 'voice-status' : undefined
                }
                ref={microphoneButton}
                title={t('Dictate message', 'Ditar mensagem')}
                disabled={blocked || phase !== 'idle'}
                onClick={() => setHelp(true)}
            >
                <Mic />
            </Button>
            {phase === 'recording' && (
                <>
                    <span role="status" className="text-xs text-destructive">
                        ● {t('Recording', 'Gravando')} {seconds}s / 120s
                    </span>
                    <Button
                        type="button"
                        variant="secondary"
                        size="icon"
                        aria-label={t(
                            'Stop and transcribe',
                            'Parar e transcrever',
                        )}
                        onClick={() => {
                            recorder.current?.stop();
                            cleanupTracks();
                        }}
                    >
                        <Square />
                    </Button>
                </>
            )}
            {phase !== 'idle' && (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label={t('Cancel dictation', 'Cancelar ditado')}
                    onClick={() => void cancel()}
                >
                    <X />
                </Button>
            )}
            <div
                id="voice-status"
                role="status"
                aria-live="polite"
                className="max-w-72 text-xs text-muted-foreground"
            >
                {phase === 'permission'
                    ? t(
                          'Allow microphone access to record.',
                          'Permita o acesso ao microfone para gravar.',
                      )
                    : phase === 'uploading'
                      ? t('Uploading private audio…', 'Enviando áudio privado…')
                      : phase === 'transcribing'
                        ? t(
                              'Transcribing… Your message will not be sent.',
                              'Transcrevendo… Sua mensagem não será enviada.',
                          )
                        : message}
            </div>
            <Dialog open={help} onOpenChange={setHelp}>
                <DialogContent
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        microphoneButton.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('Voice dictation', 'Ditado por voz')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('Audio is sent to', 'O áudio é enviado para')}{' '}
                            {availability.provider} · {availability.model}.{' '}
                            {t(
                                'Up to 120 seconds / 24 MB. The transcript is added to your draft; review before sending.',
                                'Até 120 segundos / 24 MB. A transcrição é acrescentada ao rascunho; revise antes de enviar.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {(!supported || !availability.ready) && (
                        <p role="status" className="text-sm">
                            {translateUi(
                                humanError(
                                    !supported
                                        ? 'voice_browser_unsupported'
                                        : (availability.reason ??
                                              'voice_not_configured'),
                                    false,
                                ),
                                humanError(
                                    !supported
                                        ? 'voice_browser_unsupported'
                                        : (availability.reason ??
                                              'voice_not_configured'),
                                    true,
                                ),
                            )}
                        </p>
                    )}
                    {!availability.ready && canConfigure && (
                        <Link
                            className="underline"
                            href={`${path.split('/projects/')[0]}/integrations#voice`}
                        >
                            {t('Configure voice', 'Configurar voz')}
                        </Link>
                    )}
                    {!availability.ready && (
                        <Button
                            variant="outline"
                            onClick={async () => {
                                try {
                                    setAvailability(
                                        await api<VoiceAvailability>(
                                            `${path}/voice-availability`,
                                        ),
                                    );
                                } catch {
                                    setMessage(
                                        translateUi(
                                            humanError(
                                                'voice_service_unavailable',
                                                false,
                                            ),
                                            humanError(
                                                'voice_service_unavailable',
                                                true,
                                            ),
                                        ),
                                    );
                                }
                            }}
                        >
                            {t(
                                'Check availability',
                                'Conferir disponibilidade',
                            )}
                        </Button>
                    )}
                    <Button
                        disabled={!supported || !availability.ready || blocked}
                        onClick={() => {
                            setHelp(false);
                            void start();
                        }}
                    >
                        {t('Start recording', 'Iniciar gravação')}
                    </Button>
                </DialogContent>
            </Dialog>
            {phase === 'uncertain' && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                        pollCount.current = 0;
                        void check();
                    }}
                >
                    {t('Check transcription status', 'Conferir transcrição')}
                </Button>
            )}
            {recovered && (
                <div className="basis-full space-y-2">
                    <textarea
                        readOnly
                        aria-label={t(
                            'Recovered transcript',
                            'Transcrição recuperada',
                        )}
                        className="min-h-20 w-full rounded border p-2"
                        value={recovered}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            if (onTranscriptRef.current(recovered)) {
                                sessionStorage.setItem(
                                    `aiblue-voice-inserted:${operation.current}`,
                                    '1',
                                );
                                setRecovered('');
                                setMessage(
                                    t(
                                        'Transcript inserted. Review before sending.',
                                        'Transcrição inserida. Revise antes de enviar.',
                                    ),
                                );
                            }
                        }}
                    >
                        {t('Insert transcript', 'Inserir transcrição')}
                    </Button>
                </div>
            )}
        </div>
    );
}
