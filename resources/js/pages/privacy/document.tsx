import { Head, Link } from '@inertiajs/react';
import SafeMarkdown from '@/ai/markdown';
import { useT, useLocales, useLocale } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';
import type { LegalRevision } from '@/privacy/types';

export default function PublicLegal({
    document: d,
}: {
    document: LegalRevision;
}) {
    const t = useT();
    const locales = useLocales();
    const locale = useLocale();
    return (
        <PlatformLayout authMode publicMode>
            <Head title={d.title} />
            <article className="space-y-5">
                <h1 className="page-title" dir="auto">
                    {d.title}
                </h1>
                <p dir="auto" className="text-sm text-muted-foreground">
                    {t('Published version', 'Versão publicada')} {d.number} ·{' '}
                    {t('Content language', 'Idioma do conteúdo')}: {d.locale} ·{' '}
                    {t('Effective date', 'Vigência')}:{' '}
                    {new Intl.DateTimeFormat(locale, {
                        dateStyle: 'medium',
                    }).format(new Date(d.effective_at))}
                </p>
                {d.fallback && (
                    <p
                        dir="auto"
                        role="status"
                        className="rounded-lg border p-3 text-sm"
                    >
                        {t(
                            'Translation unavailable. The content below is in {locale}, not a translation into your interface language.',
                            'Tradução indisponível. O conteúdo abaixo está em {locale}; não é uma tradução para o idioma da interface.',
                            { locale: d.locale },
                        )}
                    </p>
                )}
                {d.source_changed && (
                    <p
                        dir="auto"
                        role="status"
                        className="rounded-lg border p-3 text-sm"
                    >
                        {t(
                            'The source version has changed. This translation awaits review.',
                            'A versão de origem mudou. Esta tradução aguarda revisão.',
                        )}
                    </p>
                )}
                <nav
                    aria-label={t('Document language', 'Idioma do documento')}
                    className="flex flex-wrap gap-3 text-sm"
                >
                    {locales.map((l) => (
                        <Link
                            key={l.locale}
                            className="underline"
                            href={`/legal/${d.kind}?document_locale=${encodeURIComponent(l.locale)}`}
                        >
                            {l.native_name}
                        </Link>
                    ))}
                </nav>
                <div lang={d.locale.replaceAll('_', '-')} dir="auto">
                    <SafeMarkdown>{d.content}</SafeMarkdown>
                </div>
                <p className="text-sm text-muted-foreground" dir="auto">
                    {d.change_summary}
                </p>
                <Link className="text-sm underline" href="/login">
                    {t('Sign in', 'Entrar')}
                </Link>
            </article>
        </PlatformLayout>
    );
}
