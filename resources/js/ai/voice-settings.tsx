import { useT } from '@/platform/i18n';
import { useState } from 'react';
import { api, base, humanError, type Workspace } from './api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type VoiceAvailability = {
    ready: boolean;
    reason: string | null;
    provider: string;
    model: string;
    enabled: boolean;
    max_seconds: number;
    max_bytes: number;
    budget_seconds: number;
    used_seconds: number;
    reserved_seconds: number;
};

export default function VoiceSettings({
    workspace,
    initial,
    kind = 'dictation',
}: {
    workspace: Workspace;
    initial: VoiceAvailability;
    pt: boolean;
    kind?: 'dictation' | 'recording';
}) {
    const translateUi = useT();
    const recording = kind === 'recording';
    const prefix = recording ? 'recording' : 'voice';
    const [value, setValue] = useState(initial),
        [enabled, setEnabled] = useState(initial.enabled),
        [limit, setLimit] = useState(
            initial.budget_seconds || (recording ? 7200 : 1200),
        ),
        [authorized, setAuthorized] = useState(false),
        [busy, setBusy] = useState(false),
        [message, setMessage] = useState('');
    const t = translateUi;
    return (
        <section
            id={prefix}
            className="space-y-4 rounded-xl border bg-card p-5"
            aria-labelledby={`${prefix}-title`}
        >
            <h2 id={`${prefix}-title`} className="font-medium">
                {recording
                    ? t(
                          'Uploaded audio transcription',
                          'Transcrição de arquivos de áudio',
                      )
                    : t('Voice dictation', 'Ditado por voz')}
            </h2>
            <p className="text-sm text-muted-foreground">
                OpenAI · gpt-transcribe.{' '}
                {t(
                    recording
                        ? 'Uses the saved OpenAI credential, independently of Chat and Core. Up to 60 minutes / 200,000,000 bytes, with up to six overlapping segments.'
                        : 'Uses the saved OpenAI credential, independently of the chat model. Only audio is sent. Maximum 120 seconds / 24,000,000 bytes.',
                    recording
                        ? 'Usa a credencial OpenAI salva, independentemente do Chat e Core. Até 60 minutos / 200.000.000 bytes, com até seis trechos com sobreposição.'
                        : 'Usa a credencial OpenAI salva, independentemente do modelo do chat. Envia somente áudio. Máximo de 120 segundos / 24.000.000 bytes.',
                )}
            </p>
            <p className="text-sm">
                {t('Used / reserved seconds', 'Segundos usados / reservados')}:{' '}
                {value.used_seconds} / {value.reserved_seconds}.{' '}
                {value.reason &&
                    translateUi(
                        humanError(value.reason, false),
                        humanError(value.reason, true),
                    )}
            </p>
            <form
                className="space-y-3"
                onSubmit={async (event) => {
                    event.preventDefault();
                    if (busy) return;
                    setBusy(true);
                    setMessage('');
                    try {
                        setValue(
                            await api<VoiceAvailability>(
                                `${base(workspace)}/${recording ? 'transcription' : 'voice'}-settings`,
                                { enabled, budget_seconds: limit, authorized },
                            ),
                        );
                        setMessage(
                            t(
                                recording
                                    ? 'Recording transcription settings saved.'
                                    : 'Voice settings saved. Reopen Chat or refresh dictation availability.',
                                recording
                                    ? 'Configuração de transcrição de arquivos salva.'
                                    : 'Configuração de voz salva. Reabra o Chat ou atualize a disponibilidade do ditado.',
                            ),
                        );
                        setAuthorized(false);
                    } catch (error) {
                        setMessage(
                            translateUi(
                                humanError(
                                    error instanceof Error
                                        ? error.message
                                        : 'request_failed',
                                    false,
                                ),
                                humanError(
                                    error instanceof Error
                                        ? error.message
                                        : 'request_failed',
                                    true,
                                ),
                            ),
                        );
                    } finally {
                        setBusy(false);
                    }
                }}
            >
                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={enabled}
                        onChange={(e) => setEnabled(e.target.checked)}
                    />
                    {recording
                        ? t(
                              'Enable recording transcription',
                              'Habilitar transcrição de arquivos',
                          )
                        : t(
                              'Enable voice dictation',
                              'Habilitar ditado por voz',
                          )}
                </label>
                <Label htmlFor={`${prefix}-budget`}>
                    {t(
                        'Separate transcription budget (audio seconds)',
                        'Orçamento separado de transcrição (segundos de áudio)',
                    )}
                </Label>
                <Input
                    id={`${prefix}-budget`}
                    type="number"
                    min={0}
                    max={1000000}
                    value={limit}
                    onChange={(e) => setLimit(Number(e.target.value))}
                    required
                />
                <p className="text-xs text-muted-foreground">
                    {t(
                        recording
                            ? 'The full recording reserves its prepared audio duration plus overlap and per-segment rounding before any request. It is separate from dictation. Unknown outcomes retain their hold; later segments stop and no paid request is retried.'
                            : 'One recording reserves 121 seconds until the reported usage is known. Unknown outcomes keep their hold; no automatic paid retry. Availability for this account is confirmed only by an actual transcription.',
                        recording
                            ? 'A gravação inteira reserva sua duração preparada, sobreposição e arredondamento por trecho antes de qualquer envio. O orçamento é separado do ditado. Resultados incertos mantêm a reserva; os próximos trechos param e não há repetição paga automática.'
                            : 'Cada gravação reserva 121 segundos até conhecer o uso informado. Resultados incertos mantêm a reserva; não há repetição paga automática. A disponibilidade nesta conta só é confirmada por uma transcrição real.',
                    )}
                </p>
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={authorized}
                        onChange={(e) => setAuthorized(e.target.checked)}
                    />
                    {t(
                        'The owner authorizes this bounded transcription budget using the configured provider.',
                        'O proprietário autoriza este orçamento limitado de transcrição no provedor configurado.',
                    )}
                </label>
                <Button disabled={busy}>
                    {busy
                        ? t('Saving…', 'Salvando…')
                        : t(
                              recording
                                  ? 'Save recording transcription settings'
                                  : 'Save voice settings',
                              recording
                                  ? 'Salvar transcrição de arquivos'
                                  : 'Salvar configuração de voz',
                          )}
                </Button>
            </form>
            {message && (
                <p role="status" className="text-sm">
                    {message}
                </p>
            )}
        </section>
    );
}
