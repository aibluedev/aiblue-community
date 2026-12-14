import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import SafeMarkdown from '@/ai/markdown';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PlatformLayout from '@/platform/layout';
import { useLocales, useT } from '@/platform/i18n';
import type { LegalRevision, PrivacyState } from '@/privacy/types';

type Configuration = {
    version: string;
    banner_enabled: boolean;
    purposes: string;
    require_terms: boolean;
    reaccept_existing: boolean;
    retention_days: number;
};
type Catalog = {
    kind: string;
    locale: string;
    version: string | null;
    draft: LegalRevision | null;
    published: LegalRevision | null;
    kinds: string[];
    sources: { id: string; title: string; number: number; locale: string }[];
    history: { data: LegalRevision[]; current_page: number; last_page: number };
};
const names: Record<string, [string, string]> = {
    privacy: ['Privacy Policy', 'Política de Privacidade'],
    terms: ['Terms and Conditions', 'Termos e Condições'],
    cookies: ['Cookie Policy', 'Política de Cookies'],
    contact: [
        'Privacy contact and rights requests',
        'Contato de privacidade e solicitações de direitos',
    ],
};
export default function LegalManagement({
    legal,
    privacyConfiguration,
}: {
    legal: Catalog;
    privacyConfiguration: {
        configuration: Configuration;
        available: PrivacyState['purposes'];
        necessary: PrivacyState['inventory'];
        inventory_review_required?: boolean;
    };
}) {
    const t = useT();
    const locales = useLocales();
    const draft = legal.draft;
    const editable =
        draft ??
        (legal.published?.locale === legal.locale ? legal.published : null);
    const { status, errors } = usePage<{
        status?: string;
        errors?: Record<string, string>;
    }>().props;
    const [preview, setPreview] = useState(false);
    const [review, setReview] = useState(false);
    const form = useForm({
        version: legal.version,
        title: editable?.title ?? '',
        content: editable?.content ?? '',
        change_summary: editable?.change_summary ?? '',
        effective_at: editable?.effective_at ?? new Date().toISOString(),
        source_revision: editable?.source_revision ?? (null as string | null),
    });
    const cfg = privacyConfiguration.configuration;
    const config = useForm({
        version: cfg.version,
        banner_enabled: cfg.banner_enabled,
        purposes: JSON.parse(cfg.purposes) as string[],
        require_terms: cfg.require_terms,
        reaccept_existing: cfg.reaccept_existing,
        retention_days: cfg.retention_days,
    });
    useEffect(() => {
        const next = {
            version: legal.version,
            title: editable?.title ?? '',
            content: editable?.content ?? '',
            change_summary: editable?.change_summary ?? '',
            effective_at: editable?.effective_at ?? new Date().toISOString(),
            source_revision: editable?.source_revision ?? null,
        };
        form.setDefaults(next);
        form.setData(next);
        setReview(false);
        setPreview(false);
    }, [legal.version, legal.kind, legal.locale, editable?.id]);
    useEffect(() => {
        config.setData({
            version: cfg.version,
            banner_enabled: cfg.banner_enabled,
            purposes: JSON.parse(cfg.purposes),
            require_terms: cfg.require_terms,
            reaccept_existing: cfg.reaccept_existing,
            retention_days: cfg.retention_days,
        });
    }, [cfg.version]);
    const path = `/operator/legal/${legal.kind}/${legal.locale}`;
    return (
        <PlatformLayout>
            <Head title={t('Legal and privacy', 'Jurídico e privacidade')} />
            <div className="max-w-4xl space-y-8">
                {status && (
                    <p
                        dir="auto"
                        role="status"
                        className="rounded-lg border p-3 text-sm"
                    >
                        {t(status)}
                    </p>
                )}
                {errors?.legal && (
                    <p
                        dir="auto"
                        role="alert"
                        className="rounded-lg border p-3 text-sm text-destructive"
                    >
                        {t(errors.legal)}
                    </p>
                )}
                <h1 className="page-title">
                    {t('Legal and privacy', 'Jurídico e privacidade')}
                </h1>
                <p dir="auto" className="text-sm text-muted-foreground">
                    {t(
                        'Installation-wide public documents. Supply your own approved identity, contact and wording. Publishing does not certify legal review.',
                        'Documentos públicos da instalação. Forneça identidade, contato e redação aprovados por você. Publicar não certifica revisão jurídica.',
                    )}
                </p>
                <nav
                    className="flex flex-wrap gap-3"
                    aria-label={t(
                        'Legal document type',
                        'Tipo de documento jurídico',
                    )}
                >
                    {legal.kinds.map((k) => (
                        <Link
                            key={k}
                            className="text-sm underline"
                            aria-current={k === legal.kind ? 'page' : undefined}
                            href={`/operator/legal?kind=${k}&document_locale=${legal.locale}`}
                        >
                            {t(...names[k])}
                        </Link>
                    ))}
                </nav>
                <label className="field-stack">
                    <span>{t('Document language', 'Idioma do documento')}</span>
                    <select
                        value={legal.locale}
                        onChange={(e) =>
                            router.get('/operator/legal', {
                                kind: legal.kind,
                                document_locale: e.target.value,
                            })
                        }
                        className="rounded border p-2"
                    >
                        {locales.map((l) => (
                            <option key={l.locale} value={l.locale}>
                                {l.native_name}
                            </option>
                        ))}
                    </select>
                </label>
                {legal.published && (
                    <p dir="auto" className="text-sm">
                        <Link className="underline" href={legal.published.url}>
                            {t(
                                'Open published document',
                                'Abrir documento publicado',
                            )}{' '}
                            · v{legal.published.number} ·{' '}
                            {legal.published.locale}
                        </Link>
                        {legal.published.source_changed && (
                            <span role="status">
                                {' '}
                                ·{' '}
                                {t(
                                    'Source changed; translation review required',
                                    'Origem alterada; tradução precisa de revisão',
                                )}
                            </span>
                        )}
                    </p>
                )}
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(path + '/draft');
                    }}
                >
                    <h2 className="font-medium">
                        {t('Private draft', 'Rascunho privado')}
                    </h2>
                    <label className="field-stack">
                        <Label htmlFor="legal-title">
                            {t('Title', 'Título')}
                        </Label>
                        <Input
                            id="legal-title"
                            dir="auto"
                            required
                            maxLength={160}
                            value={form.data.title}
                            onChange={(e) =>
                                form.setData('title', e.target.value)
                            }
                        />
                    </label>
                    <div className="field-stack">
                        <Label htmlFor="legal-content">
                            {t(
                                'Legal text (Markdown)',
                                'Texto jurídico (Markdown)',
                            )}
                        </Label>
                        <textarea
                            id="legal-content"
                            dir="auto"
                            className="min-h-72 w-full rounded-lg border p-3 font-mono text-sm"
                            maxLength={200000}
                            required
                            value={form.data.content}
                            onChange={(e) =>
                                form.setData('content', e.target.value)
                            }
                        />
                    </div>
                    <label className="field-stack">
                        <Label htmlFor="legal-summary">
                            {t('Change summary', 'Resumo da alteração')}
                        </Label>
                        <Input
                            id="legal-summary"
                            dir="auto"
                            required
                            maxLength={1000}
                            value={form.data.change_summary}
                            onChange={(e) =>
                                form.setData('change_summary', e.target.value)
                            }
                        />
                    </label>
                    <label className="field-stack">
                        <Label htmlFor="legal-effective">
                            {t(
                                'Effective date (ISO 8601 with timezone)',
                                'Vigência (ISO 8601 com fuso horário)',
                            )}
                        </Label>
                        <Input
                            id="legal-effective"
                            dir="ltr"
                            required
                            value={form.data.effective_at}
                            onChange={(e) =>
                                form.setData('effective_at', e.target.value)
                            }
                        />
                    </label>
                    <label className="field-stack">
                        <span>
                            {t(
                                'Translation source version (optional)',
                                'Versão de origem da tradução (opcional)',
                            )}
                        </span>
                        <select
                            className="rounded border p-2"
                            value={form.data.source_revision ?? ''}
                            onChange={(e) =>
                                form.setData(
                                    'source_revision',
                                    e.target.value || null,
                                )
                            }
                        >
                            <option value="">
                                {t(
                                    'Original authored content',
                                    'Conteúdo original de autoria própria',
                                )}
                            </option>
                            {legal.sources
                                .filter((s) => s.locale !== legal.locale)
                                .map((s) => (
                                    <option value={s.id} key={s.id}>
                                        {s.locale} · v{s.number} · {s.title}
                                    </option>
                                ))}
                        </select>
                    </label>
                    {Object.entries(form.errors).map(([key, message]) => (
                        <p
                            dir="auto"
                            key={key}
                            role="alert"
                            className="text-sm text-destructive"
                        >
                            {t(message)}
                        </p>
                    ))}
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={form.processing}>
                            {t('Save private draft', 'Salvar rascunho privado')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setPreview(!preview)}
                        >
                            {t('Preview', 'Prévia')}
                        </Button>
                    </div>
                    {preview && (
                        <section
                            aria-label={t(
                                'Draft preview',
                                'Prévia do rascunho',
                            )}
                            className="rounded-lg border p-4"
                            dir="auto"
                        >
                            <SafeMarkdown>{form.data.content}</SafeMarkdown>
                        </section>
                    )}
                </form>
                {draft && (
                    <section className="space-y-3 rounded-lg border p-4">
                        <label className="flex gap-2">
                            <input
                                type="checkbox"
                                checked={review}
                                onChange={(e) => setReview(e.target.checked)}
                                className="mt-1 size-4"
                            />
                            {t(
                                'I authorize publication of this saved wording, language and effective date.',
                                'Autorizo publicar esta redação, idioma e vigência salvos.',
                            )}
                        </label>
                        <Button
                            disabled={!review || form.isDirty}
                            onClick={() =>
                                router.post(path + '/publish', {
                                    version: legal.version,
                                    publication_confirmed: true,
                                })
                            }
                        >
                            {t(
                                'Publish saved draft',
                                'Publicar rascunho salvo',
                            )}
                        </Button>
                        <p dir="auto" className="text-xs text-muted-foreground">
                            {t(
                                'Save edits first. Future effective dates do not replace the current public version early.',
                                'Salve as alterações primeiro. Vigências futuras não substituem antecipadamente a versão pública atual.',
                            )}
                        </p>
                    </section>
                )}
                <details>
                    <summary>
                        {t(
                            'Version and audit history',
                            'Histórico de versões e auditoria',
                        )}
                    </summary>
                    <ul className="mt-3 space-y-3">
                        {legal.history.data.map((v) => (
                            <li
                                key={v.id}
                                className="rounded border p-3 text-sm"
                            >
                                <p dir="auto">
                                    v{v.number} · {v.action} · {v.created_at}
                                </p>
                                <p dir="auto">{v.change_summary}</p>
                                <p dir="auto">
                                    {t(
                                        'Author / publisher',
                                        'Autor / publicador',
                                    )}
                                    : {v.author_id} / {v.publisher_id ?? '—'}
                                </p>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={form.isDirty}
                                    onClick={() =>
                                        router.post(path + `/restore/${v.id}`, {
                                            version: legal.version,
                                        })
                                    }
                                >
                                    {t(
                                        'Restore as draft',
                                        'Restaurar como rascunho',
                                    )}
                                </Button>
                            </li>
                        ))}
                    </ul>
                    <div className="mt-3 flex gap-3">
                        {[
                            legal.history.current_page - 1,
                            legal.history.current_page + 1,
                        ]
                            .filter(
                                (p) => p >= 1 && p <= legal.history.last_page,
                            )
                            .map((p) => (
                                <Link
                                    key={p}
                                    className="underline"
                                    href={`/operator/legal?kind=${legal.kind}&document_locale=${legal.locale}&page=${p}`}
                                >
                                    {t('Page {page}', 'Página {page}', {
                                        page: p,
                                    })}
                                </Link>
                            ))}
                    </div>
                </details>
                {privacyConfiguration.inventory_review_required && (
                    <p dir="auto" role="alert">
                        {t(
                            'Tracking inventory changed. Review purposes and save this configuration before allowing optional tracking.',
                            'O inventário de rastreamento mudou. Revise as finalidades e salve a configuração antes de permitir rastreamento opcional.',
                        )}
                    </p>
                )}
                <form
                    className="space-y-4 border-t pt-6"
                    onSubmit={(e) => {
                        e.preventDefault();
                        config.post('/operator/legal/configuration');
                    }}
                >
                    <h2 className="font-medium">
                        {t(
                            'Consent and onboarding policy',
                            'Política de escolhas e cadastro',
                        )}
                    </h2>
                    {(
                        [
                            'banner_enabled',
                            'require_terms',
                            'reaccept_existing',
                        ] as const
                    ).map((k, i) => (
                        <label className="flex gap-2" key={k}>
                            <input
                                type="checkbox"
                                checked={config.data[k]}
                                onChange={(e) =>
                                    config.setData(k, e.target.checked)
                                }
                                className="mt-1 size-4"
                            />
                            {
                                [
                                    t(
                                        'Show optional-cookie banner',
                                        'Exibir aviso de cookies opcionais',
                                    ),
                                    t(
                                        'Require separate explicit Terms acceptance for new accounts',
                                        'Exigir aceite explícito separado dos Termos para novas contas',
                                    ),
                                    t(
                                        'Request current Terms acceptance from existing users',
                                        'Solicitar aceite dos Termos atuais aos usuários existentes',
                                    ),
                                ][i]
                            }
                        </label>
                    ))}
                    <p dir="auto" className="text-sm text-muted-foreground">
                        {t(
                            'Disabling the banner never enables tracking. Existing users are not marked as having accepted.',
                            'Desativar o aviso nunca habilita rastreamento. Usuários existentes não serão marcados como tendo aceitado.',
                        )}
                    </p>
                    <fieldset className="space-y-2">
                        <legend>
                            {t(
                                'Actual optional tracking purposes',
                                'Finalidades reais de rastreamento opcional',
                            )}
                        </legend>
                        {Object.entries(privacyConfiguration.available).map(
                            ([key, p]) => (
                                <label
                                    className="block rounded border p-3 text-sm"
                                    key={key}
                                >
                                    <span className="flex gap-2">
                                        <input
                                            type="checkbox"
                                            checked={config.data.purposes.includes(
                                                key,
                                            )}
                                            onChange={(e) =>
                                                config.setData(
                                                    'purposes',
                                                    e.target.checked
                                                        ? [
                                                              ...config.data
                                                                  .purposes,
                                                              key,
                                                          ]
                                                        : config.data.purposes.filter(
                                                              (v) => v !== key,
                                                          ),
                                                )
                                            }
                                        />
                                        {key}
                                    </span>
                                    <span dir="auto">
                                        {t(p.description)} · {t(p.provider)} ·{' '}
                                        {t(p.duration)}
                                    </span>
                                </label>
                            ),
                        )}
                    </fieldset>
                    <label className="field-stack">
                        <Label htmlFor="consent-retention">
                            {t(
                                'Browser choice retention (days, product setting)',
                                'Retenção das escolhas do navegador (dias, configuração do produto)',
                            )}
                        </Label>
                        <Input
                            id="consent-retention"
                            type="number"
                            min={1}
                            max={730}
                            required
                            value={config.data.retention_days}
                            onChange={(e) =>
                                config.setData(
                                    'retention_days',
                                    Number(e.target.value),
                                )
                            }
                        />
                    </label>
                    {Object.values(config.errors).map((m) => (
                        <p dir="auto" role="alert" key={m}>
                            {t(m)}
                        </p>
                    ))}
                    <Button disabled={config.processing}>
                        {t(
                            'Save privacy policy configuration',
                            'Salvar configuração de privacidade',
                        )}
                    </Button>
                </form>
            </div>
        </PlatformLayout>
    );
}
