import { useLocale, useT } from '@/platform/i18n';
import { router } from '@inertiajs/react';
import { Globe, LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import { api, humanError } from './api';
import { websiteError } from './website-errors';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type PageReceipt = {
    page_key: string;
    url: string;
    effective_url: string;
    title: string;
    characters: number;
    retrieved_at: string;
};
type Manifest = {
    status: string;
    pages: PageReceipt[];
    failures: { reason: string; url?: string }[];
    scope: { mode: string; pages: number; depth: number; path_prefix: string };
};
export type WebsiteSource = {
    id: string;
    url: string;
    version: string;
    status: string;
    enabled: boolean;
    removed: boolean;
    configuration: {
        mode: string;
        pages: number;
        depth: number;
        path_prefix: string;
    };
    can_refresh: boolean;
    pending_version: string | null;
    current_version: string | null;
    last_success: Manifest | null;
    last_attempt: Manifest | null;
    last_error: { reason: string; last_good_preserved: boolean } | null;
    indexed_pending_pages: number;
};
export type WebsiteLimits = {
    sources: number;
    pages: number;
    depth: number;
    page_bytes: number;
    crawl_bytes: number;
    text_characters: number;
    network_seconds: number;
};

function status(value: string, t: (en: string, br?: string) => string): string {
    const labels: Record<string, [string, string]> = {
        preview: ['Choose pages to publish', 'Escolha páginas para publicar'],
        publishing: [
            'Publishing selected pages',
            'Publicando páginas selecionadas',
        ],
        publishing_claimed: [
            'Preparing selected pages',
            'Preparando páginas selecionadas',
        ],
        queued: ['Queued', 'Na fila'],
        fetching: [
            'Fetching selected public pages',
            'Lendo páginas públicas selecionadas',
        ],
        indexing: ['Indexing extracted text', 'Indexando texto extraído'],
        ready: ['Available for retrieval', 'Disponível para consulta'],
        partial: ['Partial website coverage', 'Cobertura parcial do site'],
        failed: ['Update failed', 'Atualização falhou'],
        disabled: ['Disabled', 'Desativado'],
        not_prepared: [
            'Not prepared; refresh to fetch',
            'Não preparado; atualize a fonte para obter o conteúdo',
        ],
    };
    return labels[value]
        ? t(labels[value][0], labels[value][1])
        : t('Status unavailable', 'Estado indisponível');
}

export default function WebsiteSources({
    path,
    sites,
    limits,
    canManage,
}: {
    path: string;
    sites: WebsiteSource[];
    limits: WebsiteLimits;
    canManage: boolean;
    pt: boolean;
}) {
    const uiLocale = useLocale();
    const translateUi = useT();
    const t = translateUi;
    const explain = (code: string) =>
        code.startsWith('source_')
            ? translateUi(humanError(code, false), humanError(code, true))
            : translateUi(websiteError(code, false), websiteError(code, true));
    const actionLabels: Record<string, string> = {
        refresh: t('Refresh source', 'Atualizar fonte'),
        disable: t('Disable', 'Desativar'),
        enable: t('Enable', 'Habilitar'),
        remove: t('Move to trash', 'Mover para lixeira'),
        restore: t('Restore', 'Restaurar'),
    };
    const [url, setUrl] = useState(''),
        [mode, setMode] = useState('single'),
        [pages, setPages] = useState(1),
        [depth, setDepth] = useState(0),
        [prefix, setPrefix] = useState('/'),
        [ack, setAck] = useState(false),
        [busy, setBusy] = useState(false),
        [error, setError] = useState(''),
        [notice, setNotice] = useState('');
    const [selected, setSelected] = useState<Record<string, string[]>>({});
    const send = async (data: Record<string, unknown>) => {
        if (busy) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await api(`${path}/websites`, {
                ...data,
                request_id: crypto.randomUUID(),
            });
            if (data.action === 'add') {
                setUrl('');
                setAck(false);
            }
            setNotice('updated');
            router.reload({ only: ['websites', 'sources'] });
        } catch (e) {
            setError(explain((e as Error).message));
        } finally {
            setBusy(false);
        }
    };
    return (
        <section className="surface space-y-5 p-5" aria-busy={busy}>
            <header className="space-y-2">
                <h2 className="flex items-center gap-2 font-medium">
                    <Globe className="size-4" aria-hidden="true" />
                    {t('Website knowledge', 'Conhecimento de sites')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Public-page text shared with authorized project members. It stays untrusted evidence, separate from instructions and approved memory.',
                        'Texto de páginas públicas compartilhado com os membros autorizados do projeto. Continua sendo evidência não confiável, separada das instruções e da memória aprovada.',
                    )}
                </p>
            </header>
            <p className="text-xs text-muted-foreground">
                {t(
                    `Limits: ${limits.sources} websites; ${limits.pages} pages/crawl; depth ${limits.depth}; ${limits.page_bytes / 1048576} MiB/page; ${limits.crawl_bytes / 1048576} MiB/crawl; ${limits.text_characters.toLocaleString('en')} characters; ${limits.network_seconds}s network window. Robots/access restrictions apply. No authentication or JavaScript rendering.`,
                    `Limites: ${limits.sources} sites; ${limits.pages} páginas por coleta; profundidade ${limits.depth}; ${limits.page_bytes / 1048576} MiB/página; ${limits.crawl_bytes / 1048576} MiB/coleta; ${limits.text_characters.toLocaleString('pt-BR')} caracteres; janela de rede de ${limits.network_seconds}s. Restrições robots/acesso se aplicam. Sem autenticação ou execução de JavaScript.`,
                )}
            </p>
            {canManage && (
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        void send({
                            action: 'add',
                            url,
                            mode,
                            pages,
                            depth,
                            path_prefix: prefix,
                            acknowledged: ack,
                        });
                    }}
                >
                    <div className="space-y-2">
                        <Label htmlFor="website-url">
                            {t('Public website URL', 'URL pública do site')}
                        </Label>
                        <Input
                            id="website-url"
                            type="url"
                            value={url}
                            maxLength={2048}
                            required
                            placeholder="https://example.com/docs/"
                            onChange={(e) => setUrl(e.target.value)}
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="website-mode">
                            {t('Collection scope', 'Escopo da coleta')}
                        </Label>
                        <select
                            id="website-mode"
                            className="w-full rounded-lg border bg-background p-2"
                            value={mode}
                            onChange={(e) => {
                                setMode(e.target.value);
                                if (e.target.value === 'single') setPrefix('/');
                                setPages(
                                    e.target.value === 'single'
                                        ? 1
                                        : limits.pages,
                                );
                                setDepth(
                                    e.target.value === 'single'
                                        ? 0
                                        : Math.min(1, limits.depth),
                                );
                            }}
                        >
                            <option value="single">
                                {t('Only this page', 'Somente esta página')}
                            </option>
                            <option value="crawl">
                                {t(
                                    'Discover same-site pages, then choose what to index',
                                    'Descobrir páginas do mesmo site e escolher o que indexar',
                                )}
                            </option>
                        </select>
                    </div>
                    {mode === 'crawl' && (
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="space-y-2">
                                <Label htmlFor="website-prefix">
                                    {t(
                                        'Allowed path prefix',
                                        'Prefixo de caminho permitido',
                                    )}
                                </Label>
                                <Input
                                    id="website-prefix"
                                    value={prefix}
                                    onChange={(e) => setPrefix(e.target.value)}
                                    required
                                    maxLength={512}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="website-pages">
                                    {t('Maximum pages', 'Máximo de páginas')}
                                </Label>
                                <Input
                                    id="website-pages"
                                    type="number"
                                    min={1}
                                    max={limits.pages}
                                    value={pages}
                                    onChange={(e) =>
                                        setPages(e.target.valueAsNumber)
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="website-depth">
                                    {t('Link depth', 'Profundidade dos links')}
                                </Label>
                                <Input
                                    id="website-depth"
                                    type="number"
                                    min={0}
                                    max={limits.depth}
                                    value={depth}
                                    onChange={(e) =>
                                        setDepth(e.target.valueAsNumber)
                                    }
                                    required
                                />
                            </div>
                        </div>
                    )}
                    <label className="flex items-start gap-2 text-sm">
                        <input
                            type="checkbox"
                            className="mt-1"
                            required
                            checked={ack}
                            onChange={(e) => setAck(e.target.checked)}
                        />
                        {t(
                            'I authorize collecting public text. A single page is published as project knowledge; for a crawl I will choose the pages before publication. Do not include credentials or private URLs.',
                            'Autorizo a coleta de texto público. Uma página única será publicada como conhecimento do projeto; em uma coleta, escolherei as páginas antes da publicação. Não inclua credenciais ou URLs privadas.',
                        )}
                    </label>
                    <Button type="submit" disabled={busy || !ack}>
                        {busy && (
                            <LoaderCircle
                                className="size-4 animate-spin"
                                aria-hidden="true"
                            />
                        )}
                        {t('Add website source', 'Adicionar fonte de site')}
                    </Button>
                </form>
            )}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {notice && (
                <p role="status" className="text-sm">
                    {t(
                        'Source updated. No model request was made.',
                        'Fonte atualizada. Nenhuma solicitação ao modelo foi feita.',
                    )}
                </p>
            )}
            {sites.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'No website sources in this project.',
                        'Nenhuma fonte de site neste projeto.',
                    )}
                </p>
            )}
            <ul className="space-y-4">
                {sites.map((s) => (
                    <li key={s.id} className="space-y-3 rounded-lg border p-4">
                        <div className="space-y-1">
                            <p className="text-sm font-medium break-all">
                                {s.url}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {s.configuration.mode === 'single'
                                    ? t('Single page', 'Página única')
                                    : t(
                                          `Up to ${s.configuration.pages} pages; depth ${s.configuration.depth}; path ${s.configuration.path_prefix}`,
                                          `Até ${s.configuration.pages} páginas; profundidade ${s.configuration.depth}; caminho ${s.configuration.path_prefix}`,
                                      )}
                            </p>
                            <p className="text-sm" role="status">
                                {s.removed
                                    ? t(
                                          'Removed; retained privately for restoration',
                                          'Removido; preservado privadamente para restauração',
                                      )
                                    : status(s.status, t)}
                            </p>
                            {s.status === 'indexing' && (
                                <p className="text-xs text-muted-foreground">
                                    {s.indexed_pending_pages}/
                                    {s.last_attempt?.pages.length ?? 0}{' '}
                                    {t('pages indexed', 'páginas indexadas')}
                                </p>
                            )}
                        </div>
                        {s.status === 'preview' && s.last_attempt && (
                            <fieldset
                                className="space-y-3"
                                disabled={busy || !canManage}
                            >
                                <legend className="text-sm font-medium">
                                    {t(
                                        'Choose pages to publish as shared project knowledge',
                                        'Escolha páginas para publicar como conhecimento compartilhado do projeto',
                                    )}
                                </legend>
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Preview only: no content from this collection is indexed yet. Only selected pages will be published. Refresh replaces this unpublished preview.',
                                        'Somente prévia: nenhum conteúdo desta coleta foi indexado. Apenas as páginas selecionadas serão publicadas. Atualizar substitui esta prévia não publicada.',
                                    )}
                                </p>
                                {s.last_attempt.pages.map((p) => (
                                    <label
                                        key={p.page_key}
                                        className="flex items-start gap-2 text-sm"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={(
                                                selected[s.id] || []
                                            ).includes(p.page_key)}
                                            onChange={(e) =>
                                                setSelected((current) => ({
                                                    ...current,
                                                    [s.id]: e.target.checked
                                                        ? [
                                                              ...(current[
                                                                  s.id
                                                              ] || []),
                                                              p.page_key,
                                                          ]
                                                        : (
                                                              current[s.id] ||
                                                              []
                                                          ).filter(
                                                              (key) =>
                                                                  key !==
                                                                  p.page_key,
                                                          ),
                                                }))
                                            }
                                        />
                                        <span className="min-w-0 break-all">
                                            {p.title || p.url}
                                            <br />
                                            <span className="text-xs text-muted-foreground">
                                                {p.url} ·{' '}
                                                {p.characters.toLocaleString(
                                                    uiLocale,
                                                )}{' '}
                                                {t('characters', 'caracteres')}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                                <Button
                                    type="button"
                                    disabled={
                                        busy ||
                                        !canManage ||
                                        !selected[s.id]?.length
                                    }
                                    onClick={() =>
                                        void send({
                                            action: 'select',
                                            website_id: s.id,
                                            version: s.version,
                                            acknowledged: true,
                                            selected_pages:
                                                selected[s.id] || [],
                                        })
                                    }
                                >
                                    {t(
                                        'Publish selected pages',
                                        'Publicar páginas selecionadas',
                                    )}
                                </Button>
                            </fieldset>
                        )}
                        {s.last_error && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {explain(s.last_error.reason)}{' '}
                                {s.last_success
                                    ? t(
                                          'The last successful index remains available while enabled.',
                                          'O último índice bem-sucedido permanece disponível enquanto a fonte estiver habilitada.',
                                      )
                                    : t(
                                          'No content from this attempt is available for retrieval.',
                                          'Nenhum conteúdo desta tentativa está disponível para consulta.',
                                      )}
                            </p>
                        )}
                        {s.last_success && (
                            <details>
                                <summary className="cursor-pointer text-sm">
                                    {t(
                                        'Last successful extraction and coverage',
                                        'Última extração bem-sucedida e cobertura',
                                    )}
                                </summary>
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {t(
                                        'Only the listed static text was indexed. A ready source does not prove model analysis or a complete website review.',
                                        'Somente o texto estático listado foi indexado. Uma fonte pronta não comprova análise pelo modelo nem revisão integral do site.',
                                    )}
                                </p>
                                <ul className="mt-2 space-y-2 text-xs">
                                    {s.last_success.pages.map((p) => (
                                        <li key={p.url} className="break-all">
                                            {p.title || p.url} ·{' '}
                                            {p.characters.toLocaleString(
                                                uiLocale,
                                            )}{' '}
                                            {t('characters', 'caracteres')} ·{' '}
                                            {p.retrieved_at}
                                            <br />
                                            <a
                                                href={p.effective_url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="underline"
                                            >
                                                {p.effective_url}
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                                {s.last_success.failures.map((f, i) => (
                                    <p key={i} className="mt-2 text-xs">
                                        {explain(f.reason)} {f.url || ''}
                                    </p>
                                ))}
                            </details>
                        )}
                        {s.last_attempt &&
                            s.pending_version !== s.current_version &&
                            s.status !== 'preview' && (
                                <details>
                                    <summary className="cursor-pointer text-sm">
                                        {t(
                                            'Latest extraction attempt',
                                            'Última tentativa de extração',
                                        )}
                                    </summary>
                                    <p className="text-xs">
                                        {s.last_attempt.pages.length}{' '}
                                        {t(
                                            'pages extracted; indexing/activation is a separate step.',
                                            'páginas extraídas; indexação/ativação é uma etapa separada.',
                                        )}
                                    </p>
                                    {s.last_attempt.failures.map((f, i) => (
                                        <p
                                            key={i}
                                            className="text-xs break-words"
                                        >
                                            {explain(f.reason)} {f.url || ''}
                                        </p>
                                    ))}
                                </details>
                            )}
                        {canManage && (
                            <div className="flex flex-wrap gap-2">
                                {(s.removed
                                    ? ['restore']
                                    : [
                                          ...(s.enabled
                                              ? ['refresh', 'disable']
                                              : ['enable']),
                                          'remove',
                                      ]
                                ).map((action) => (
                                    <Button
                                        key={action}
                                        size="sm"
                                        variant="outline"
                                        disabled={
                                            busy ||
                                            (action === 'refresh' &&
                                                !s.can_refresh)
                                        }
                                        onClick={() =>
                                            void send({
                                                action,
                                                website_id: s.id,
                                                version: s.version,
                                            })
                                        }
                                    >
                                        {actionLabels[action]}
                                    </Button>
                                ))}
                            </div>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}
