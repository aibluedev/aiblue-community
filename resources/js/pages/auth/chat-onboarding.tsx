import { Form, Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import OnboardingGuide from '@/components/onboarding-guide';
import { useT } from '@/platform/i18n';
import AuthSimpleLayout from '@/layouts/auth/auth-simple-layout';

type StarterState =
    | 'ready'
    | 'mfa_required'
    | 'access_required'
    | 'setup_required'
    | 'service_unavailable'
    | 'enrolled';
export default function ChatOnboarding({
    state,
    can_enroll = false,
    next_url,
    plan,
    credits,
    models = [],
}: {
    state: StarterState;
    reason?: string | null;
    can_enroll?: boolean;
    next_url?: string | null;
    plan?: { id: string; name: string; version: number } | null;
    credits?: number | null;
    models?: { provider: string; id: string }[];
}) {
    const t = useT();
    return (
        <AuthSimpleLayout>
            <Head title={t('Start chatting', 'Começar no Chat')} />
            <section className="min-w-0 space-y-5 break-words [&_[data-slot=button]]:h-auto [&_[data-slot=button]]:min-h-11 [&_[data-slot=button]]:max-w-full [&_[data-slot=button]]:text-center [&_[data-slot=button]]:whitespace-normal">
                <h1 className="page-title">
                    {t('Start chatting', 'Começar no Chat')}
                </h1>
                {state === 'mfa_required' ? (
                    <>
                        <p>
                            {t(
                                'Your email is verified and the starter offer is ready. Set up two-factor authentication to complete your protected Chat access.',
                                'Seu e-mail foi confirmado e a oferta inicial está pronta. Configure a autenticação em duas etapas para concluir seu acesso protegido ao Chat.',
                            )}
                        </p>
                        <Button asChild>
                            <Link href="/settings/security">
                                {t(
                                    'Set up two-factor authentication',
                                    'Configurar autenticação em duas etapas',
                                )}
                            </Link>
                        </Button>
                    </>
                ) : state === 'ready' && can_enroll ? (
                    <Form
                        action="/chat/onboarding"
                        method="post"
                        className="space-y-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <p>
                                    {t(
                                        'Your starter offer is ready. Open Chat with the bounded allowance provided by this installation.',
                                        'Sua oferta inicial está pronta. Abra o Chat com a franquia limitada oferecida por esta instalação.',
                                    )}
                                </p>
                                {plan && (
                                    <p className="text-sm">
                                        {t('Plan', 'Plano')}: {plan.name} ·{' '}
                                        {t(
                                            'Starter credits',
                                            'Créditos iniciais',
                                        )}
                                        : {credits}
                                    </p>
                                )}
                                {models.length > 0 && (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'Available models',
                                            'Modelos disponíveis',
                                        )}
                                        :{' '}
                                        {models
                                            .map(
                                                (model) =>
                                                    model.provider +
                                                    ':' +
                                                    model.id,
                                            )
                                            .join(', ')}
                                    </p>
                                )}
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'Credits are not a fixed number of messages. Usage depends on the selected model, tokens and configured rates. Opening Chat does not send a model request.',
                                        'Créditos não equivalem a uma quantidade fixa de mensagens. O uso depende do modelo, dos tokens e das tarifas configuradas. Abrir o Chat não envia uma solicitação ao modelo.',
                                    )}
                                </p>
                                {errors.starter_project && (
                                    <p
                                        role="alert"
                                        className="text-destructive"
                                    >
                                        {errors.starter_project}
                                    </p>
                                )}
                                <Button
                                    disabled={processing}
                                    aria-busy={processing}
                                >
                                    {t('Open Chat', 'Abrir o Chat')}
                                </Button>
                            </>
                        )}
                    </Form>
                ) : state === 'enrolled' && next_url ? (
                    <Button asChild>
                        <Link href={next_url}>
                            {t('Continue to Chat', 'Continuar para o Chat')}
                        </Link>
                    </Button>
                ) : state === 'setup_required' ||
                  state === 'service_unavailable' ? (
                    <>
                        <p role="status">
                            {state === 'setup_required'
                                ? t(
                                      'Your account is ready. This installation has not enabled a starter Chat offer yet. Your account remains available while setup is completed.',
                                      'Sua conta está pronta. Esta instalação ainda não habilitou uma oferta inicial de Chat. Sua conta permanece disponível enquanto a configuração é concluída.',
                                  )
                                : t(
                                      'Starter Chat is temporarily unavailable. Your account is preserved and no credits have been granted or charged by this check. Check availability again shortly.',
                                      'O Chat inicial está temporariamente indisponível. Sua conta foi preservada e esta verificação não concedeu nem debitou créditos. Confira a disponibilidade novamente em breve.',
                                  )}
                        </p>
                        <div className="flex flex-wrap gap-3">
                            <Button asChild>
                                <Link href="/chat/onboarding">
                                    {t(
                                        'Check Chat availability',
                                        'Verificar disponibilidade do Chat',
                                    )}
                                </Link>
                            </Button>
                            <Button asChild variant="outline">
                                <Link href="/settings/profile">
                                    {t('View my account', 'Ver minha conta')}
                                </Link>
                            </Button>
                        </div>
                    </>
                ) : (
                    <>
                        <p>
                            {t(
                                'This account does not currently have authorized Chat access. Existing invitations and approval policies still apply; no private project is assigned automatically.',
                                'Esta conta ainda não possui acesso autorizado ao Chat. As políticas de convite e aprovação continuam valendo; nenhum projeto privado é atribuído automaticamente.',
                            )}
                        </p>
                        <Button asChild variant="outline">
                            <Link href="/settings/profile">
                                {t('View my account', 'Ver minha conta')}
                            </Link>
                        </Button>
                    </>
                )}
                <OnboardingGuide audience="user" />
            </section>
        </AuthSimpleLayout>
    );
}
