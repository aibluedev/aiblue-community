import { useState } from 'react';
import { useT } from '@/platform/i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type ModelReview = {
    provider: string;
    model: string;
    protocol: string;
    limits: { context_limit?: number | null; output_limit?: number | null };
    previous: {
        limits: { context_limit: number; output_limit: number };
        source: { reference: string; date: string };
    } | null;
    rates: Array<{
        id: string;
        version: number;
        currency: string;
        units: string;
        prices: { input: string; cached_input: string; output: string };
        source_reference: string;
        effective_from: string;
        effective_until: string;
    }>;
    configuration_version: string;
};
export type ModelReviewSubmission = {
    model: string;
    protocol: string;
    context_limit: number;
    output_limit: number;
    tools: false;
    web_search: false;
    source_reference: string;
    source_date: string;
    rate_id: string;
    confirmed: boolean;
};

export default function ModelApprovalForm({
    review,
    busy,
    onApprove,
    onCancel,
}: {
    review: ModelReview;
    busy: boolean;
    onApprove: (data: ModelReviewSubmission) => Promise<void>;
    onCancel: () => void;
}) {
    const t = useT();
    const [context, setContext] = useState<number | ''>(
        review.previous?.limits.context_limit ??
            review.limits.context_limit ??
            '',
    );
    const [output, setOutput] = useState<number | ''>(
        review.previous?.limits.output_limit ??
            review.limits.output_limit ??
            '',
    );
    const [source, setSource] = useState(
        review.previous?.source.reference ?? '',
    );
    const [date, setDate] = useState(review.previous?.source.date ?? '');
    const [rate, setRate] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const selected = review.rates.find((candidate) => candidate.id === rate);
    const prefix = `model-approval-${review.provider}-${review.model}`;
    return (
        <form
            className="space-y-4 rounded-xl border p-4"
            aria-labelledby={`${prefix}-title`}
            onSubmit={(event) => {
                event.preventDefault();
                if (
                    busy ||
                    !confirmed ||
                    !selected ||
                    context === '' ||
                    output === '' ||
                    !source ||
                    !date
                )
                    return;
                void onApprove({
                    model: review.model,
                    protocol: review.protocol,
                    context_limit: Number(context),
                    output_limit: Number(output),
                    tools: false,
                    web_search: false,
                    source_reference: source,
                    source_date: date,
                    rate_id: rate,
                    confirmed,
                });
            }}
        >
            <h3 id={`${prefix}-title`} className="font-medium break-all">
                {t('Review new model', 'Revisar novo modelo')}: {review.model}
            </h3>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Existing text protocol only. Tools, search and custom reasoning controls remain unavailable. Approval does not select a model, change the default or authorize spending.',
                    'Somente o protocolo de texto existente. Ferramentas, busca e controles personalizados de raciocínio continuam indisponíveis. A aprovação não seleciona modelo, altera o padrão nem autoriza gastos.',
                )}
            </p>
            <p className="text-xs text-muted-foreground">{review.protocol}</p>
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="field-stack">
                    <Label htmlFor={`${prefix}-context`}>
                        {t(
                            'Reviewed context maximum',
                            'Máximo de contexto revisado',
                        )}
                    </Label>
                    <Input
                        id={`${prefix}-context`}
                        type="number"
                        min={1024}
                        max={2000000}
                        required
                        value={context}
                        onChange={(event) =>
                            setContext(
                                event.target.value === ''
                                    ? ''
                                    : Number(event.target.value),
                            )
                        }
                    />
                </div>
                <div className="field-stack">
                    <Label htmlFor={`${prefix}-output`}>
                        {t(
                            'Reviewed output maximum',
                            'Máximo de saída revisado',
                        )}
                    </Label>
                    <Input
                        id={`${prefix}-output`}
                        type="number"
                        min={16}
                        max={review.provider === 'gemini' ? 65536 : 2000000}
                        required
                        value={output}
                        onChange={(event) =>
                            setOutput(
                                event.target.value === ''
                                    ? ''
                                    : Number(event.target.value),
                            )
                        }
                    />
                </div>
            </div>
            <div className="field-stack">
                <Label htmlFor={`${prefix}-source`}>
                    {t(
                        'Exact official capability source',
                        'Fonte oficial das capacidades exatas',
                    )}
                </Label>
                <Input
                    id={`${prefix}-source`}
                    type="url"
                    maxLength={500}
                    required
                    value={source}
                    onChange={(event) => setSource(event.target.value)}
                />
            </div>
            <div className="field-stack">
                <Label htmlFor={`${prefix}-date`}>
                    {t('Source date', 'Data da fonte')}
                </Label>
                <Input
                    id={`${prefix}-date`}
                    type="date"
                    required
                    value={date}
                    onChange={(event) => setDate(event.target.value)}
                />
            </div>
            <div className="field-stack">
                <Label htmlFor={`${prefix}-rate`}>
                    {t(
                        'Published exact-model price',
                        'Preço publicado do modelo exato',
                    )}
                </Label>
                <select
                    id={`${prefix}-rate`}
                    className="rounded-lg border bg-background p-2 text-sm"
                    required
                    value={rate}
                    onChange={(event) => setRate(event.target.value)}
                >
                    <option value="" disabled>
                        {t(
                            'Choose a published rate explicitly',
                            'Escolha explicitamente uma tarifa publicada',
                        )}
                    </option>
                    {review.rates.map((candidate) => (
                        <option key={candidate.id} value={candidate.id}>
                            {candidate.currency} · v{candidate.version} ·{' '}
                            {candidate.effective_until}
                        </option>
                    ))}
                </select>
                {!review.rates.length && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {t(
                            'No complete current price is published for this exact model. Publish it in the existing credit settings before approval. Unknown price is not free usage.',
                            'Não há um preço atual e completo publicado para este modelo exato. Publique-o nas configurações de créditos existentes antes de aprovar. Preço desconhecido não significa uso gratuito.',
                        )}
                    </p>
                )}
                {selected && (
                    <div className="space-y-1 text-xs text-muted-foreground">
                        <p>
                            {selected.currency} ·{' '}
                            {t('per million tokens', 'por milhão de tokens')}
                        </p>
                        <p>
                            {t(
                                'Input / cached input / output',
                                'Entrada / entrada em cache / saída',
                            )}
                            : {selected.prices.input} /{' '}
                            {selected.prices.cached_input} /{' '}
                            {selected.prices.output}
                        </p>
                        <p>
                            {t('Rate version', 'Versão da tarifa')}:{' '}
                            {selected.version}
                        </p>
                        {selected.source_reference.startsWith('https://') && (
                            <a
                                href={selected.source_reference}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="underline"
                            >
                                {t(
                                    'Published pricing source',
                                    'Fonte do preço publicado',
                                )}
                            </a>
                        )}
                    </div>
                )}
                <a
                    href="/operator/credit-economics"
                    className="text-xs underline underline-offset-4"
                >
                    {t(
                        'Review existing credit settings',
                        'Revisar configurações de créditos existentes',
                    )}
                </a>
            </div>
            <label className="flex items-start gap-2 text-sm">
                <input
                    type="checkbox"
                    className="mt-1"
                    checked={confirmed}
                    onChange={(event) => setConfirmed(event.target.checked)}
                />
                {t(
                    'I reviewed the source, supported protocol fixture, limits and selected price. Keep this approval disabled until I explicitly save the model configuration.',
                    'Revisei a fonte, a fixture do protocolo suportado, os limites e o preço selecionado. Manter esta aprovação desabilitada até eu salvar explicitamente a configuração do modelo.',
                )}
            </label>
            <div className="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    disabled={
                        busy ||
                        !confirmed ||
                        !selected ||
                        context === '' ||
                        output === '' ||
                        !source ||
                        !date
                    }
                >
                    {t(
                        'Approve metadata · keep disabled',
                        'Aprovar metadados · manter desabilitado',
                    )}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={busy}
                    onClick={onCancel}
                >
                    {t('Cancel', 'Cancelar')}
                </Button>
            </div>
        </form>
    );
}
