import { useT } from '@/platform/i18n';
import { Brain } from 'lucide-react';
import { useRef, useState } from 'react';
import type { Model } from '@/ai/types';
import { humanError } from '@/ai/api';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogTrigger,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';

export default function ReasoningControl({
    model,
    value,
    disabled,
    notice,
    onChange,
    outputPolicy,
    outputOverride,
    onOutputOverride,
}: {
    model?: Model;
    outputPolicy: number;
    outputOverride: string;
    onOutputOverride: (value: string) => void;
    value: string;
    disabled: boolean;
    notice: string;
    onChange: (value: string) => Promise<void>;
}) {
    const translateUi = useT();
    const t = translateUi;
    const [busy, setBusy] = useState(false),
        [error, setError] = useState('');
    const guard = useRef(false);
    const labels: Record<string, string> = {
        default: t('Model default', 'Padrão do modelo'),
        none: t('None', 'Sem raciocínio'),
        low: t('Low', 'Baixo'),
        medium: t('Medium', 'Médio'),
        high: t('High', 'Alto'),
        xhigh: t('Extra high', 'Muito alto'),
        max: t('Maximum', 'Máximo'),
        minimal: t('Minimal', 'Mínimo'),
        dynamic: t('Dynamic budget', 'Orçamento dinâmico'),
        off: t('Thinking off', 'Pensamento desligado'),
        budget_1024: t(
            'Thinking budget: 1,024 tokens',
            'Orçamento de pensamento: 1.024 tokens',
        ),
    };
    const label = (choice: string) =>
        labels[choice] ??
        choice
            .replace('adaptive_', t('Adaptive · ', 'Adaptativo · '))
            .replace(
                'between_tools_',
                t('Between tools · ', 'Entre ferramentas · '),
            )
            .replace(
                'disabled_',
                t('Thinking off · ', 'Pensamento desligado · '),
            )
            .replace(/(low|medium|high|xhigh|max)$/, (s) => labels[s] ?? s);
    const choices = Object.keys(model?.reasoning?.choices ?? { default: {} });
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={disabled || !model}
                    aria-label={t(
                        'Reasoning settings',
                        'Configurar raciocínio',
                    )}
                >
                    <Brain className="size-4" />
                    <span className="hidden sm:inline">{label(value)}</span>
                </Button>
            </DialogTrigger>
            <DialogContent className="max-w-sm space-y-3">
                <DialogHeader>
                    <DialogTitle>{t('Reasoning', 'Raciocínio')}</DialogTitle>
                    <DialogDescription>{model?.id}</DialogDescription>
                </DialogHeader>
                <label
                    htmlFor="reasoning-choice"
                    className="text-sm font-medium"
                >
                    {t('Reasoning', 'Raciocínio')}
                </label>
                <select
                    id="reasoning-choice"
                    className="w-full rounded-lg border bg-background p-2 text-sm"
                    value={choices.includes(value) ? value : 'default'}
                    disabled={disabled || busy}
                    onChange={async (e) => {
                        if (guard.current) return;
                        guard.current = true;
                        setBusy(true);
                        setError('');
                        try {
                            await onChange(e.target.value);
                        } catch (e) {
                            setError(
                                translateUi(
                                    humanError(
                                        e instanceof Error
                                            ? e.message
                                            : 'request_failed',
                                        false,
                                    ),
                                    humanError(
                                        e instanceof Error
                                            ? e.message
                                            : 'request_failed',
                                        true,
                                    ),
                                ),
                            );
                        } finally {
                            guard.current = false;
                            setBusy(false);
                        }
                    }}
                >
                    {choices.map((c) => (
                        <option key={c} value={c}>
                            {label(c)}
                        </option>
                    ))}
                </select>
                <p className="text-xs leading-5 text-muted-foreground">
                    {t(
                        'Higher effort may increase latency and billed reasoning tokens. The administrator’s output and spending limits still apply. Model default sends no reasoning override. Private thinking is never displayed.',
                        'Maior esforço pode aumentar a espera e os tokens de raciocínio cobrados. Os limites de saída e gasto do administrador continuam valendo. Padrão do modelo não envia ajuste de raciocínio. O pensamento privado não é exibido.',
                    )}
                </p>
                <div className="space-y-2">
                    <label
                        htmlFor="chat-response-override"
                        className="text-sm font-medium"
                    >
                        {t(
                            'Next response limit (optional)',
                            'Limite da próxima resposta (opcional)',
                        )}
                    </label>
                    <Input
                        id="chat-response-override"
                        type="number"
                        min={16}
                        max={outputPolicy}
                        placeholder={String(outputPolicy)}
                        value={outputOverride}
                        disabled={disabled}
                        onChange={(e) => onOutputOverride(e.target.value)}
                    />
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Administrator/project policy',
                            'Política do administrador/projeto',
                        )}
                        : {outputPolicy.toLocaleString()}.{' '}
                        {t(
                            'Leave empty to use it. This changes only your next explicit requests and does not change spending limits.',
                            'Deixe vazio para usar esse valor. Isto vale somente para seus próximos envios explícitos e não altera limites de gasto.',
                        )}
                    </p>
                    {outputOverride !== '' &&
                        (!Number.isInteger(Number(outputOverride)) ||
                            Number(outputOverride) < 16 ||
                            Number(outputOverride) > outputPolicy) && (
                            <p
                                role="alert"
                                className="text-xs text-destructive"
                            >
                                {t(
                                    'Use an integer between 16 and the administrator/project limit.',
                                    'Use um número inteiro entre 16 e o limite do administrador/projeto.',
                                )}
                            </p>
                        )}
                </div>
                {choices.length === 1 && (
                    <p className="text-xs">
                        {t(
                            'No explicit controls reviewed for this exact model/API.',
                            'Sem controles explícitos revisados para este modelo/API exato.',
                        )}
                    </p>
                )}
                {notice && (
                    <p role="status" className="text-xs">
                        {notice}
                    </p>
                )}
                {error && (
                    <p role="alert" className="text-xs text-destructive">
                        {error}
                    </p>
                )}
            </DialogContent>
        </Dialog>
    );
}
