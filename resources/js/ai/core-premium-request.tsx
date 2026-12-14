import { useEffect, useState } from 'react';
import { api, base, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';

type Reply = {
    status:
        | 'none'
        | 'pairing_review'
        | 'pairing_required'
        | 'pending'
        | 'approved'
        | 'declined';
    pairing_url?: string;
};

export default function CorePremiumRequest({
    workspace,
}: {
    workspace: Workspace;
}) {
    const t = useT();
    const url = base(workspace) + '/core-rights/request';
    const [reply, setReply] = useState<Reply>();
    const [error, setError] = useState(false);
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        let active = true;
        api<Reply>(url)
            .then((value) => {
                if (active) setReply(value);
            })
            .catch(() => {
                if (active) setError(true);
            });
        return () => {
            active = false;
        };
    }, [url]);

    async function refresh(submit: boolean) {
        setBusy(true);
        setError(false);
        try {
            setReply(await api<Reply>(url, submit ? {} : undefined));
        } catch {
            setError(true);
        } finally {
            setBusy(false);
        }
    }

    const status = reply?.status;
    const messages = {
        none: t(
            'Ask aiBlue for a manual grant for this workspace. Core Auto is included.',
            'Solicite à aiBlue uma concessão manual para este workspace. O Core Auto está incluído.',
        ),
        pairing_required: t(
            'Confirm this installation in the official store, then send your request.',
            'Confirme a instalação na loja oficial e volte para enviar a solicitação.',
        ),
        pairing_review: t(
            'The central administrator must verify the installation. Try again after verification.',
            'A central precisa verificar a instalação. Tente novamente após a verificação.',
        ),
        pending: t('Under review by aiBlue.', 'Em análise pela aiBlue.'),
        approved: t(
            'Request approved. The next step is private delivery of the signed license and Core package by aiBlue. When both are available on this installation, select Verify and register host license below.',
            'Solicitação aprovada. A próxima etapa é a entrega privada da licença assinada e do pacote Core pela aiBlue. Quando os dois estiverem disponíveis nesta instalação, clique em Verificar e registrar licença do host abaixo.',
        ),
        declined: t(
            'The central administrator declined the request.',
            'A central recusou a solicitação.',
        ),
    };
    return (
        <section className="surface space-y-3 p-4">
            <h2>Core Premium</h2>
            <p role="status">
                {error
                    ? t(
                          'Could not check the official store. Try again.',
                          'Não foi possível consultar a loja oficial. Tente novamente.',
                      )
                    : status
                      ? messages[status]
                      : t('Checking status…', 'Consultando situação…')}
            </p>
            {status === 'pairing_required' && reply?.pairing_url && (
                <a
                    className="underline"
                    href={reply.pairing_url}
                    target="_blank"
                    rel="noreferrer"
                >
                    {t('Confirm installation', 'Confirmar instalação')}
                </a>
            )}
            {!error && (status === 'none' || status === 'pairing_required') ? (
                <Button disabled={busy} onClick={() => void refresh(true)}>
                    {t('Request Core Premium', 'Solicitar Core Premium')}
                </Button>
            ) : (
                <Button
                    variant="outline"
                    disabled={busy || (!reply && !error)}
                    onClick={() => void refresh(false)}
                >
                    {t('Check status', 'Consultar situação')}
                </Button>
            )}
        </section>
    );
}
