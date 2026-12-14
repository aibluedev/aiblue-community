import { useT } from '@/platform/i18n';
import { Link, router } from '@inertiajs/react';
import { CheckCircle, KeyRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { api, base, humanError, type Workspace } from '@/ai/api';
import type { Model } from '@/ai/types';
import ModelSyncControls, {
    type ModelSyncState,
} from '@/ai/model-sync-controls';
import ModelApprovalForm, {
    type ModelReview,
    type ModelReviewSubmission,
} from '@/ai/model-approval-form';
import ModelDiscoveryPanel, {
    type ModelRegistry,
} from '@/ai/model-discovery-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
export type Credential = {
    configuration_version?: string;
    context_capabilities?: Record<
        string,
        {
            setting_maximum: number;
            documented_maximum: number | null;
            account_maximum: number | null;
        }
    >;
    output_capabilities?: Record<
        string,
        {
            default_response_tokens: number;
            verified_maximum: number | null;
            reviewed_setting_ceiling: number | null;
            reasoning_included: boolean;
            endpoint: string;
        }
    >;
    provider?: 'openai' | 'anthropic' | 'gemini' | 'xai';
    metadata_sync_supported?: boolean;
    token_limit?: number;
    budget_used?: number;
    budget_reserved?: number;
    present: boolean;
    fingerprint?: string;
    verified_at?: string;
    discovery?: {
        verified: boolean;
        diagnostic?: {
            code: string;
            category: string;
            http_status: number | null;
        };
        available_models?: string[];
        registry?: ModelRegistry;
        sync?: ModelSyncState;
    } | null;
    suggested_models?: Suggested[];
    generation_verified_at?: string | null;
    generation_model?: string | null;
    generation_status?: {
        state: string;
        code: string | null;
        model: string;
    } | null;
    spending_enabled: boolean;
    models: Model[];
    default_model: string | null;
};
type Suggested = Model & {
    documentation: string;
    lifecycle?: string;
    capability_gap?: string;
};
export default function ProviderSettings({
    workspace,
    credential,
}: {
    workspace: Workspace;
    credential: Credential;
}) {
    const translateUi = useT();
    const t = translateUi;
    const provider = credential.provider ?? 'openai';
    const name = {
        openai: 'OpenAI',
        anthropic: 'Anthropic Claude',
        gemini: 'Google Gemini',
        xai: 'xAI Grok',
    }[provider];
    const root = `${base(workspace)}/credentials/${provider}`;
    const [key, setKey] = useState(''),
        [busy, setBusy] = useState(false),
        [error, setError] = useState(''),
        [notice, setNotice] = useState('');
    const [suggested, setSuggested] = useState<Suggested[]>(
            credential.suggested_models ?? [],
        ),
        [models, setModels] = useState<Model[]>(credential.models);
    const [defaultModel, setDefault] = useState(
        credential.default_model ?? credential.models[0]?.id ?? '',
    );
    const [tokenLimit, setTokenLimit] = useState(
        credential.token_limit ?? 1000000,
    );
    const [spend, setSpend] = useState(credential.spending_enabled);
    const guard = useRef(false);
    const [registry, setRegistry] = useState(credential.discovery?.registry);
    const [review, setReview] = useState<ModelReview | null>(null);
    const [configurationVersion, setConfigurationVersion] = useState(
        credential.configuration_version,
    );
    useEffect(() => {
        setRegistry(credential.discovery?.registry);
        setConfigurationVersion(credential.configuration_version);
    }, [credential.discovery, credential.configuration_version]);
    const perform = async (fn: () => Promise<unknown>) => {
        if (guard.current) return;
        guard.current = true;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await fn();
        } catch (e) {
            setError(
                translateUi(
                    humanError(
                        e instanceof Error ? e.message : 'request_failed',
                        false,
                    ),
                    humanError(
                        e instanceof Error ? e.message : 'request_failed',
                        true,
                    ),
                ),
            );
        } finally {
            guard.current = false;
            setBusy(false);
        }
    };
    const discover = async () => {
        const r = await api<{
            verified: boolean;
            suggested_models: Suggested[];
            suggested_default: string | null;
            diagnostic?: { code: string };
            registry?: ModelRegistry;
        }>(`${root}/verify`, {});
        setSuggested(r.suggested_models);
        setRegistry(r.registry);
        if (r.verified && !r.suggested_models.length)
            setNotice(
                t(
                    'Discovery succeeded, but this account has no models in the reviewed capability catalog. No model was invented or enabled.',
                    'A descoberta funcionou, mas a conta não tem modelos no catálogo de capacidades revisadas. Nenhum modelo foi inventado ou habilitado.',
                ),
            );
        if (!r.verified) {
            router.reload({ only: ['credential', 'credentials'] });
            throw new Error(
                r.diagnostic?.code ?? 'provider_discovery_response_failed',
            );
        }
        router.reload({ only: ['credential', 'credentials'] });
        return r;
    };
    const options = [
        ...models.map((m) => ({
            ...m,
            lifecycle: suggested.find((a) => a.id === m.id)?.lifecycle,
            documentation:
                provider === 'openai'
                    ? `https://developers.openai.com/api/docs/models/${m.id}`
                    : provider === 'anthropic'
                      ? 'https://platform.claude.com/docs/en/models/overview'
                      : provider === 'xai'
                        ? `https://docs.x.ai/developers/models/${m.id}`
                        : `https://ai.google.dev/gemini-api/docs/models/${m.id}`,
        })),
        ...suggested.filter((m) => !models.some((a) => a.id === m.id)),
    ];
    return (
        <section className="surface space-y-6 p-5 sm:p-6" aria-busy={busy}>
            <div className="flex items-start gap-3">
                <KeyRound className="mt-1 size-5 shrink-0 text-brand" />
                <div>
                    <h2 className="text-lg font-medium">{name}</h2>
                    <p className="mt-1 text-sm leading-6 text-muted-foreground">
                        {t(
                            'Connect your account, enable models, choose a default and authorize bounded spending. Basic chat needs no other setup.',
                            'Conecte sua conta, habilite modelos, escolha um padrão e autorize gastos limitados. O chat básico não exige outra configuração.',
                        )}
                    </p>
                </div>
            </div>
            <p role="status" className="flex items-center gap-2 text-sm">
                {credential.present && (
                    <CheckCircle className="size-4 text-brand" />
                )}
                {credential.verified_at
                    ? t(
                          'Model discovery verified · encrypted key saved',
                          'Descoberta de modelos verificada · chave salva e criptografada',
                      )
                    : credential.present
                      ? t(
                            'Encrypted key saved · verification required',
                            'Chave salva e criptografada · verificação necessária',
                        )
                      : t('No API key saved', 'Nenhuma chave API salva')}
            </p>
            {error && (
                <p
                    role="alert"
                    className="rounded-lg border p-3 text-sm text-destructive"
                >
                    {error}
                </p>
            )}
            {notice && (
                <p role="status" className="status-message">
                    {notice}
                </p>
            )}
            <div className="space-y-1 text-xs text-muted-foreground">
                <p>
                    {credential.generation_verified_at
                        ? t(
                              `Last completed generation: ${credential.generation_model} · ${credential.generation_verified_at}`,
                              `Última geração concluída: ${credential.generation_model} · ${credential.generation_verified_at}`,
                          )
                        : t(
                              'Generation has not been verified for the current key/model configuration. Discovery alone is not a chat test.',
                              'A geração não foi verificada para a configuração atual de chave/modelos. A descoberta não é um teste de chat.',
                          )}
                </p>
                {credential.generation_status?.code && (
                    <p role="status">
                        {translateUi(
                            humanError(
                                credential.generation_status.code,
                                false,
                            ),
                            humanError(credential.generation_status.code, true),
                        )}
                    </p>
                )}
                {credential.discovery &&
                    !credential.discovery.verified &&
                    credential.discovery.diagnostic && (
                        <p role="alert">
                            {translateUi(
                                humanError(
                                    credential.discovery.diagnostic.code,
                                    false,
                                ),
                                humanError(
                                    credential.discovery.diagnostic.code,
                                    true,
                                ),
                            )}
                        </p>
                    )}
            </div>
            {provider === 'xai' && (
                <p className="text-xs leading-5 text-muted-foreground">
                    {t(
                        'Grok uses the official Responses REST API. Web Search is available only when explicitly enabled in chat and project policy. X Search, code execution and external tools are unavailable in this increment and are never implicitly enabled.',
                        'Grok usa a API REST Responses oficial. A busca web só está disponível quando ativada explicitamente no chat e na política do projeto. X Search, execução de código e ferramentas externas estão indisponíveis neste incremento e nunca são ativados implicitamente.',
                    )}
                </p>
            )}
            <form
                className="space-y-3"
                autoComplete="off"
                onSubmit={(e) => {
                    e.preventDefault();
                    void perform(async () => {
                        await api(root, {
                            key,
                            models: credential.models,
                            default_model: credential.default_model,
                            spending_enabled: credential.spending_enabled,
                        });
                        setKey('');
                        setNotice(
                            t(
                                'Key saved and encrypted. Model discovery is a separate verification.',
                                'Chave salva e criptografada. A descoberta de modelos é uma verificação separada.',
                            ),
                        );
                        try {
                            await discover();
                            setNotice(
                                t(
                                    'Key saved and models discovered. Select enabled models/default and spending controls, then save. No generation was performed.',
                                    'Chave salva e modelos descobertos. Selecione modelos habilitados/padrão e controles de gasto; depois salve. Nenhuma geração foi realizada.',
                                ),
                            );
                        } catch (error) {
                            router.reload({
                                only: ['credential', 'credentials'],
                            });
                            throw error;
                        }
                    });
                }}
            >
                <Label htmlFor={`owner-key-${provider}`}>
                    {t(
                        credential.present
                            ? 'Replace owner API key (write only)'
                            : 'Owner API key (write only)',
                        credential.present
                            ? 'Substituir chave API do proprietário (somente escrita)'
                            : 'Chave API do proprietário (somente escrita)',
                    )}
                </Label>
                <Input
                    id={`owner-key-${provider}`}
                    type="password"
                    autoComplete="new-password"
                    value={key}
                    onChange={(e) => setKey(e.target.value)}
                    required
                />
                <p className="text-xs text-muted-foreground">
                    {t(
                        'The key is never returned. The field clears only after a successful save.',
                        'A chave nunca é retornada. O campo limpa somente após salvar com sucesso.',
                    )}
                </p>
                <Button variant="outline" disabled={busy}>
                    {t('Save API key', 'Salvar chave API')}
                </Button>
            </form>
            <div className="space-y-3 border-t pt-5">
                <Button
                    variant="outline"
                    disabled={busy || !credential.present}
                    onClick={() =>
                        void perform(async () => {
                            await discover();
                            setNotice(
                                t(
                                    'Account discovery completed. Suggested models below are available to this account. Existing selections are preserved.',
                                    'Descoberta da conta concluída. Os modelos sugeridos abaixo estão disponíveis nesta conta. As seleções existentes foram preservadas.',
                                ),
                            );
                        })
                    }
                >
                    {busy && <Spinner />}
                    {t(
                        'Connect and discover models',
                        'Conectar e descobrir modelos',
                    )}
                </Button>
                <p className="text-xs leading-5 text-muted-foreground">
                    {t(
                        'Reads account availability without generating AI output. Suggestions use reviewed text, streaming, function and native search capabilities. GPT-6.1 Sol is suggested only for initial setup when available.',
                        'Consulta a disponibilidade da conta sem gerar conteúdo de IA. As sugestões usam capacidades verificadas de texto, streaming, funções e pesquisa nativa. GPT-6.1 Sol é sugerido somente na configuração inicial quando disponível.',
                    )}
                </p>
            </div>
            <ModelSyncControls
                state={credential.discovery?.sync}
                supported={credential.metadata_sync_supported ?? false}
                present={credential.present}
                busy={busy}
                onSave={async (enabled, interval) => {
                    await perform(async () => {
                        await api(`${root}/discovery-sync`, {
                            enabled,
                            interval_seconds: interval,
                            expected_configuration_version:
                                configurationVersion,
                            expected_sync_revision:
                                credential.discovery?.sync?.revision ?? null,
                        });
                        router.reload({ only: ['credential', 'credentials'] });
                    });
                }}
            />
            <ModelDiscoveryPanel
                registry={registry}
                provider={provider}
                defaultModel={credential.default_model}
                reviewableIds={options.map((model) => model.id)}
                busy={busy}
                onReviewModel={(id) =>
                    void perform(async () => {
                        const result = await api<ModelReview>(
                            `${root}/review?model=${encodeURIComponent(id)}`,
                        );
                        setReview(result);
                    })
                }
            />
            {review && (
                <ModelApprovalForm
                    key={`${provider}:${review.model}`}
                    review={review}
                    busy={busy}
                    onCancel={() => setReview(null)}
                    onApprove={async (data: ModelReviewSubmission) => {
                        await perform(async () => {
                            const result = await api<Credential>(
                                `${root}/approve-model`,
                                {
                                    ...data,
                                    expected_configuration_version:
                                        review.configuration_version,
                                },
                            );
                            setReview(null);
                            setSuggested(result.suggested_models ?? []);
                            setRegistry(result.discovery?.registry);
                            setConfigurationVersion(
                                result.configuration_version,
                            );
                            setNotice(
                                t(
                                    'Metadata approved and kept disabled. Review the model settings, then save explicitly; the default and spending controls were preserved.',
                                    'Metadados aprovados e mantidos desabilitados. Revise as configurações do modelo e salve explicitamente; o padrão e os controles de gastos foram preservados.',
                                ),
                            );
                            router.reload({
                                only: ['credential', 'credentials'],
                            });
                        });
                    }}
                />
            )}

            <form
                className="space-y-5 border-t pt-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    void perform(async () => {
                        await api(`${root}/models`, {
                            models: models.map(
                                ({
                                    id,
                                    tools,
                                    web_search,
                                    context_tokens,
                                    max_output_tokens,
                                }) => ({
                                    id,
                                    tools,
                                    web_search,
                                    context_tokens,
                                    max_output_tokens,
                                }),
                            ),
                            expected_configuration_version:
                                configurationVersion,
                            default_model: defaultModel,
                            spending_enabled: spend,
                            token_limit: tokenLimit,
                        });
                        await discover();
                        setNotice(
                            t(
                                'Integration saved and verified. Chat is ready when spending is enabled.',
                                'Integração salva e verificada. O chat está pronto quando os gastos estão habilitados.',
                            ),
                        );
                    });
                }}
            >
                <fieldset className="space-y-3">
                    <legend className="mb-3 font-medium">
                        {t('Enabled models', 'Modelos habilitados')}
                    </legend>
                    {options.map((m) => {
                        const enabled = models.some((a) => a.id === m.id);
                        const contextCapability =
                            credential.context_capabilities?.[m.id];
                        const contextMaximum =
                            contextCapability?.setting_maximum ?? 200000;
                        const contextVerified =
                            !!contextCapability?.documented_maximum ||
                            !!contextCapability?.account_maximum;
                        const outputCapability =
                            credential.output_capabilities?.[m.id];
                        const outputMaximum = Math.min(
                            m.context_tokens - 1,
                            outputCapability?.verified_maximum ??
                                outputCapability?.reviewed_setting_ceiling ??
                                2048,
                        );
                        return (
                            <div
                                key={m.id}
                                id={`model-settings-${provider}-${m.id}`}
                                tabIndex={-1}
                                className="rounded-xl border p-3"
                            >
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={enabled}
                                        onChange={(e) => {
                                            if (e.target.checked) {
                                                setModels([...models, m]);
                                                if (!defaultModel)
                                                    setDefault(m.id);
                                            } else {
                                                setModels(
                                                    models.filter(
                                                        (a) => a.id !== m.id,
                                                    ),
                                                );
                                                if (defaultModel === m.id)
                                                    setDefault(
                                                        models.find(
                                                            (a) =>
                                                                a.id !== m.id,
                                                        )?.id ?? '',
                                                    );
                                            }
                                        }}
                                    />
                                    <span className="font-medium">{m.id}</span>
                                </label>
                                {enabled && (
                                    <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                        <div>
                                            <Label htmlFor={`context-${m.id}`}>
                                                {t(
                                                    'Context limit (tokens)',
                                                    'Limite de contexto (tokens)',
                                                )}
                                            </Label>
                                            <Input
                                                id={`context-${m.id}`}
                                                className="mt-1"
                                                type="number"
                                                min={1024}
                                                max={contextMaximum}
                                                aria-describedby={
                                                    contextVerified
                                                        ? `context-help-${provider}-${m.id}`
                                                        : undefined
                                                }
                                                value={m.context_tokens}
                                                onChange={(e) =>
                                                    setModels(
                                                        models.map((a) =>
                                                            a.id === m.id
                                                                ? {
                                                                      ...a,
                                                                      context_tokens:
                                                                          Number(
                                                                              e
                                                                                  .target
                                                                                  .value,
                                                                          ),
                                                                  }
                                                                : a,
                                                        ),
                                                    )
                                                }
                                            />
                                            {contextVerified && (
                                                <p
                                                    id={`context-help-${provider}-${m.id}`}
                                                    className="mt-1 text-xs text-muted-foreground"
                                                >
                                                    {t(
                                                        'Verified model/endpoint maximum',
                                                        'Máximo verificado do modelo/endpoint',
                                                    )}
                                                    :{' '}
                                                    {contextMaximum.toLocaleString()}
                                                </p>
                                            )}
                                        </div>
                                        <div>
                                            <Label htmlFor={`output-${m.id}`}>
                                                {t(
                                                    'Maximum response tokens',
                                                    'Máximo de tokens de resposta',
                                                )}
                                            </Label>
                                            <Input
                                                id={`output-${m.id}`}
                                                className="mt-1"
                                                type="number"
                                                min={16}
                                                max={outputMaximum}
                                                aria-describedby={`output-help-${provider}-${m.id}`}
                                                value={m.max_output_tokens}
                                                onChange={(e) =>
                                                    setModels(
                                                        models.map((a) =>
                                                            a.id === m.id
                                                                ? {
                                                                      ...a,
                                                                      max_output_tokens:
                                                                          Number(
                                                                              e
                                                                                  .target
                                                                                  .value,
                                                                          ),
                                                                  }
                                                                : a,
                                                        ),
                                                    )
                                                }
                                            />
                                            <p
                                                id={`output-help-${provider}-${m.id}`}
                                                className="mt-1 text-xs text-muted-foreground"
                                            >
                                                {t(
                                                    'Saved effective value',
                                                    'Valor efetivo salvo',
                                                )}
                                                :{' '}
                                                {credential.models
                                                    .find((a) => a.id === m.id)
                                                    ?.max_output_tokens.toLocaleString() ??
                                                    '—'}{' '}
                                                ·{' '}
                                                {t(
                                                    'Initial default',
                                                    'Padrão inicial',
                                                )}
                                                :{' '}
                                                {outputCapability?.default_response_tokens ??
                                                    2048}
                                                .{' '}
                                                {outputCapability?.verified_maximum
                                                    ? `${t('Verified model/endpoint maximum', 'Máximo verificado do modelo/endpoint')}: ${outputCapability.verified_maximum.toLocaleString()}.`
                                                    : outputCapability?.reviewed_setting_ceiling
                                                      ? t(
                                                            `The provider does not publish an exact maximum here. Settings up to ${outputCapability.reviewed_setting_ceiling.toLocaleString()} are reviewed; this is not a model capability ceiling.`,
                                                            `O provedor não publica o máximo exato aqui. Valores até ${outputCapability.reviewed_setting_ceiling.toLocaleString()} foram revisados; isto não é o teto de capacidade do modelo.`,
                                                        )
                                                      : t(
                                                            'Discover exact model limits before increasing beyond the reviewed initial setting.',
                                                            'Descubra os limites do modelo exato antes de aumentar além do valor inicial revisado.',
                                                        )}{' '}
                                                {outputCapability?.reasoning_included
                                                    ? t(
                                                          'Includes reasoning where used.',
                                                          'Inclui o raciocínio quando utilizado.',
                                                      )
                                                    : t(
                                                          'Visible answer only; reasoning/function tokens are accounted separately.',
                                                          'Somente resposta visível; raciocínio/funções são contabilizados separadamente.',
                                                      )}
                                            </p>
                                        </div>
                                    </div>
                                )}
                                {m.lifecycle && (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        {m.lifecycle}
                                    </p>
                                )}
                                <a
                                    className="mt-2 inline-block text-xs text-muted-foreground underline"
                                    href={m.documentation}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {t(
                                        'Official model capabilities',
                                        'Capacidades oficiais do modelo',
                                    )}
                                </a>
                            </div>
                        );
                    })}
                    {!options.length && (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Connect to discover supported models available to your account.',
                                'Conecte para descobrir os modelos suportados disponíveis na sua conta.',
                            )}
                        </p>
                    )}
                </fieldset>
                <div className="field-stack">
                    <Label htmlFor={`default-model-${provider}`}>
                        {t('Default model', 'Modelo padrão')}
                    </Label>
                    <select
                        id={`default-model-${provider}`}
                        className="rounded-lg border bg-background p-2 text-sm"
                        value={defaultModel}
                        required
                        onChange={(e) => setDefault(e.target.value)}
                    >
                        <option value="" disabled>
                            {t(
                                'Choose one enabled model',
                                'Escolha um modelo habilitado',
                            )}
                        </option>
                        {models.map((m) => (
                            <option value={m.id} key={m.id}>
                                {m.id}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="field-stack">
                    <Label htmlFor={`provider-limit-${provider}`}>
                        {t(
                            'Workspace provider token limit',
                            'Limite de tokens do provedor no workspace',
                        )}
                    </Label>
                    <Input
                        id={`provider-limit-${provider}`}
                        type="number"
                        min={0}
                        max={100000000}
                        value={tokenLimit}
                        onChange={(e) => setTokenLimit(Number(e.target.value))}
                    />
                    <p className="text-xs text-muted-foreground">
                        {t('Used / reserved', 'Usados / reservados')}:{' '}
                        {credential.budget_used ?? 0} /{' '}
                        {credential.budget_reserved ?? 0}
                    </p>
                </div>
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        className="mt-1"
                        checked={spend}
                        onChange={(e) => setSpend(e.target.checked)}
                    />
                    {t(
                        'Owner authorizes bounded provider spending in this workspace.',
                        'O proprietário autoriza gastos limitados com o provedor neste workspace.',
                    )}
                </label>
                <p className="text-xs leading-5 text-muted-foreground">
                    {t(
                        'Each project has a token budget and atomic reservations. This is not a verified monetary cap. Configure dollar limits on the provider account separately; paid web search is counted.',
                        'Cada projeto possui orçamento de tokens e reservas atômicas. Isto não é um teto monetário verificado. Configure limites em dinheiro na conta do provedor separadamente; a pesquisa web paga é contabilizada.',
                    )}
                </p>
                <Button
                    disabled={busy || !credential.present || !models.length}
                >
                    {busy && <Spinner />}
                    {t('Save models and verify', 'Salvar modelos e verificar')}
                </Button>
            </form>
            {credential.verified_at && credential.spending_enabled && (
                <Button asChild variant="outline">
                    <Link href={`${base(workspace)}/chat`}>
                        {t('Open chat', 'Abrir chat')}
                    </Link>
                </Button>
            )}
        </section>
    );
}
