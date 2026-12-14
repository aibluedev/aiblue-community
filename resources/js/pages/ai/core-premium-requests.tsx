import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

type RequestRow = {
    id: string;
    tenant: string;
    workspace: string;
    installation: string;
    status: 'pending' | 'approved' | 'declined';
};
type Page = {
    data: RequestRow[];
    next_page_url: string | null;
    prev_page_url: string | null;
};

export default function CorePremiumRequests({ requests }: { requests: Page }) {
    const t = useT();
    const title = t('Core Premium requests', 'Solicitações de Core Premium');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    async function decide(id: string, status: 'approved' | 'declined') {
        setBusy(true);
        setError(false);
        try {
            await api(
                '/official-store/administration/core-premium-requests/' + id,
                { status },
            );
            router.reload({ only: ['requests'] });
        } catch {
            setError(true);
        } finally {
            setBusy(false);
        }
    }
    return (
        <PlatformLayout>
            <Head title={title} />
            <main className="page-shell mx-auto max-w-3xl space-y-4">
                <h1 className="page-title">{title}</h1>
                <a
                    className="underline"
                    href="/official-store/administration/grants"
                >
                    {t(
                        'Issue a license in Grants',
                        'Emitir licença em Concessões',
                    )}
                </a>
                {error && (
                    <p role="alert">
                        {t(
                            'Could not record this decision. Refresh the list.',
                            'Não foi possível registrar a decisão. Atualize a lista.',
                        )}
                    </p>
                )}
                {!requests.data.length && (
                    <p>
                        {t('No requests yet.', 'Nenhuma solicitação recebida.')}
                    </p>
                )}
                {requests.data.map((r) => (
                    <section key={r.id} className="surface space-y-2 p-4">
                        <p>
                            {t('Installation', 'Instalação')} · {r.installation}
                        </p>
                        <p>Tenant · {r.tenant}</p>
                        <p>Workspace · {r.workspace}</p>
                        {r.status === 'pending' ? (
                            <div className="flex gap-2">
                                <Button
                                    disabled={busy}
                                    onClick={() =>
                                        void decide(r.id, 'approved')
                                    }
                                >
                                    {t(
                                        'Approve request',
                                        'Aprovar solicitação',
                                    )}
                                </Button>
                                <Button
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() =>
                                        void decide(r.id, 'declined')
                                    }
                                >
                                    {t('Decline', 'Recusar')}
                                </Button>
                            </div>
                        ) : (
                            <p>
                                {r.status === 'approved'
                                    ? t('Approved', 'Aprovada')
                                    : t('Declined', 'Recusada')}
                            </p>
                        )}
                    </section>
                ))}
                <nav className="flex gap-4">
                    {requests.prev_page_url && (
                        <Link href={requests.prev_page_url}>
                            {t('Previous', 'Anterior')}
                        </Link>
                    )}
                    {requests.next_page_url && (
                        <Link href={requests.next_page_url}>
                            {t('Next', 'Próxima')}
                        </Link>
                    )}
                </nav>
            </main>
        </PlatformLayout>
    );
}
