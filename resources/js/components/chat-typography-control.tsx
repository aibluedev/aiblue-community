import { chatTextSize } from '@/ai/chat-typography';
import { useChatTypography } from '@/hooks/use-chat-typography';
import { useT } from '@/platform/i18n';
import { useId, useState } from 'react';

export default function ChatTypographyControl() {
    const t = useT();
    const { size, save, saving } = useChatTypography();
    const id = useId();
    const [failed, setFailed] = useState(false);

    return (
        <div className="space-y-2">
            <label htmlFor={id} className="block text-sm font-medium">
                {t('Chat text size', 'Tamanho do texto do chat')}
            </label>
            <select
                data-slot="select-trigger"
                id={id}
                value={size}
                disabled={saving}
                aria-busy={saving}
                aria-describedby={failed ? `${id}-error` : undefined}
                className="min-h-9 max-w-full rounded-md border border-input bg-background px-2 text-sm text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                onChange={(event) => {
                    setFailed(false);
                    void save(chatTextSize(event.target.value)).catch(() =>
                        setFailed(true),
                    );
                }}
            >
                <option value="compact">{t('Compact', 'Compacto')}</option>
                <option value="standard">{t('Standard', 'Padrão')}</option>
                <option value="large">{t('Large', 'Grande')}</option>
                <option value="extra-large">
                    {t('Extra Large', 'Muito grande')}
                </option>
            </select>
            {failed && (
                <p
                    id={`${id}-error`}
                    role="alert"
                    className="text-sm text-destructive"
                >
                    {t(
                        'Text size could not be saved. Try again.',
                        'Não foi possível salvar o tamanho do texto. Tente novamente.',
                    )}
                </p>
            )}
        </div>
    );
}
