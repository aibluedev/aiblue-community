import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PlatformLayout from '@/platform/layout';
import { useLocale, useT } from '@/platform/i18n';

type Stats = {
    provided: number;
    total: number;
    missing: number;
    review: number;
    obsolete: number;
    invalid: number;
};
type Pack = {
    schema_version: 1;
    catalog_version: 1;
    locale: string;
    native_name: string;
    direction: 'ltr' | 'rtl';
    fallback: string | null;
    messages: Record<string, Record<string, string>>;
    source_hashes: Record<string, Record<string, string>>;
};
type Row = {
    namespace: string;
    key: string;
    source: string | null;
    value: string;
    state: string;
    issue: string | null;
};
type Catalog = {
    installed: {
        locale: string;
        native_name: string;
        direction: string;
        enabled: boolean;
        version?: string;
        draft_id?: string;
        published_id?: string;
        review_status?: string;
        report: Stats;
    }[];
    locale: string;
    metadata: Omit<Pack, 'messages' | 'source_hashes'>;
    lock_version: string | null;
    rows: Row[];
    total: number;
    page: number;
    pages: number;
    query: string;
    filter: string;
    report: Stats;
    versions: {
        id: string;
        number: number;
        action: string;
        created_by: number;
        created_at: string;
        operator_reviewed: boolean;
        restored_from: string | null;
    }[];
    history_page: number;
    history_pages: number;
    default_locale: string;
    default_version: string;
};
export default function Languages({ catalog: c }: { catalog: Catalog }) {
    const t = useT();
    const uiLocale = useLocale();
    const [query, setQuery] = useState(c.query),
        [filter, setFilter] = useState(c.filter);
    const [changes, setChanges] = useState<Record<string, string>>({});
    const [preview, setPreview] = useState<{
        pack: Pack;
        report: {
            missing: string[];
            obsolete: string[];
            review: string[];
            translated: number;
            total: number;
        };
    } | null>(null);
    const [file, setFile] = useState<File | null>(null),
        [busy, setBusy] = useState(false),
        [message, setMessage] = useState(''),
        [errors, setErrors] = useState<Record<string, string>>({});
    const [reviewed, setReviewed] = useState(false),
        [enabled, setEnabled] = useState(
            c.installed.find((l) => l.locale === c.locale)?.enabled ?? false,
        );
    const dirty = Object.keys(changes).length > 0;
    const writing = useRef(false);
    const leaveMessage = t(
        'You have unsaved translations. Leave without saving?',
        'Há traduções não salvas. Sair sem salvar?',
    );
    useEffect(() => {
        if (!dirty) return;
        const before = (event: BeforeUnloadEvent) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', before);
        const remove = router.on('before', () => {
            if (!writing.current && !window.confirm(leaveMessage)) return false;
        });
        return () => {
            window.removeEventListener('beforeunload', before);
            remove();
        };
    }, [dirty, leaveMessage]);
    const visit = (page = 1, historyPage = c.history_page) =>
        router.get(
            '/operator/languages',
            {
                catalog_locale: c.locale,
                q: query,
                filter,
                page,
                history_page: historyPage,
            },
            { preserveState: false, preserveScroll: true },
        );
    const write = (
        url: string,
        data: NonNullable<Parameters<typeof router.post>[1]>,
        method: 'post' | 'put' = 'post',
    ) => {
        if (busy) return;
        writing.current = true;
        setBusy(true);
        setErrors({});
        setMessage('');
        router[method](url, data, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: (page) => {
                const next = page.props.catalog as Catalog;
                setQuery(next.query);
                setFilter(next.filter);
                setChanges({});
                setReviewed(false);
                setMessage(
                    url.endsWith('/publish')
                        ? t(
                              'Language version published.',
                              'Versão do idioma publicada.',
                          )
                        : url.endsWith('/default')
                          ? t(
                                'Installation default language saved.',
                                'Idioma padrão da instalação salvo.',
                            )
                          : url.endsWith('/restore')
                            ? t(
                                  'Previous version restored as a draft. Publish separately.',
                                  'Versão anterior restaurada como rascunho. Publique separadamente.',
                              )
                            : t(
                                  'Language changes saved. Publication is a separate action.',
                                  'Alterações de idioma salvas. A publicação é uma ação separada.',
                              ),
                );
            },
            onFinish: () => {
                writing.current = false;
                setBusy(false);
            },
        });
    };
    const known: Record<string, string> = {
        language_pack_stale: t(
            'This language changed in another session. Your draft is preserved. Reload before saving again.',
            'Este idioma mudou em outra sessão. Seu rascunho foi preservado. Recarregue antes de salvar novamente.',
        ),
        language_pack_placeholders: t(
            'Keep the original placeholders exactly, including their case and number of occurrences.',
            'Preserve exatamente as variáveis do original, incluindo maiúsculas e quantidade de ocorrências.',
        ),
        language_pack_duplicate_key: t(
            'The JSON contains a repeated key. Correct it before importing.',
            'O JSON contém uma chave repetida. Corrija antes de importar.',
        ),
        language_pack_fallback_cycle: t(
            'Fallback languages must not form a cycle.',
            'Os idiomas de fallback não podem formar ciclos.',
        ),
        language_pack_fallback_missing: t(
            'Select a fallback language already installed.',
            'Selecione um idioma de fallback já instalado.',
        ),
        language_pack_review_required: t(
            'Review the provided text, source changes and missing entries before publishing.',
            'Revise os textos fornecidos, mudanças do original e entradas ausentes antes de publicar.',
        ),
        language_pack_default_must_remain_enabled: t(
            'English recovery and the installation default must remain enabled.',
            'O inglês de recuperação e o padrão da instalação devem permanecer habilitados.',
        ),
    };
    const stateLabels: Record<string, string> = {
        provided: t('Provided', 'Fornecida'),
        missing: t('Missing', 'Ausente'),
        review: t('Needs review', 'Requer revisão'),
        obsolete: t('Obsolete', 'Obsoleta'),
    };
    const actionLabels: Record<string, string> = {
        draft: t('Draft saved', 'Rascunho salvo'),
        imported_draft: t('Imported draft', 'Rascunho importado'),
        restored_draft: t('Restored draft', 'Rascunho restaurado'),
        published: t('Published', 'Publicada'),
    };
    const explain = (value: string) =>
        known[value] ??
        (value.startsWith('language_')
            ? t(
                  'The language pack is invalid or incompatible. Check its metadata, size, namespaces, placeholders and message syntax. No translation was published.',
                  'O pacote de idioma é inválido ou incompatível. Confira metadados, tamanho, namespaces, variáveis e sintaxe. Nenhuma tradução foi publicada.',
              )
            : value);
    return (
        <PlatformLayout>
            <Head
                title={t('Languages and Translations', 'Idiomas e traduções')}
            />
            <div className="reading-width space-y-6">
                <header>
                    <h1 className="page-title">
                        {t('Languages and Translations', 'Idiomas e traduções')}
                    </h1>
                    <p dir="auto" className="page-description">
                        {t(
                            'Maintain public interface text as versioned data. Never upload private documents, credentials or Core instructions.',
                            'Mantenha textos públicos da interface como dados versionados. Nunca envie documentos privados, credenciais ou instruções Core.',
                        )}
                    </p>
                </header>
                <p dir="auto" className="text-sm text-muted-foreground">
                    {t(
                        'Provided entries measure catalog coverage, not linguistic accuracy. Operator publication is not native-speaker review. Missing text falls back; authored project content is never translated automatically.',
                        'Entradas fornecidas medem cobertura, não precisão linguística. Publicação pelo operador não equivale a revisão por falante nativo. Textos ausentes usam fallback; conteúdo dos projetos não é traduzido automaticamente.',
                    )}
                </p>
                <section className="surface space-y-3 p-4">
                    <h2 className="font-medium">
                        {t('Installed languages', 'Idiomas instalados')}
                    </h2>
                    <ul className="grid gap-2 sm:grid-cols-2">
                        {c.installed.map((l) => (
                            <li key={l.locale}>
                                <Link
                                    href={`/operator/languages?catalog_locale=${encodeURIComponent(l.locale)}`}
                                    className={`block rounded-md border p-3 focus-visible:ring-2 focus-visible:ring-ring ${l.locale === c.locale ? 'bg-muted' : ''}`}
                                >
                                    <bdi>{l.native_name}</bdi> ·{' '}
                                    <bdi dir="ltr">{l.locale}</bdi> ·{' '}
                                    {l.direction.toUpperCase()}
                                    <span className="block text-sm">
                                        {l.enabled
                                            ? t('Enabled', 'Habilitado')
                                            : t(
                                                  'Draft / disabled',
                                                  'Rascunho / desabilitado',
                                              )}{' '}
                                        · {l.report.provided}/{l.report.total}{' '}
                                        {t('provided', 'fornecidas')} ·{' '}
                                        {l.report.review}{' '}
                                        {t('need review', 'requerem revisão')}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            write('/operator/languages/default', {
                                locale: new FormData(e.currentTarget).get(
                                    'locale',
                                ),
                                expected_version: c.default_version,
                            });
                        }}
                        className="flex flex-wrap items-end gap-3"
                    >
                        <div>
                            <Label htmlFor="default-language">
                                {t(
                                    'Installation default language',
                                    'Idioma padrão da instalação',
                                )}
                            </Label>
                            <select
                                id="default-language"
                                name="locale"
                                defaultValue={c.default_locale}
                                className="block h-10 rounded-md border bg-background px-3"
                            >
                                {c.installed
                                    .filter((l) => l.enabled)
                                    .map((l) => (
                                        <option key={l.locale} value={l.locale}>
                                            {l.native_name}
                                        </option>
                                    ))}
                            </select>
                        </div>
                        <Button variant="outline" disabled={busy}>
                            {t('Save default', 'Salvar padrão')}
                        </Button>
                    </form>
                </section>
                <section className="surface space-y-3 p-4">
                    <h2 className="font-medium">
                        {t(
                            'Import a JSON language pack',
                            'Importar pacote de idioma JSON',
                        )}
                    </h2>
                    <p dir="auto" className="text-sm text-muted-foreground">
                        {t(
                            'Preview first; imports merge into drafts and preserve existing translations when entries are absent or blank. Maximum 2 MiB. No executable templates or active HTML.',
                            'Confira a prévia; importações mesclam rascunhos e preservam traduções existentes quando entradas estão ausentes ou vazias. Máximo de 2 MiB. Sem templates executáveis ou HTML ativo.',
                        )}
                    </p>
                    <form
                        onSubmit={async (e) => {
                            e.preventDefault();
                            if (!file || busy) return;
                            setBusy(true);
                            setErrors({});
                            try {
                                const f = new FormData();
                                f.set('pack', file);
                                setPreview(
                                    await api('/operator/languages/preview', f),
                                );
                            } catch (e) {
                                setErrors({
                                    pack:
                                        e instanceof Error
                                            ? e.message
                                            : 'language_pack_invalid_json',
                                });
                            } finally {
                                setBusy(false);
                            }
                        }}
                        className="flex flex-wrap items-end gap-3"
                    >
                        <label className="block space-y-2">
                            <span>{t('JSON file', 'Arquivo JSON')}</span>
                            <input
                                type="file"
                                accept=".json,application/json"
                                required
                                disabled={busy}
                                className="block max-w-full"
                                onChange={(e) => {
                                    setFile(e.target.files?.[0] ?? null);
                                    setPreview(null);
                                }}
                            />
                        </label>
                        <Button variant="outline" disabled={busy || !file}>
                            {t('Preview import', 'Conferir importação')}
                        </Button>
                    </form>
                    {preview && (
                        <div className="space-y-3 border-t pt-3">
                            <p dir="auto">
                                <bdi>{preview.pack.native_name}</bdi> ·{' '}
                                <bdi dir="ltr">{preview.pack.locale}</bdi> ·{' '}
                                {preview.pack.direction.toUpperCase()}
                            </p>
                            <p dir="auto">
                                {preview.report.translated}/
                                {preview.report.total}{' '}
                                {t('provided', 'fornecidas')} ·{' '}
                                {preview.report.missing.length}{' '}
                                {t('missing', 'ausentes')} ·{' '}
                                {preview.report.review.length}{' '}
                                {t('need review', 'requerem revisão')} ·{' '}
                                {preview.report.obsolete.length}{' '}
                                {t('obsolete', 'obsoletas')}
                            </p>
                            <Button
                                disabled={busy}
                                onClick={async () => {
                                    if (busy) return;
                                    setBusy(true);
                                    try {
                                        await api(
                                            '/operator/languages/import',
                                            {
                                                raw: JSON.stringify(
                                                    preview.pack,
                                                ),
                                                expected_version:
                                                    c.installed.find(
                                                        (l) =>
                                                            l.locale ===
                                                            preview.pack.locale,
                                                    )?.version ?? null,
                                            },
                                        );
                                        router.get('/operator/languages', {
                                            catalog_locale: preview.pack.locale,
                                        });
                                    } catch (e) {
                                        setErrors({
                                            pack:
                                                e instanceof Error
                                                    ? e.message
                                                    : 'request_failed',
                                        });
                                    } finally {
                                        setBusy(false);
                                    }
                                }}
                            >
                                {t(
                                    'Save imported draft',
                                    'Salvar rascunho importado',
                                )}
                            </Button>
                        </div>
                    )}
                </section>
                {Object.entries(errors).map(([key, value]) => (
                    <p
                        dir="auto"
                        role="alert"
                        key={key}
                        className="status-message text-destructive"
                    >
                        {explain(value)}
                    </p>
                ))}
                {message && (
                    <p dir="auto" role="status" className="status-message">
                        {message}
                    </p>
                )}
                <section className="space-y-4">
                    <header className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="section-title">
                            <bdi>{c.metadata.native_name}</bdi>
                        </h2>
                        <div className="flex gap-4 text-sm">
                            <a
                                className="underline"
                                href={`/operator/languages/${c.locale}/export`}
                            >
                                {t('Export catalog', 'Exportar catálogo')}
                            </a>
                            <a
                                className="underline"
                                href={`/operator/languages/${c.locale}/export?missing=1`}
                            >
                                {t(
                                    'Export missing entries',
                                    'Exportar entradas ausentes',
                                )}
                            </a>
                        </div>
                    </header>
                    <p dir="auto" className="text-sm">
                        {t('Fallback', 'Fallback')}:{' '}
                        <bdi dir="ltr">{c.metadata.fallback ?? 'en'}</bdi> ·{' '}
                        {c.report.provided}/{c.report.total}{' '}
                        {t('provided', 'fornecidas')} · {c.report.missing}{' '}
                        {t('missing', 'ausentes')} · {c.report.review}{' '}
                        {t('need review', 'requerem revisão')} ·{' '}
                        {c.report.invalid}{' '}
                        {t(
                            'invalid after source changes',
                            'inválidas após mudanças do original',
                        )}
                    </p>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            visit();
                        }}
                        className="flex flex-wrap gap-3"
                    >
                        <Input
                            aria-label={t(
                                'Search namespace, key, source or translation',
                                'Buscar namespace, chave, original ou tradução',
                            )}
                            placeholder={t(
                                'Search namespace, key, source or translation',
                                'Buscar namespace, chave, original ou tradução',
                            )}
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            className="min-w-0 flex-1"
                        />
                        <select
                            className="h-10 rounded-md border bg-background px-3"
                            aria-label={t(
                                'Translation status',
                                'Estado da tradução',
                            )}
                            value={filter}
                            onChange={(e) => setFilter(e.target.value)}
                        >
                            {[
                                ['all', t('All entries', 'Todas as entradas')],
                                ['missing', t('Missing', 'Ausentes')],
                                ['review', t('Needs review', 'Requer revisão')],
                                ['obsolete', t('Obsolete', 'Obsoletas')],
                                ['provided', t('Provided', 'Fornecidas')],
                            ].map(([id, label]) => (
                                <option key={id} value={id}>
                                    {label}
                                </option>
                            ))}
                        </select>
                        <Button variant="outline">
                            {t('Search', 'Buscar')}
                        </Button>
                    </form>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            write(
                                `/operator/languages/${c.locale}/draft`,
                                {
                                    expected_version: c.lock_version,
                                    changes: c.rows
                                        .filter(
                                            (row) =>
                                                changes[
                                                    `${row.namespace}.${row.key}`
                                                ] !== undefined,
                                        )
                                        .map((row) => ({
                                            namespace: row.namespace,
                                            key: row.key,
                                            value: changes[
                                                `${row.namespace}.${row.key}`
                                            ],
                                        })),
                                },
                                'put',
                            );
                        }}
                        className="space-y-3"
                    >
                        {c.rows.map((row) => (
                            <div
                                key={`${row.namespace}.${row.key}`}
                                className="surface space-y-3 p-4"
                            >
                                <p
                                    dir="auto"
                                    className="text-xs break-all text-muted-foreground"
                                >
                                    <bdi dir="ltr">
                                        {row.namespace}.{row.key}
                                    </bdi>{' '}
                                    ·{' '}
                                    {stateLabels[row.state] ??
                                        t(
                                            'Unknown status',
                                            'Estado desconhecido',
                                        )}
                                </p>
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div>
                                        <p
                                            dir="auto"
                                            className="text-xs text-muted-foreground"
                                        >
                                            {t('Source text', 'Texto original')}
                                        </p>
                                        <p
                                            className="text-sm whitespace-pre-wrap"
                                            dir="auto"
                                        >
                                            {row.source ??
                                                t(
                                                    'Source entry removed; existing translation retained.',
                                                    'Entrada original removida; tradução existente preservada.',
                                                )}
                                        </p>
                                    </div>
                                    <label className="space-y-2">
                                        <span className="text-xs text-muted-foreground">
                                            {t(
                                                'Translation draft',
                                                'Rascunho da tradução',
                                            )}
                                        </span>
                                        <textarea
                                            aria-label={`${t('Translation', 'Tradução')}: ${row.namespace}.${row.key}`}
                                            dir="auto"
                                            maxLength={12000}
                                            disabled={
                                                row.state === 'obsolete' || busy
                                            }
                                            className="min-h-24 w-full rounded-md border bg-background p-3 text-sm"
                                            value={
                                                changes[
                                                    `${row.namespace}.${row.key}`
                                                ] ?? row.value
                                            }
                                            onChange={(e) =>
                                                setChanges({
                                                    ...changes,
                                                    [`${row.namespace}.${row.key}`]:
                                                        e.target.value,
                                                })
                                            }
                                        />
                                    </label>
                                </div>
                                {row.issue && (
                                    <p
                                        dir="auto"
                                        role="status"
                                        className="text-sm text-destructive"
                                    >
                                        {explain(row.issue)}
                                    </p>
                                )}
                            </div>
                        ))}
                        {c.rows.length === 0 && (
                            <p dir="auto">
                                {t(
                                    'No entries match this filter.',
                                    'Nenhuma entrada corresponde ao filtro.',
                                )}
                            </p>
                        )}
                        <Button disabled={busy}>
                            {t(
                                'Save draft / prepare publication',
                                'Salvar rascunho / preparar publicação',
                            )}
                        </Button>
                    </form>
                    <nav
                        aria-label={t('Catalog pages', 'Páginas do catálogo')}
                        className="flex items-center gap-3"
                    >
                        <Button
                            variant="outline"
                            disabled={
                                busy ||
                                c.page <= 1 ||
                                Object.keys(changes).length > 0
                            }
                            onClick={() => visit(c.page - 1)}
                        >
                            {t('Previous', 'Anterior')}
                        </Button>
                        <span>
                            {c.page}/{c.pages} · {c.total}
                        </span>
                        <Button
                            variant="outline"
                            disabled={
                                busy ||
                                c.page >= c.pages ||
                                Object.keys(changes).length > 0
                            }
                            onClick={() => visit(c.page + 1)}
                        >
                            {t('Next', 'Próxima')}
                        </Button>
                    </nav>
                </section>
                <section className="surface space-y-4 p-4">
                    <h2 className="font-medium">
                        {t('Publish / activate', 'Publicar / ativar')}
                    </h2>
                    <p dir="auto" className="text-sm">
                        {t(
                            'Publication is atomic. Other users see the previous published version until this explicit action. This does not certify translation accuracy.',
                            'A publicação é atômica. Outros usuários veem a versão publicada anterior até esta ação explícita. Isso não certifica a precisão da tradução.',
                        )}
                    </p>
                    <label className="flex items-start gap-3">
                        <input
                            type="checkbox"
                            checked={enabled}
                            onChange={(e) => setEnabled(e.target.checked)}
                        />
                        <span>
                            {t(
                                'Enable this language after publication',
                                'Habilitar este idioma após publicar',
                            )}
                        </span>
                    </label>
                    <label className="flex items-start gap-3">
                        <input
                            type="checkbox"
                            checked={reviewed}
                            onChange={(e) => setReviewed(e.target.checked)}
                        />
                        <span>
                            {t(
                                'I reviewed the text and source changes and acknowledge any missing translations and fallback.',
                                'Revisei os textos e mudanças do original e reconheço traduções ausentes e uso de fallback.',
                            )}
                        </span>
                    </label>
                    <Button
                        disabled={busy || dirty || !reviewed || !c.lock_version}
                        onClick={() =>
                            write(`/operator/languages/${c.locale}/publish`, {
                                expected_version: c.lock_version,
                                enabled,
                                reviewed,
                            })
                        }
                    >
                        {t(
                            'Publish language version',
                            'Publicar versão do idioma',
                        )}
                    </Button>
                </section>
                <section className="surface space-y-3 p-4">
                    <h2 className="font-medium">
                        {t('Version history', 'Histórico de versões')}
                    </h2>
                    <p dir="auto" className="text-sm text-muted-foreground">
                        {t(
                            'Restoration creates a new draft; it does not replace publication automatically. History is paginated; all recorded versions are retained.',
                            'A restauração cria um novo rascunho; não substitui a publicação automaticamente. O histórico é paginado; todas as versões registradas são preservadas.',
                        )}
                    </p>
                    <ul className="space-y-3">
                        {c.versions.map((v) => (
                            <li
                                key={v.id}
                                className="flex flex-wrap items-center gap-3 border-t pt-3"
                            >
                                <bdi dir="ltr" className="text-xs">
                                    {t('Version', 'Versão')} {v.number}
                                </bdi>
                                <span className="text-sm">
                                    {actionLabels[v.action] ??
                                        t(
                                            'Version recorded',
                                            'Versão registrada',
                                        )}{' '}
                                    · #{v.created_by} ·{' '}
                                    {new Date(v.created_at).toLocaleString(
                                        uiLocale,
                                    )}
                                </span>
                                <Button
                                    variant="outline"
                                    disabled={busy || dirty || !c.lock_version}
                                    onClick={() =>
                                        write(
                                            `/operator/languages/${c.locale}/versions/${v.id}/restore`,
                                            {
                                                expected_version:
                                                    c.lock_version,
                                            },
                                        )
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
                    <nav
                        aria-label={t(
                            'Version history pages',
                            'Páginas do histórico de versões',
                        )}
                        className="flex items-center gap-3"
                    >
                        <Button
                            variant="outline"
                            disabled={busy || dirty || c.history_page <= 1}
                            onClick={() => visit(c.page, c.history_page - 1)}
                        >
                            {t('Previous', 'Anterior')}
                        </Button>
                        <span>
                            {c.history_page}/{c.history_pages}
                        </span>
                        <Button
                            variant="outline"
                            disabled={
                                busy ||
                                dirty ||
                                c.history_page >= c.history_pages
                            }
                            onClick={() => visit(c.page, c.history_page + 1)}
                        >
                            {t('Next', 'Próxima')}
                        </Button>
                    </nav>
                </section>
            </div>
        </PlatformLayout>
    );
}
