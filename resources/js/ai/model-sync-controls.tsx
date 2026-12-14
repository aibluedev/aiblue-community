import { useEffect, useState } from 'react';
import { useT } from '@/platform/i18n';
import { Button } from '@/components/ui/button';

export type ModelSyncState = {
    enabled: boolean;
    revision: string;
    interval_seconds: number;
    status: 'scheduled' | 'disabled' | 'backoff' | 'configuration_changed';
    last_attempt_at: string | null;
    next_at: string | null;
};

export default function ModelSyncControls({
    state,
    supported,
    present,
    busy,
    onSave,
}: {
    state?: ModelSyncState;
    supported: boolean;
    present: boolean;
    busy: boolean;
    onSave: (enabled: boolean, interval: number) => Promise<void>;
}) {
    const t = useT();
    const [enabled, setEnabled] = useState(state?.enabled ?? false);
    const [interval, setInterval] = useState(state?.interval_seconds ?? 86400);
    useEffect(() => {
        setEnabled(state?.enabled ?? false);
        setInterval(state?.interval_seconds ?? 86400);
    }, [state?.revision, state?.enabled, state?.interval_seconds]);
    const status =
        state?.status === 'backoff'
            ? t(
                  'Refresh failed; bounded retry scheduled. Last good metadata is retained.',
                  'A atualização falhou; nova tentativa limitada agendada. Os últimos metadados válidos foram preservados.',
              )
            : state?.status === 'configuration_changed'
              ? t(
                    'Paused after configuration changed. Review and save this consent again.',
                    'Pausado após alteração da configuração. Revise e salve este consentimento novamente.',
                )
              : state?.enabled
                ? t(
                      'Metadata refresh is scheduled.',
                      'A atualização de metadados está agendada.',
                  )
                : t(
                      'Automatic metadata refresh is off.',
                      'A atualização automática de metadados está desativada.',
                  );

    return (
        <form
            className="space-y-3 rounded-xl border p-4"
            onSubmit={(event) => {
                event.preventDefault();
                if (!busy && present && (!enabled || supported))
                    void onSave(enabled, interval);
            }}
        >
            <h3 className="font-medium">
                {t(
                    'Optional metadata refresh',
                    'Atualização opcional de metadados',
                )}
            </h3>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Reads only this account’s model catalog using its saved credential. No model generation, automatic approval, model selection or spending authorization. Never runs on login or message submission.',
                    'Consulta apenas o catálogo desta conta com a credencial salva. Sem geração, aprovação automática, seleção de modelo ou autorização de gastos. Nunca executa no login ou no envio de mensagens.',
                )}
            </p>
            <label className="flex items-start gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={enabled}
                    disabled={
                        busy || !present || (!supported && !state?.enabled)
                    }
                    onChange={(event) => setEnabled(event.target.checked)}
                />
                {t(
                    'Authorize background metadata-only refresh for this exact configuration',
                    'Autorizar atualização de metadados em segundo plano para esta configuração exata',
                )}
            </label>
            <label className="flex flex-wrap items-center gap-2 text-sm">
                {t('Minimum interval', 'Intervalo mínimo')}
                <select
                    className="rounded-lg border bg-background p-2"
                    value={interval}
                    disabled={busy}
                    onChange={(event) =>
                        setInterval(Number(event.target.value))
                    }
                >
                    <option value={3600}>{t('1 hour', '1 hora')}</option>
                    <option value={21600}>{t('6 hours', '6 horas')}</option>
                    <option value={86400}>{t('24 hours', '24 horas')}</option>
                </select>
            </label>
            <p className="text-xs text-muted-foreground">
                {t(
                    'Intervals include up to 10% jitter. Failed reads back off from 5 minutes to 6 hours. Credential or policy changes require renewed consent; live operator permissions are checked on every job.',
                    'Os intervalos incluem até 10% de variação. Falhas de consulta têm espera progressiva de 5 minutos a 6 horas. Mudanças na credencial ou política exigem novo consentimento; as permissões atuais do operador são verificadas em cada execução.',
                )}
            </p>
            <p role="status" className="text-sm">
                {status}
            </p>
            {state?.last_attempt_at && (
                <p className="text-xs">
                    {t('Last attempt', 'Última tentativa')}:{' '}
                    {state.last_attempt_at}
                </p>
            )}
            {state?.next_at && (
                <p className="text-xs">
                    {t('Next scheduled attempt', 'Próxima tentativa agendada')}:{' '}
                    {state.next_at}
                </p>
            )}
            {!supported && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'A supported durable queue is required. Current integrations and manual discovery remain available.',
                        'É necessária uma fila durável compatível. As integrações atuais e a descoberta manual permanecem disponíveis.',
                    )}
                </p>
            )}
            <Button
                type="submit"
                disabled={busy || !present || (enabled && !supported)}
            >
                {t(
                    'Save metadata refresh consent',
                    'Salvar consentimento de atualização',
                )}
            </Button>
        </form>
    );
}
