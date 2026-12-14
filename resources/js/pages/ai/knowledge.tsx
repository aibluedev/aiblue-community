import { useLocale, useT } from '@/platform/i18n';
import WebsiteSources, {
    type WebsiteSource,
    type WebsiteLimits,
} from '@/ai/website-sources';
import SourceCoverageDetails, {
    type SourceCoverage,
} from '@/ai/source-coverage';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, FileText, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { api, base, humanError, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import PlatformLayout from '@/platform/layout';
export default function Knowledge({
    workspace,
    project,
    sources,
    canManage,
    limits,
    websites,
    websiteLimits,
}: {
    workspace: Workspace;
    project: { id: string; name: string };
    sources: { id: string; name: string; status: string; coverage: string }[];
    canManage: boolean;
    limits: Record<string, number>;
    websites: WebsiteSource[];
    websiteLimits: WebsiteLimits;
}) {
    const uiLocale = useLocale();
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR',
        t = translateUi;
    const path = `${base(workspace)}/projects/${project.id}`;
    const [error, setError] = useState(''),
        [busy, setBusy] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const pending =
        sources.some((s) => ['quarantined', 'processing'].includes(s.status)) ||
        websites.some(
            (s) =>
                s.enabled &&
                !s.removed &&
                [
                    'queued',
                    'fetching',
                    'indexing',
                    'publishing',
                    'publishing_claimed',
                ].includes(s.status),
        );
    const [pollingPaused, setPollingPaused] = useState(false);
    useEffect(() => {
        if (!pending) return;
        let reading = false;
        let polls = 0;
        const timer = setInterval(() => {
            if (reading) return;
            if (++polls > 120) {
                clearInterval(timer);
                setPollingPaused(true);
                return;
            }
            reading = true;
            router.reload({
                only: ['sources', 'websites'],
                onFinish: () => {
                    reading = false;
                },
            });
        }, 4000);
        return () => clearInterval(timer);
    }, [pending, project.id]);
    return (
        <PlatformLayout>
            <Head title={t('Project knowledge', 'Conhecimento do projeto')} />
            <div className="mx-auto max-w-3xl space-y-6">
                <Button variant="ghost" asChild>
                    <Link href={path}>
                        <ArrowLeft />
                        {t('Back to chat', 'Voltar ao chat')}
                    </Link>
                </Button>
                <div>
                    <h1 className="text-2xl font-medium">
                        {t('Project knowledge', 'Conhecimento do projeto')}
                    </h1>
                    <p className="mt-2 text-sm text-muted-foreground">
                        {project.name}
                    </p>
                </div>
                <p className="text-sm leading-7">
                    {t(
                        'These files are shared with authorized members of this project/workspace and can supply relevant excerpts in any project conversation. Chat attachments stay separate.',
                        'Estes arquivos são compartilhados com os membros autorizados deste projeto/workspace e podem fornecer trechos relevantes em qualquer conversa do projeto. Os anexos de chat ficam separados.',
                    )}
                </p>
                <Link
                    href={`${path}/connectors`}
                    className="inline-flex rounded-lg border px-4 py-2 text-sm"
                >
                    {t('connectors.title')}
                </Link>
                <WebsiteSources
                    key={project.id}
                    path={path}
                    sites={websites}
                    limits={websiteLimits}
                    canManage={canManage}
                    pt={pt}
                />
                {pollingPaused && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {t(
                            'Automatic status checks paused. Reload to inspect preparation; no file or model request will be resent.',
                            'As consultas automáticas de estado foram pausadas. Recarregue para conferir a preparação; nenhum arquivo ou pedido ao modelo será reenviado.',
                        )}
                    </p>
                )}
                {canManage && (
                    <>
                        <input
                            ref={input}
                            type="file"
                            className="sr-only"
                            accept=".pdf,.doc,.docx,.txt,.md,.jpg,.jpeg,.png,.webp"
                            aria-label={t(
                                'Choose project knowledge file',
                                'Escolher arquivo de conhecimento do projeto',
                            )}
                            onChange={(e) => {
                                const f = e.target.files?.[0];
                                if (!f) return;
                                const d = new FormData();
                                d.append('file', f);
                                setBusy(true);
                                setError('');
                                void api(`${path}/sources`, d)
                                    .then(() =>
                                        router.reload({ only: ['sources'] }),
                                    )
                                    .catch((e) =>
                                        setError(
                                            translateUi(
                                                humanError(e.message, false),
                                                humanError(e.message, true),
                                            ),
                                        ),
                                    )
                                    .finally(() => {
                                        setBusy(false);
                                        if (input.current)
                                            input.current.value = '';
                                    });
                            }}
                        />
                        <Button
                            disabled={busy}
                            variant="outline"
                            onClick={() => input.current?.click()}
                        >
                            {busy ? <Spinner /> : <Plus />}
                            {t(
                                'Add shared knowledge',
                                'Adicionar conhecimento compartilhado',
                            )}
                        </Button>
                    </>
                )}
                {error && (
                    <p role="alert" className="text-destructive">
                        {error}
                    </p>
                )}
                <p className="text-xs leading-6 text-muted-foreground">
                    PDF: {limits.pdf_bytes / 1048576} MiB, {limits.pdf_pages}{' '}
                    {t('pages', 'páginas')}
                    {translateUi('. TXT/MD:')} {limits.text_bytes / 1048576}{' '}
                    MiB.{' '}
                    {t(
                        'Extracted Unicode characters per source',
                        'Caracteres Unicode extraídos por fonte',
                    )}
                    : {limits.extracted_characters.toLocaleString(uiLocale)}.{' '}
                    {t('Project storage', 'Armazenamento do projeto')}:{' '}
                    {limits.project_bytes / 1048576} {translateUi('MiB ·')}{' '}
                    {limits.active_sources}{' '}
                    {t('active documents', 'documentos ativos')} ·{' '}
                    {limits.versions_per_document}{' '}
                    {t('versions per document', 'versões por documento')} ·{' '}
                    {limits.stored_versions}{' '}
                    {t('total retained versions', 'versões retidas no total')}.{' '}
                    {t(
                        'Retrieval uses a task-sensitive bound',
                        'A recuperação usa limites conforme a tarefa',
                    )}
                    : {limits.retrieval_min_hits}–{limits.retrieval_max_hits}{' '}
                    {t('ranked excerpts', 'trechos classificados')},{' '}
                    {t('up to', 'até')}{' '}
                    {limits.context_characters.toLocaleString(uiLocale)}{' '}
                    {t('characters', 'caracteres')}.{' '}
                    {t(
                        'This is selective retrieval, not a complete document review or model training.',
                        'Isto é recuperação seletiva, não uma revisão completa do documento nem treinamento do modelo.',
                    )}
                </p>
                <ul className="divide-y rounded-xl border px-4">
                    {sources.map((s) => {
                        const c = JSON.parse(s.coverage) as SourceCoverage;
                        return (
                            <li
                                className="flex items-center gap-3 py-4 text-sm"
                                key={s.id}
                            >
                                <FileText className="size-4 shrink-0" />
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium break-words">
                                        {s.name}
                                    </p>
                                    {['failed', 'partial'].includes(s.status) &&
                                        c.reason && (
                                            <p className="mt-1 text-xs text-destructive">
                                                {translateUi(
                                                    humanError(c.reason, false),
                                                    humanError(c.reason, true),
                                                )}
                                            </p>
                                        )}
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {s.status === 'ready'
                                            ? t('Prepared', 'Preparado')
                                            : s.status === 'partial'
                                              ? t(
                                                    'Incomplete extraction',
                                                    'Extração incompleta',
                                                )
                                              : s.status === 'failed'
                                                ? t(
                                                      'Preparation failed',
                                                      'Falha na preparação',
                                                  )
                                                : t(
                                                      'Preparing…',
                                                      'Preparando…',
                                                  )}{' '}
                                    </p>
                                    <SourceCoverageDetails
                                        coverage={c}
                                        pt={pt}
                                    />
                                </div>
                                <a
                                    className="shrink-0 text-xs underline"
                                    href={`${path}/sources/${s.id}/download`}
                                >
                                    {t('Download', 'Baixar')}
                                </a>
                            </li>
                        );
                    })}
                    {!sources.length && (
                        <li className="py-6 text-sm text-muted-foreground">
                            {t(
                                'No uploaded knowledge files yet. Website sources are managed above. Knowledge is optional for chat.',
                                'Ainda não há arquivos de conhecimento enviados. As fontes de sites são gerenciadas acima. Conhecimento é opcional para conversar.',
                            )}
                        </li>
                    )}
                </ul>
            </div>
        </PlatformLayout>
    );
}
