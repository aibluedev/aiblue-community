import { useT } from '@/platform/i18n';

export type ModelRegistryEntry = {
    provider: string;
    id: string;
    state: 'pending_review' | 'approved' | 'disabled' | 'unavailable';
    operator_configured: boolean;
    available: boolean;
    last_known_available: boolean;
    approval_revision?: string;
};
export type ModelRegistry = {
    status: 'current' | 'stale' | 'unavailable';
    observed_at: string | null;
    models: ModelRegistryEntry[];
};

/** Read-only discovery projection. Review links never save settings or authorize spending. */
export default function ModelDiscoveryPanel({
    registry,
    provider,
    reviewableIds,
    defaultModel,
    onReviewModel,
    busy = false,
}: {
    registry?: ModelRegistry | null;
    provider: string;
    reviewableIds: string[];
    defaultModel?: string | null;
    onReviewModel?: (id: string) => void;
    busy?: boolean;
}) {
    const t = useT();
    if (!registry) return null;
    const labels = {
        pending_review: t('Pending review', 'Revisão pendente'),
        approved: t('Configured by operator', 'Configurado pelo operador'),
        disabled: t('Spending disabled', 'Gastos desabilitados'),
        unavailable: t('Unavailable', 'Indisponível'),
    };
    const unavailableDefault =
        registry.status === 'current' &&
        registry.models.find(
            (model) =>
                model.provider === provider &&
                model.id === defaultModel &&
                model.operator_configured &&
                !model.available,
        );
    const entries = [...registry.models]
        .sort(
            (a, b) =>
                Number(b.operator_configured) - Number(a.operator_configured) ||
                a.id.localeCompare(b.id),
        )
        .slice(0, 50);
    return (
        <section
            className="space-y-3 rounded-xl border p-4"
            aria-labelledby={`model-review-${provider}`}
        >
            <h3 id={`model-review-${provider}`} className="font-medium">
                {t('Model review', 'Revisão de modelos')}
            </h3>
            <p role="status" className="text-sm text-muted-foreground">
                {registry.status === 'current'
                    ? t(
                          'Latest catalog observation. Discovery does not approve capabilities, pricing or execution.',
                          'Observação atual do catálogo. A descoberta não aprova capacidades, preços nem execução.',
                      )
                    : registry.status === 'stale'
                      ? t(
                            'Refresh failed. The last successful catalog is retained for reference only; current availability was not reconfirmed. Review the integration if a configured model cannot be used.',
                            'A atualização falhou. O último catálogo válido foi preservado apenas para consulta; a disponibilidade atual não foi confirmada novamente. Revise a integração se um modelo configurado não puder ser usado.',
                        )
                      : t(
                            'No successful catalog observation is available. No model availability has been inferred.',
                            'Não há uma observação válida do catálogo. Nenhuma disponibilidade de modelo foi presumida.',
                        )}
            </p>
            {registry.observed_at && (
                <p className="text-xs text-muted-foreground">
                    {t('Last successful discovery', 'Última descoberta válida')}
                    :{' '}
                    <time dateTime={registry.observed_at}>
                        {registry.observed_at}
                    </time>
                </p>
            )}
            {unavailableDefault && (
                <div
                    role="alert"
                    className="space-y-2 rounded-lg border p-3 text-sm"
                >
                    <p>
                        {t(
                            'The saved default model :model is unavailable in the latest account catalog. No replacement has been selected automatically.',
                            'O modelo padrão salvo :model está indisponível no catálogo atual da conta. Nenhum substituto foi selecionado automaticamente.',
                            { model: unavailableDefault.id },
                        )}
                    </p>
                    <p>
                        {t(
                            'Review account access and refresh, or explicitly choose another enabled compatible default and save the model settings.',
                            'Revise o acesso da conta e atualize o catálogo, ou escolha explicitamente outro padrão habilitado e compatível e salve os modelos.',
                        )}
                    </p>
                    <a
                        href={`#default-model-${provider}`}
                        className="underline underline-offset-4"
                    >
                        {t('Review default model', 'Revisar modelo padrão')}
                    </a>
                </div>
            )}
            <ul className="divide-y">
                {entries.map((model) => {
                    const reviewable =
                        registry.status === 'current' &&
                        model.available &&
                        model.provider === provider &&
                        reviewableIds.includes(model.id);
                    return (
                        <li
                            key={`${model.provider}:${model.id}`}
                            className="flex flex-wrap items-start justify-between gap-2 py-3 text-sm"
                        >
                            <div className="min-w-0 space-y-1">
                                <p className="font-medium break-all">
                                    {model.id}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {model.approval_revision &&
                                    !model.operator_configured &&
                                    model.available
                                        ? t(
                                              'Approved · not enabled',
                                              'Aprovado · não habilitado',
                                          )
                                        : labels[model.state]}
                                </p>
                            </div>
                            {reviewable ? (
                                <a
                                    href={`#model-settings-${provider}-${model.id}`}
                                    className="text-sm underline underline-offset-4"
                                >
                                    {t(
                                        'Review settings',
                                        'Revisar configurações',
                                    )}
                                </a>
                            ) : model.state === 'pending_review' &&
                              registry.status === 'current' &&
                              model.available &&
                              model.provider === provider &&
                              onReviewModel ? (
                                <button
                                    type="button"
                                    className="text-sm underline underline-offset-4"
                                    disabled={busy}
                                    onClick={() => onReviewModel(model.id)}
                                >
                                    {t(
                                        'Review new model',
                                        'Revisar novo modelo',
                                    )}
                                </button>
                            ) : model.state === 'pending_review' ? (
                                <p className="max-w-xs text-xs text-muted-foreground">
                                    {t(
                                        'Adapter and capability review required before this model can be configured.',
                                        'É necessário revisar o adaptador e as capacidades antes de configurar este modelo.',
                                    )}
                                </p>
                            ) : null}
                            {model.approval_revision &&
                                registry.status === 'current' &&
                                model.available &&
                                model.provider === provider &&
                                onReviewModel && (
                                    <button
                                        type="button"
                                        className="text-xs underline underline-offset-4"
                                        disabled={
                                            busy || model.state === 'approved'
                                        }
                                        onClick={() => onReviewModel(model.id)}
                                    >
                                        {model.state === 'approved'
                                            ? t(
                                                  'Disable this model before metadata review',
                                                  'Desabilite este modelo antes de revisar os metadados',
                                              )
                                            : t(
                                                  'Review metadata and price',
                                                  'Revisar metadados e preço',
                                              )}
                                    </button>
                                )}
                        </li>
                    );
                })}
            </ul>
            {registry.models.length > entries.length && (
                <p className="text-xs text-muted-foreground">
                    {t(
                        'Showing the first :shown of :total models, with configured models first.',
                        'Exibindo os primeiros :shown de :total modelos, priorizando os configurados.',
                        {
                            shown: entries.length,
                            total: registry.models.length,
                        },
                    )}
                </p>
            )}
            <p className="text-xs leading-5 text-muted-foreground">
                {t(
                    'Review the existing model settings and save explicitly. Unknown prices do not mean free usage; existing pricing and reservation controls still apply.',
                    'Revise as configurações existentes do modelo e salve explicitamente. Preços desconhecidos não significam uso gratuito; os controles existentes de preço e reserva continuam valendo.',
                )}{' '}
                <a
                    href="/operator/credit-economics"
                    className="underline underline-offset-4"
                >
                    {t(
                        'Review pricing and credit policy',
                        'Revisar preços e política de créditos',
                    )}
                </a>
            </p>
        </section>
    );
}
