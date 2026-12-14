import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import SafeMarkdown from '@/ai/markdown';
import { savePrivacyChoice } from '@/privacy/choice';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';
import type { PrivacyState, TermsPresentation } from '@/privacy/types';

export default function PrivacyPreferences({
    terms,
    acceptances,
}: {
    terms: TermsPresentation;
    acceptances: { revision_id: string; locale: string; created_at: string }[];
}) {
    const t = useT();
    const { privacy, termsPending, auth } = usePage<{
        privacy: PrivacyState;
        termsPending?: boolean;
        auth?: { user?: { id: number } | null };
    }>().props;
    const [choices, setChoices] = useState(privacy.choices);
    const [busy, setBusy] = useState(false);
    const [status, setStatus] = useState('');
    const [accepted, setAccepted] = useState(false);
    const [termsBusy, setTermsBusy] = useState(false);
    const [termsFailed, setTermsFailed] = useState(false);
    useEffect(() => setChoices(privacy.choices), [privacy]);
    async function choose(action: 'accept' | 'reject' | 'custom' | 'withdraw') {
        if (busy) return;
        setBusy(true);
        setStatus('');
        try {
            const result = await savePrivacyChoice(
                privacy.version,
                choices,
                action,
            );
            setChoices(result.privacy.choices);
            setStatus('saved');
            router.reload({ only: ['privacy'] });
        } catch {
            setStatus('failed');
        } finally {
            setBusy(false);
        }
    }
    return (
        <PlatformLayout authMode>
            <Head
                title={t(
                    'Privacy and preferences',
                    'Privacidade e preferências',
                )}
            />
            <div className="space-y-6">
                <h1 className="page-title">
                    {t('Privacy and preferences', 'Privacidade e preferências')}
                </h1>
                <p dir="auto" className="text-sm text-muted-foreground">
                    {t(
                        'Choices apply to this browser only. Anonymous choices are not merged into your account or other devices.',
                        'As escolhas valem somente para este navegador. Escolhas anônimas não são mescladas à conta ou a outros dispositivos.',
                    )}
                </p>
                <section
                    className="space-y-4"
                    aria-label={t(
                        'Cookie preferences',
                        'Preferências de cookies',
                    )}
                >
                    <p dir="auto">
                        {t(
                            'Necessary security and requested application functions remain available.',
                            'A segurança necessária e as funções solicitadas do aplicativo permanecem disponíveis.',
                        )}
                    </p>
                    {!Object.keys(privacy.purposes).length && (
                        <p dir="auto" role="status">
                            {t(
                                'Only necessary and user-requested functions are currently configured. No optional tracking purpose is enabled.',
                                'Somente funções necessárias e solicitadas pelo usuário estão configuradas. Nenhuma finalidade de rastreamento opcional está habilitada.',
                            )}
                        </p>
                    )}
                    {Object.entries(privacy.purposes).map(([key, p]) => (
                        <label
                            className="block space-y-2 rounded-lg border p-3"
                            key={key}
                        >
                            <span className="flex gap-2">
                                <input
                                    type="checkbox"
                                    checked={choices[key] ?? false}
                                    onChange={(e) =>
                                        setChoices({
                                            ...choices,
                                            [key]: e.target.checked,
                                        })
                                    }
                                    className="size-4"
                                />
                                <span>
                                    {key === 'affiliates'
                                        ? t(
                                              'Affiliate attribution',
                                              'Atribuição de afiliados',
                                          )
                                        : key}
                                </span>
                            </span>
                            <span
                                className="block text-sm text-muted-foreground"
                                dir="auto"
                            >
                                {t(p.description)} {t(p.provider)} ·{' '}
                                {t(p.duration)}
                            </span>
                        </label>
                    ))}
                    {privacy.version &&
                        Object.keys(privacy.purposes).length > 0 && (
                            <div className="flex flex-wrap gap-2">
                                {(
                                    [
                                        'accept',
                                        'reject',
                                        'custom',
                                        'withdraw',
                                    ] as const
                                ).map((action, i) => (
                                    <Button
                                        key={action}
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => choose(action)}
                                    >
                                        {
                                            [
                                                t(
                                                    'Accept optional cookies',
                                                    'Aceitar cookies opcionais',
                                                ),
                                                t(
                                                    'Reject optional cookies',
                                                    'Rejeitar cookies opcionais',
                                                ),
                                                t(
                                                    'Save preferences',
                                                    'Salvar preferências',
                                                ),
                                                t(
                                                    'Withdraw optional consent',
                                                    'Retirar consentimento opcional',
                                                ),
                                            ][i]
                                        }
                                    </Button>
                                ))}
                            </div>
                        )}
                    {privacy.version &&
                        !Object.keys(privacy.purposes).length &&
                        privacy.last_choice_at && (
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => choose('withdraw')}
                            >
                                {t(
                                    'Remove prior optional choices',
                                    'Remover escolhas opcionais anteriores',
                                )}
                            </Button>
                        )}
                    {status && (
                        <p dir="auto" role="status">
                            {status === 'saved'
                                ? t(
                                      'Privacy choice saved. Future controlled tracking follows this choice.',
                                      'Escolha salva. O rastreamento controlado futuro seguirá esta escolha.',
                                  )
                                : t(
                                      'Choice could not be saved. Reload; optional tracking remains disabled without a current valid choice.',
                                      'Não foi possível salvar. Recarregue; o rastreamento opcional fica desativado sem uma escolha atual válida.',
                                  )}
                        </p>
                    )}
                    <details>
                        <summary>
                            {t(
                                'Cookie and storage inventory',
                                'Inventário de cookies e armazenamento',
                            )}
                        </summary>
                        <ul className="mt-3 space-y-3 text-sm">
                            {privacy.inventory.map((item) => (
                                <li
                                    key={item.identifier}
                                    className="rounded border p-3 break-words"
                                    dir="auto"
                                >
                                    <strong>{item.identifier}</strong>
                                    <p dir="auto">{t(item.purpose)}</p>
                                    <p dir="auto">
                                        {t(item.duration)} · {item.category} ·{' '}
                                        {item.party}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </details>
                </section>
                {terms && !terms.unavailable && (
                    <section className="space-y-3 border-t pt-4">
                        <h2 className="font-medium">
                            {t('Current Terms', 'Termos atuais')} · v
                            {terms.number} · {terms.locale}
                        </h2>
                        <div dir="auto" lang={terms.locale}>
                            <SafeMarkdown>{terms.content}</SafeMarkdown>
                        </div>
                        {!auth?.user ? (
                            <p dir="auto">
                                {t(
                                    'Sign in to record acceptance of the Terms.',
                                    'Entre para registrar o aceite dos Termos.',
                                )}{' '}
                                <Link className="underline" href="/login">
                                    {t('Sign in', 'Entrar')}
                                </Link>
                            </p>
                        ) : termsPending === false ? (
                            <p dir="auto" role="status">
                                {t(
                                    'Terms version acceptance recorded. Cookie and marketing choices are separate.',
                                    'Aceite desta versão dos Termos registrado. Escolhas de cookies e marketing são separadas.',
                                )}
                            </p>
                        ) : (
                            <>
                                <label className="flex items-start gap-2">
                                    <input
                                        type="checkbox"
                                        checked={accepted}
                                        onChange={(e) =>
                                            setAccepted(e.target.checked)
                                        }
                                        className="mt-1 size-4"
                                    />
                                    {t(
                                        'I accept this exact Terms version',
                                        'Aceito esta versão exata dos Termos',
                                    )}
                                </label>
                                <Button
                                    disabled={!accepted || termsBusy}
                                    onClick={() => {
                                        if (termsBusy) return;
                                        setTermsBusy(true);
                                        setTermsFailed(false);
                                        router.post(
                                            '/settings/privacy/terms',
                                            {
                                                terms_proof: terms.proof,
                                                terms_accepted: true,
                                            },
                                            {
                                                onSuccess: () =>
                                                    setAccepted(false),
                                                onError: () =>
                                                    setTermsFailed(true),
                                                onHttpException: () => {
                                                    setTermsFailed(true);
                                                    return false;
                                                },
                                                onNetworkError: () => {
                                                    setTermsFailed(true);
                                                    return false;
                                                },
                                                onFinish: () =>
                                                    setTermsBusy(false),
                                            },
                                        );
                                    }}
                                >
                                    {t(
                                        'Record Terms acceptance',
                                        'Registrar aceite dos Termos',
                                    )}
                                </Button>
                                {termsFailed && (
                                    <p dir="auto" role="alert">
                                        {t(
                                            'Could not record acceptance. Reload and review the current Terms before trying again.',
                                            'Não foi possível registrar o aceite. Recarregue e revise os Termos atuais antes de tentar novamente.',
                                        )}
                                    </p>
                                )}
                                <p
                                    dir="auto"
                                    className="text-sm text-muted-foreground"
                                >
                                    {t(
                                        'Cookie choices and marketing are separate.',
                                        'Escolhas de cookies e marketing são separados.',
                                    )}
                                </p>
                            </>
                        )}
                    </section>
                )}
                {terms?.unavailable && (
                    <p dir="auto" role="alert">
                        {t(
                            'Required Terms are unavailable. Ask the installation administrator to publish them.',
                            'Os Termos obrigatórios estão indisponíveis. Peça ao administrador da instalação para publicá-los.',
                        )}
                    </p>
                )}
                {acceptances.length > 0 && (
                    <details>
                        <summary>
                            {t(
                                'My Terms acceptance history',
                                'Meu histórico de aceite dos Termos',
                            )}
                        </summary>
                        <ul className="space-y-2 text-sm">
                            {acceptances.map((a) => (
                                <li key={a.revision_id} dir="auto">
                                    {a.locale} · {a.created_at} ·{' '}
                                    {a.revision_id}
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
            </div>
        </PlatformLayout>
    );
}
