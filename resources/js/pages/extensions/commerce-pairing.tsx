import { Head } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

export default function CommercePairing() {
    const t = useT();
    const [enrollmentId] = useState(() =>
        typeof window === 'undefined' ? '' : window.location.hash.slice(1),
    );
    const [state, setState] = useState<
        'ready' | 'confirming' | 'verified' | 'failed'
    >('ready');
    useEffect(() => {
        if (window.location.hash) {
            window.history.replaceState(
                window.history.state,
                '',
                window.location.pathname + window.location.search,
            );
        }
    }, []);
    const valid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(
        enrollmentId,
    );
    const title = t(
        'Connect Community installation',
        'Conectar instalação Community',
    );
    const confirm = () => {
        setState('confirming');
        void api<{ status: string }>('/official-store/community-enroll', {
            enrollment_id: enrollmentId,
        })
            .then(({ status }) =>
                setState(status === 'verified' ? 'verified' : 'failed'),
            )
            .catch(() => setState('failed'));
    };

    return (
        <PlatformLayout>
            <Head title={title}>
                <meta name="robots" content="noindex, nofollow" />
                <meta name="referrer" content="no-referrer" />
            </Head>
            <section className="reading-width space-y-4 px-4 py-8">
                <h1 className="page-title">{title}</h1>
                {valid ? (
                    <>
                        <p>
                            {t(
                                'Confirm that you started registration in Extensions on the installation you want to connect.',
                                'Confirme se você iniciou o cadastro em Extensões na instalação que deseja conectar.',
                            )}
                        </p>
                        <Button
                            disabled={
                                state === 'confirming' || state === 'verified'
                            }
                            onClick={confirm}
                        >
                            {t('Confirm installation', 'Confirmar instalação')}
                        </Button>
                    </>
                ) : (
                    <p>
                        {t(
                            'Open the verification link again from Extensions in Community.',
                            'Abra novamente o link de verificação em Extensões na Community.',
                        )}
                    </p>
                )}
                <p role="status">
                    {state === 'confirming' &&
                        t(
                            'Confirming installation…',
                            'Confirmando instalação…',
                        )}
                    {state === 'verified' &&
                        t(
                            'Installation verified. Go back to Extensions in Community and check registration to load the offers.',
                            'Instalação verificada. Volte a Extensões na Community e consulte o cadastro para carregar as ofertas.',
                        )}
                    {state === 'failed' &&
                        t(
                            'Could not confirm the installation. Open the verification link again from Community.',
                            'Não foi possível confirmar a instalação. Abra novamente o link de verificação na Community.',
                        )}
                </p>
            </section>
        </PlatformLayout>
    );
}
