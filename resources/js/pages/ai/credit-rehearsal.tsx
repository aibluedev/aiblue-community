import ConsumptionNotice, {
    type ConsumptionStatus,
} from '@/ai/consumption-notice';
import { useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';
import { Head } from '@inertiajs/react';
import { useState } from 'react';

export default function CreditRehearsal({
    scenarios,
    chatUrl,
}: {
    scenarios: Record<string, ConsumptionStatus>;
    chatUrl: string;
}) {
    const t = useT();
    const [scenario, setScenario] = useState('normal');
    const title = t('Credit rehearsal', 'Ensaio de créditos');

    return (
        <PlatformLayout>
            <Head title={title} />
            <main className="mx-auto w-full max-w-2xl space-y-4 p-4 sm:p-8">
                <a className="underline" href="/full-preview">
                    {t('Full preview', 'Prévia Full')}
                </a>
                <h1 className="text-xl font-semibold">{title}</h1>
                <p>{t('Simulated · local only', 'Simulado · somente local')}</p>
                <label className="flex flex-wrap items-center gap-2">
                    {t('Credit scenario', 'Cenário de créditos')}
                    <select
                        className="rounded-md border bg-background p-2"
                        value={scenario}
                        onChange={(event) => setScenario(event.target.value)}
                    >
                        <option value="normal">
                            {t('Normal balance', 'Saldo normal')}
                        </option>
                        <option value="low">
                            {t(
                                'Low recurring allowance',
                                'Franquia recorrente baixa',
                            )}
                        </option>
                        <option value="prepaid">
                            {t('Low prepaid balance', 'Saldo pré-pago baixo')}
                        </option>
                        <option value="empty">
                            {t('Insufficient balance', 'Saldo insuficiente')}
                        </option>
                        <option value="held">
                            {t('Reserved balance', 'Saldo reservado')}
                        </option>
                        <option value="setup">
                            {t('Missing provider', 'Provedor ausente')}
                        </option>
                    </select>
                </label>
                <div className="space-y-2">
                    {scenario === 'setup' ? (
                        <p
                            role="status"
                            className="rounded-lg border p-3 text-sm"
                        >
                            {t(
                                'An administrator must connect a provider and authorize spending.',
                                'Um administrador deve conectar um provedor e autorizar gastos.',
                            )}
                        </p>
                    ) : (
                        <ConsumptionNotice status={scenarios[scenario]} />
                    )}
                    <textarea
                        className="w-full rounded-xl border bg-background p-3"
                        rows={3}
                        aria-label={t('Test draft', 'Rascunho de teste')}
                        placeholder={t(
                            'Try keeping a draft across scenarios',
                            'Teste manter um rascunho ao trocar de cenário',
                        )}
                    />
                </div>
                <a className="underline" href={chatUrl}>
                    {t('Open normal Chat', 'Abrir o Chat normal')}
                </a>
            </main>
        </PlatformLayout>
    );
}
