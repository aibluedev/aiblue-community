import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { savePrivacyChoice } from './choice';
import { Button } from '@/components/ui/button';
import { useT } from '@/platform/i18n';
import type { PrivacyState, TermsPresentation } from './types';

export function LegalFooter() {
    const t = useT();
    const { legalLinks, termsPending } = usePage<{
        legalLinks?: {
            kind: string;
            title: string;
            locale: string;
            url: string;
        }[];
        termsPending?: boolean;
    }>().props;
    return (
        <footer
            aria-label={t('Legal and privacy', 'Jurídico e privacidade')}
            className="flex shrink-0 flex-wrap items-center justify-center gap-x-4 gap-y-2 border-t bg-background px-4 py-3 text-xs text-muted-foreground"
        >
            {(legalLinks ?? []).map((l) => (
                <Link
                    className="rounded-sm underline focus-visible:outline-2 focus-visible:outline-ring"
                    href={l.url}
                    key={l.kind}
                    dir="auto"
                >
                    {l.title} <span lang={l.locale}>({l.locale})</span>
                </Link>
            ))}
            <Link
                className="rounded-sm underline focus-visible:outline-2 focus-visible:outline-ring"
                href="/privacy/preferences"
            >
                {t('Cookie preferences', 'Preferências de cookies')}
            </Link>
            {termsPending && (
                <Link
                    className="font-medium underline"
                    href="/settings/privacy"
                >
                    {t('Review current Terms', 'Revisar Termos atuais')}
                </Link>
            )}
        </footer>
    );
}

export function CookieBanner() {
    const t = useT();
    const { privacy } = usePage<{ privacy?: PrivacyState }>().props;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    if (
        !privacy?.version ||
        !privacy.banner_enabled ||
        privacy.choice_current ||
        !Object.keys(privacy.purposes).length
    )
        return null;
    async function choose(action: 'accept' | 'reject') {
        if (busy || !privacy) return;
        setBusy(true);
        setError(false);
        try {
            await savePrivacyChoice(privacy.version, {}, action);
            router.reload({ only: ['privacy'] });
        } catch {
            setError(true);
        } finally {
            setBusy(false);
        }
    }
    return (
        <section
            role="region"
            aria-label={t('Cookie choices', 'Escolhas de cookies')}
            className="fixed inset-x-3 bottom-3 z-50 mx-auto max-w-2xl rounded-xl border bg-popover p-4 text-sm shadow-lg"
        >
            <h2 className="font-medium">
                {t('Your privacy choices', 'Suas escolhas de privacidade')}
            </h2>
            <p dir="auto" className="my-2">
                {t(
                    'Optional tracking stays off until you choose. Rejecting it does not prevent sign-in.',
                    'O rastreamento opcional fica desativado até sua escolha. Rejeitá-lo não impede o acesso.',
                )}
            </p>
            {privacy.inventory_review_required && (
                <p dir="auto" role="status" className="my-2">
                    {t(
                        'Tracking inventory changed. An administrator must review it; optional tracking is disabled.',
                        'O inventário de rastreamento mudou. Um administrador deve revisá-lo; o rastreamento opcional está desativado.',
                    )}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    disabled={busy || privacy.inventory_review_required}
                    onClick={() => choose('accept')}
                >
                    {t('Accept optional cookies', 'Aceitar cookies opcionais')}
                </Button>
                <Button
                    variant="outline"
                    disabled={busy}
                    onClick={() => choose('reject')}
                >
                    {t('Reject optional cookies', 'Rejeitar cookies opcionais')}
                </Button>
                <Button variant="outline" asChild>
                    <Link href="/privacy/preferences">
                        {t('Manage preferences', 'Gerenciar preferências')}
                    </Link>
                </Button>
            </div>
            {error && (
                <p dir="auto" role="alert" className="mt-2 text-destructive">
                    {t(
                        'Your choice could not be saved. Optional tracking remains off. Reload and try again.',
                        'Não foi possível salvar sua escolha. O rastreamento opcional permanece desativado. Recarregue e tente novamente.',
                    )}
                </p>
            )}
        </section>
    );
}

export function TermsField({
    value,
    onChange,
}: {
    value?: boolean;
    onChange?: (checked: boolean) => void;
}) {
    const t = useT();
    const { termsPresentation: terms } = usePage<{
        termsPresentation?: TermsPresentation;
    }>().props;
    useEffect(() => {
        onChange?.(false);
    }, [terms && !terms.unavailable ? terms.id : null]);
    if (!terms) return null;
    if (terms.unavailable)
        return (
            <p dir="auto" role="alert">
                {t(
                    'Required Terms are unavailable. Contact the installation administrator.',
                    'Os Termos obrigatórios estão indisponíveis. Contate o administrador da instalação.',
                )}
            </p>
        );
    return (
        <fieldset className="space-y-2 rounded-lg border p-3 text-sm">
            <input type="hidden" name="terms_proof" value={terms.proof} />
            <label className="flex items-start gap-2">
                <input
                    key={terms.id}
                    type="checkbox"
                    name="terms_accepted"
                    value="1"
                    required
                    checked={value}
                    onChange={
                        onChange ? (e) => onChange(e.target.checked) : undefined
                    }
                    className="mt-1 size-4"
                />
                <span>
                    {t(
                        'I accept the Terms shown',
                        'Aceito os Termos apresentados',
                    )}
                    :{' '}
                    <Link
                        href={terms.url}
                        target="_blank"
                        className="underline"
                        dir="auto"
                    >
                        {terms.title}
                    </Link>{' '}
                    · v{terms.number} · {terms.locale}
                </span>
            </label>
            <p dir="auto" className="text-muted-foreground">
                {t(
                    'This acceptance is separate from cookie choices, the Privacy Notice and marketing.',
                    'Este aceite é separado das escolhas de cookies, do Aviso de Privacidade e de marketing.',
                )}
            </p>
        </fieldset>
    );
}
