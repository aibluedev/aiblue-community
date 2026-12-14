import { useT } from '@/platform/i18n';
import { useRef, useState } from 'react';
import { Share2, Copy, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { api } from '@/ai/api';

type Preview = {
    title: string;
    allow_unlisted: boolean;
    messages: { id: string; role: string; content: string }[];
    shares: {
        id: string;
        url: string;
        audience: string;
        revoked_at: string | null;
        expires_at: string | null;
    }[];
};
export default function ShareConversation({
    endpoint,
}: {
    endpoint: string;
    pt: boolean;
}) {
    const translateUi = useT();
    const trigger = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(false),
        [preview, setPreview] = useState<Preview | null>(null),
        [selected, setSelected] = useState<string[]>([]),
        [audience, setAudience] = useState('restricted'),
        [recipients, setRecipients] = useState(''),
        [expiry, setExpiry] = useState(''),
        [reviewed, setReviewed] = useState(false),
        [busy, setBusy] = useState(false),
        [feedback, setFeedback] = useState('');
    const t = translateUi;
    async function load() {
        const data = await api<Preview>(endpoint);
        setPreview(data);
        return data;
    }
    async function start() {
        setOpen(true);
        setBusy(true);
        setFeedback('');
        setReviewed(false);
        try {
            const data = await load();
            setSelected(data.messages.map((m) => m.id));
        } catch {
            setFeedback(
                t(
                    'Sharing is unavailable for this conversation. Provider source restrictions or access permissions may apply.',
                    'Compartilhamento indisponível para esta conversa. Podem existir restrições de fontes do provedor ou de acesso.',
                ),
            );
        } finally {
            setBusy(false);
        }
    }
    async function create() {
        setBusy(true);
        try {
            await api(endpoint, {
                audience,
                recipients:
                    audience === 'restricted'
                        ? recipients
                              .split(',')
                              .map((s) => s.trim())
                              .filter(Boolean)
                        : [],
                expires_at: expiry ? new Date(expiry).toISOString() : null,
                message_ids: selected,
                reviewed,
            });
            await load();
            setFeedback(
                t(
                    'Snapshot created. Later messages are not shared.',
                    'Cópia criada. Novas mensagens não serão compartilhadas.',
                ),
            );
        } catch (e) {
            setFeedback(
                t('Could not share: ', 'Não foi possível compartilhar: ') +
                    (e as Error).message,
            );
        } finally {
            setBusy(false);
        }
    }
    return (
        <>
            <Button
                ref={trigger}
                variant="ghost"
                size="icon"
                aria-label={t('Share conversation', 'Compartilhar conversa')}
                title={t('Share conversation', 'Compartilhar conversa')}
                onClick={start}
            >
                <Share2 />
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent
                    onCloseAutoFocus={(e) => {
                        e.preventDefault();
                        trigger.current?.focus();
                    }}
                    className="max-h-[90dvh] overflow-y-auto sm:max-w-xl"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('Share conversation', 'Compartilhar conversa')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'Review the visible text for sensitive details. Only selected messages are copied; attachments, images, documents and private source access are excluded. No automatic sensitive-data removal is promised.',
                                'Revise o texto visível em busca de dados sensíveis. Apenas as mensagens selecionadas serão copiadas; anexos, imagens, documentos e acesso a fontes privadas ficam excluídos. Não há remoção automática garantida de dados sensíveis.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {preview && (
                        <>
                            <h3 className="font-medium">{preview.title}</h3>
                            <div className="max-h-56 space-y-3 overflow-auto rounded border p-3">
                                {preview.messages.map((m) => (
                                    <label key={m.id} className="block text-sm">
                                        <input
                                            type="checkbox"
                                            checked={selected.includes(m.id)}
                                            onChange={(e) => {
                                                setReviewed(false);
                                                setSelected(
                                                    e.target.checked
                                                        ? [...selected, m.id]
                                                        : selected.filter(
                                                              (id) =>
                                                                  id !== m.id,
                                                          ),
                                                );
                                            }}
                                        />{' '}
                                        <strong>
                                            {m.role === 'assistant'
                                                ? 'aiBlue'
                                                : t('User', 'Usuário')}
                                        </strong>
                                        <span className="block break-words whitespace-pre-wrap">
                                            {m.content}
                                        </span>
                                    </label>
                                ))}
                            </div>
                            <label className="space-y-1 text-sm">
                                {t('Access', 'Acesso')}
                                <select
                                    className="w-full rounded border bg-background p-2"
                                    value={audience}
                                    onChange={(e) =>
                                        setAudience(e.target.value)
                                    }
                                >
                                    <option value="restricted">
                                        {t(
                                            'Restricted · signed-in recipients',
                                            'Restrito · destinatários autenticados',
                                        )}
                                    </option>
                                    <option
                                        value="unlisted"
                                        disabled={!preview.allow_unlisted}
                                    >
                                        {t(
                                            'Unlisted · anyone with the link',
                                            'Não listado · qualquer pessoa com o link',
                                        )}
                                        {!preview.allow_unlisted
                                            ? t(
                                                  ' (disabled by workspace policy)',
                                                  ' (desativado pela política do workspace)',
                                              )
                                            : ''}
                                    </option>
                                </select>
                            </label>
                            {audience === 'restricted' ? (
                                <label className="text-sm">
                                    {t(
                                        'Authorized workspace recipients (emails, comma-separated)',
                                        'Destinatários autorizados do workspace (emails separados por vírgula)',
                                    )}
                                    <input
                                        className="w-full rounded border p-2"
                                        value={recipients}
                                        onChange={(e) =>
                                            setRecipients(e.target.value)
                                        }
                                    />
                                </label>
                            ) : (
                                <p className="text-warning text-sm">
                                    {t(
                                        'Anyone possessing this link can read the selected content, even without signing in.',
                                        'Qualquer pessoa com este link poderá ler o conteúdo selecionado, mesmo sem entrar.',
                                    )}
                                </p>
                            )}
                            <label className="text-sm">
                                {t('Expiry (optional)', 'Expiração (opcional)')}
                                <input
                                    className="block rounded border p-2"
                                    type="datetime-local"
                                    value={expiry}
                                    onChange={(e) => setExpiry(e.target.value)}
                                />
                            </label>
                            <label className="text-sm">
                                <input
                                    type="checkbox"
                                    checked={reviewed}
                                    onChange={(e) =>
                                        setReviewed(e.target.checked)
                                    }
                                />{' '}
                                {t(
                                    'I reviewed the preview and authorize this snapshot.',
                                    'Revisei a prévia e autorizo esta cópia.',
                                )}
                            </label>
                            <Button
                                disabled={busy || !reviewed || !selected.length}
                                onClick={create}
                            >
                                {t(
                                    'Create share link',
                                    'Criar link de compartilhamento',
                                )}
                            </Button>
                            <ul className="space-y-2">
                                {preview.shares.map((s) => (
                                    <li
                                        key={s.id}
                                        className="flex flex-wrap items-center gap-2 rounded border p-2 text-sm"
                                    >
                                        <span>
                                            {s.audience === 'unlisted'
                                                ? t('Unlisted', 'Não listado')
                                                : t(
                                                      'Restricted',
                                                      'Restrito',
                                                  )}{' '}
                                            ·{' '}
                                            {s.revoked_at
                                                ? t('Revoked', 'Revogado')
                                                : s.expires_at
                                                  ? new Date(
                                                        s.expires_at,
                                                    ).toLocaleString()
                                                  : t(
                                                        'No expiry',
                                                        'Sem expiração',
                                                    )}
                                        </span>
                                        {!s.revoked_at && (
                                            <>
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    aria-label={t(
                                                        'Copy share link',
                                                        'Copiar link',
                                                    )}
                                                    onClick={async () => {
                                                        try {
                                                            await navigator.clipboard.writeText(
                                                                s.url,
                                                            );
                                                            setFeedback(
                                                                t(
                                                                    'Link copied.',
                                                                    'Link copiado.',
                                                                ),
                                                            );
                                                        } catch {
                                                            setFeedback(
                                                                t(
                                                                    'Copy failed.',
                                                                    'Falha ao copiar.',
                                                                ),
                                                            );
                                                        }
                                                    }}
                                                >
                                                    <Copy />
                                                </Button>
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    disabled={busy}
                                                    aria-label={t(
                                                        'Revoke share',
                                                        'Revogar compartilhamento',
                                                    )}
                                                    onClick={async () => {
                                                        setBusy(true);
                                                        try {
                                                            await api(
                                                                `${endpoint}/${s.id}/revoke`,
                                                                {},
                                                            );
                                                            await load();
                                                            setFeedback(
                                                                t(
                                                                    'Share revoked.',
                                                                    'Compartilhamento revogado.',
                                                                ),
                                                            );
                                                        } catch {
                                                            setFeedback(
                                                                t(
                                                                    'Revocation failed.',
                                                                    'Falha ao revogar.',
                                                                ),
                                                            );
                                                        } finally {
                                                            setBusy(false);
                                                        }
                                                    }}
                                                >
                                                    <X />
                                                </Button>
                                            </>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                    <p role="status" className="text-sm">
                        {busy ? t('Working…', 'Processando…') : feedback}
                    </p>
                </DialogContent>
            </Dialog>
        </>
    );
}
