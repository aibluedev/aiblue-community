import { Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import FreeCreditSimulator, {
    baselineAssumptions,
    getEstimate,
    type EstimateModel,
    type RatePreview,
    type StarterOptions,
} from '@/credits/free-simulator';
import { useT } from '@/platform/i18n';
import type { Policy } from './economics';

const costFields: Record<string, [string, string, string, string]> = {
    input: [
        'Input',
        'Entrada',
        'New input per million tokens.',
        'Entrada nova por milhão de tokens.',
    ],
    cached_input: [
        'Cache hits',
        'Leitura do cache',
        'Reused input per million tokens.',
        'Entrada reaproveitada por milhão de tokens.',
    ],
    output: [
        'Output',
        'Saída',
        'Generated output per million tokens, including reasoning.',
        'Saída gerada por milhão de tokens, incluindo raciocínio.',
    ],
    cache_write_5m: [
        '5-minute cache write',
        'Gravação em cache por 5 minutos',
        'Price per million tokens stored for 5 minutes.',
        'Preço por milhão de tokens gravados por 5 minutos.',
    ],
    cache_write_1h: [
        '1-hour cache write',
        'Gravação em cache por 1 hora',
        'Price per million tokens stored for one hour.',
        'Preço por milhão de tokens gravados por uma hora.',
    ],
    cache_write_unknown: [
        'Unspecified cache duration',
        'Duração de cache não informada',
        'Leave blank if there is no verified rate for a receipt with unknown duration.',
        'Deixe em branco se não houver tarifa verificada para um recibo sem duração.',
    ],
    web_search_call: [
        'Native search',
        'Busca nativa',
        'Fee per 1,000 billable calls. Include this only for the enabled tool.',
        'Tarifa por 1.000 chamadas faturáveis da ferramenta habilitada.',
    ],
    x_posts_fetched: [
        'X posts',
        'Publicações do X',
        'Price per 1,000 fetched posts.',
        'Preço por 1.000 publicações obtidas.',
    ],
    x_users_fetched: [
        'X profiles',
        'Perfis do X',
        'Price per 1,000 fetched profiles.',
        'Preço por 1.000 perfis obtidos.',
    ],
};

const blank = () => ({
    currency: 'USD',
    service_tier: 'standard',
    input_ceiling: '',
    effective_from: new Date().toISOString().slice(0, 16),
    effective_until: new Date(Date.now() + 30 * 86400000)
        .toISOString()
        .slice(0, 16),
});

function modelKey(model: EstimateModel) {
    return `${model.provider}:${model.api}:${model.id}`;
}

export default function PricingWizard({
    options,
    sources,
    policies,
}: {
    options: StarterOptions;
    sources: Record<string, string>;
    policies: Policy[];
}) {
    const t = useT();
    const steps = [
        t('Models', 'Modelos'),
        t('Costs', 'Custos'),
        t('Free plan simulator', 'Simulador Free'),
        t('Activate', 'Ativar'),
    ];
    const [step, setStep] = useState(0);
    const heading = useRef<HTMLHeadingElement>(null);
    const [project, setProject] = useState(options.selection ?? '');
    const [credits, setCredits] = useState(String(options.credits ?? 100));
    const [models, setModels] = useState<EstimateModel[]>([]);
    const [loading, setLoading] = useState(Boolean(options.selection));
    const [discoveryFailed, setDiscoveryFailed] = useState(false);
    const [provider, setProvider] = useState('');
    const [apiName, setApiName] = useState('');
    const [selected, setSelected] = useState('');
    const [terms, setTerms] = useState(blank);
    const [prices, setPrices] = useState<Record<string, string>>({});
    const [verified, setVerified] = useState(false);
    const [publication, setPublication] = useState(false);
    const [saved, setSaved] = useState(false);
    const [previewPolicy, setPreviewPolicy] = useState('');
    const [publishing, setPublishing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const model = models.find((value) => modelKey(value) === selected);

    useEffect(() => {
        if (!project) return;
        const controller = new AbortController();
        getEstimate(project, '0', baselineAssumptions, controller.signal)
            .then((data) => {
                setModels(data.models);
                setLoading(false);
            })
            .catch(() => {
                if (controller.signal.aborted) return;
                setDiscoveryFailed(true);
                setLoading(false);
            });
        return () => controller.abort();
    }, [project]);

    useEffect(() => {
        if (step !== 0) heading.current?.focus();
    }, [step]);

    const providers = [...new Set(models.map((item) => item.provider))];
    const apis = [
        ...new Set(
            models
                .filter((item) => item.provider === provider)
                .map((item) => item.api),
        ),
    ];
    const candidates = models.filter(
        (item) => item.provider === provider && item.api === apiName,
    );
    const fields = ['input', 'cached_input', 'output'];
    if (model?.provider === 'anthropic')
        fields.push('cache_write_5m', 'cache_write_1h', 'cache_write_unknown');
    if (model?.web_search) {
        fields.push('web_search_call');
        if (model.provider === 'xai')
            fields.push('x_posts_fetched', 'x_users_fetched');
    }
    const validPrice = (value?: string) =>
        typeof value === 'string' && /^\d{1,12}(\.\d{1,9})?$/.test(value);
    const ready =
        model &&
        verified &&
        fields
            .filter((field) => field !== 'cache_write_unknown')
            .every((field) => validPrice(prices[field])) &&
        /^[A-Z]{3}$/.test(terms.currency) &&
        Number(terms.input_ceiling) > 0 &&
        terms.effective_from < terms.effective_until;
    const select = 'h-10 w-full rounded-md border bg-background px-3';
    const workspace = project.split('/').slice(0, 2).join('/workspaces/');

    const eligiblePolicies = policies.filter(
        (policy) =>
            policy.currency === terms.currency &&
            policy.debit_enabled &&
            policy.account_scope === 'workspace' &&
            !policy.waive_free &&
            policy.kind !== 'licensed_hosted' &&
            Date.parse(policy.effective_from) <= Date.now() &&
            Date.now() < Date.parse(policy.effective_until),
    );
    const draft: RatePreview | undefined =
        model && eligiblePolicies.some((policy) => policy.id === previewPolicy)
            ? {
                  ...terms,
                  effective_from: `${terms.effective_from}Z`,
                  effective_until: `${terms.effective_until}Z`,
                  policy_id: previewPolicy,
                  provider: model.provider,
                  api: model.api,
                  model: model.id,
                  prices,
              }
            : undefined;
    const draftQuery = new URLSearchParams({
        draft_project: project,
        draft_credits: credits,
    });

    function resetModel() {
        setSelected('');
        setPrices({});
        setVerified(false);
        setPublication(false);
        setSaved(false);
        setPreviewPolicy('');
        setErrors({});
    }

    function publish() {
        if (!model || !ready || !publication) return;
        router.post(
            '/operator/credit-economics/guided-rate',
            {
                ...terms,
                effective_from: `${terms.effective_from}Z`,
                effective_until: `${terms.effective_until}Z`,
                project,
                provider: model.provider,
                api: model.api,
                model: model.id,
                prices,
                source_verified: verified,
                confirm_publication: publication,
            },
            {
                preserveScroll: true,
                onStart: () => setPublishing(true),
                onSuccess: () => setSaved(true),
                onError: setErrors,
                onFinish: () => setPublishing(false),
            },
        );
    }

    return (
        <section
            id="pricing-wizard"
            className="surface min-w-0 space-y-5 p-4 sm:p-6"
        >
            <ol
                aria-label={t(
                    'Pricing setup steps',
                    'Etapas da configuração de preços',
                )}
                className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4"
            >
                {steps.map((name, index) => (
                    <li
                        key={name}
                        aria-current={step === index ? 'step' : undefined}
                        className={
                            step === index
                                ? 'rounded-md border border-primary p-2 font-semibold'
                                : 'rounded-md border p-2 text-muted-foreground'
                        }
                    >
                        {index + 1}. {name}
                    </li>
                ))}
            </ol>
            <h2 ref={heading} tabIndex={-1} className="text-xl font-semibold">
                {steps[step]}
            </h2>
            {step === 0 && (
                <div className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Choose a starter project and a model already enabled for its published Chat profile.',
                            'Escolha um projeto inicial e um modelo habilitado no perfil publicado do Chat.',
                        )}
                    </p>
                    <label className="block space-y-2 text-sm">
                        <span>{t('Starter project', 'Projeto inicial')}</span>
                        <select
                            className={select}
                            value={project}
                            onChange={(e) => {
                                setProject(e.target.value);
                                setModels([]);
                                setProvider('');
                                setApiName('');
                                setLoading(Boolean(e.target.value));
                                setDiscoveryFailed(false);
                                resetModel();
                            }}
                        >
                            <option value="">
                                {t(
                                    'Select a workspace project',
                                    'Selecione um projeto do workspace',
                                )}
                            </option>
                            {options.projects.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    {(loading ||
                        discoveryFailed ||
                        (project && models.length === 0)) && (
                        <p
                            role="status"
                            className="text-sm text-muted-foreground"
                        >
                            {loading
                                ? t(
                                      'Looking up enabled models…',
                                      'Buscando modelos habilitados…',
                                  )
                                : discoveryFailed
                                  ? t(
                                        'Model lookup failed. Recheck project access.',
                                        'A consulta falhou. Verifique o acesso ao projeto.',
                                    )
                                  : t(
                                        'Enable a verified provider and publish a Chat profile with a model first.',
                                        'Habilite um provedor verificado e publique um perfil de Chat com um modelo.',
                                    )}
                        </p>
                    )}
                    {project && models.length === 0 && !loading && (
                        <Link
                            href={`/tenants/${workspace}/integrations`}
                            className="text-sm underline"
                        >
                            {t(
                                'Configure workspace providers and models',
                                'Configurar provedores e modelos do workspace',
                            )}
                        </Link>
                    )}
                    <div className="grid gap-3 sm:grid-cols-3">
                        <label className="space-y-2 text-sm">
                            <span>{t('Provider', 'Provedor')}</span>
                            <select
                                className={select}
                                value={provider}
                                onChange={(e) => {
                                    setProvider(e.target.value);
                                    setApiName('');
                                    resetModel();
                                }}
                                disabled={!providers.length}
                            >
                                <option value="">
                                    {t('Select', 'Selecione')}
                                </option>
                                {providers.map((item) => (
                                    <option key={item}>{item}</option>
                                ))}
                            </select>
                        </label>
                        <label className="space-y-2 text-sm">
                            <span>{t('Exact API', 'API exata')}</span>
                            <select
                                className={select}
                                value={apiName}
                                onChange={(e) => {
                                    setApiName(e.target.value);
                                    resetModel();
                                }}
                                disabled={!apis.length}
                            >
                                <option value="">
                                    {t('Select', 'Selecione')}
                                </option>
                                {apis.map((item) => (
                                    <option key={item}>{item}</option>
                                ))}
                            </select>
                        </label>
                        <label className="space-y-2 text-sm">
                            <span>
                                {t('Authorized model', 'Modelo autorizado')}
                            </span>
                            <select
                                className={select}
                                value={selected}
                                onChange={(e) => {
                                    resetModel();
                                    const item = candidates.find(
                                        (candidate) =>
                                            modelKey(candidate) ===
                                            e.target.value,
                                    );
                                    setSelected(e.target.value);
                                    setTerms({
                                        ...blank(),
                                        input_ceiling:
                                            item?.context_tokens?.toString() ??
                                            '',
                                    });
                                }}
                                disabled={!candidates.length}
                            >
                                <option value="">
                                    {t('Select', 'Selecione')}
                                </option>
                                {candidates.map((item) => (
                                    <option
                                        key={modelKey(item)}
                                        value={modelKey(item)}
                                    >
                                        {item.id}
                                    </option>
                                ))}
                            </select>
                        </label>
                    </div>
                    {model && (
                        <div className="space-y-2 rounded-lg border p-3 text-sm">
                            <p>
                                {t('Capabilities', 'Capacidades')} ·{' '}
                                {t('Text chat', 'Chat de texto')}
                                {model.tools
                                    ? ` · ${t('Tools', 'Ferramentas')}`
                                    : ''}
                                {model.web_search
                                    ? ` · ${t('Native search', 'Busca nativa')}`
                                    : ''}
                            </p>
                            <p>
                                {t(
                                    'Context / output token limits',
                                    'Limites de contexto / saída em tokens',
                                )}{' '}
                                ·{' '}
                                {model.context_tokens ??
                                    t('Not available', 'Indisponível')}{' '}
                                /{' '}
                                {model.max_output_tokens ??
                                    t('Not available', 'Indisponível')}
                            </p>
                            <a
                                href={sources[model.provider]}
                                target="_blank"
                                rel="noreferrer"
                                className="underline"
                            >
                                {t(
                                    'Open official provider pricing',
                                    'Abrir tabela oficial do provedor',
                                )}
                            </a>
                        </div>
                    )}
                </div>
            )}
            {step === 1 && model && (
                <div className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Copy the official prices for this model, service tier and currency. Blank means unknown. Enter zero only when the provider explicitly confirms a zero rate.',
                            'Copie as tarifas oficiais para este modelo, nível de serviço e moeda. Vazio significa desconhecido. Digite zero apenas com confirmação explícita do provedor.',
                        )}
                    </p>
                    <a
                        href={sources[model.provider]}
                        target="_blank"
                        rel="noreferrer"
                        className="text-sm underline"
                    >
                        {t(
                            'Official provider pricing',
                            'Tabela oficial do provedor',
                        )}
                    </a>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {fields.map((field) => {
                            const [en, pt, helpEn, helpPt] = costFields[field];
                            return (
                                <label
                                    key={field}
                                    className="space-y-1 text-sm"
                                >
                                    <span className="font-medium">
                                        {t(en, pt)}
                                    </span>
                                    <Input
                                        inputMode="decimal"
                                        maxLength={22}
                                        value={prices[field] ?? ''}
                                        onChange={(e) => {
                                            setPrices({
                                                ...prices,
                                                [field]: e.target.value.replace(
                                                    ',',
                                                    '.',
                                                ),
                                            });
                                            setVerified(false);
                                        }}
                                    />
                                    <span className="block text-xs text-muted-foreground">
                                        {t(helpEn, helpPt)}
                                    </span>
                                </label>
                            );
                        })}
                        <label className="space-y-1 text-sm">
                            <span>{t('Rate currency', 'Moeda da tarifa')}</span>
                            <Input
                                maxLength={3}
                                value={terms.currency}
                                onChange={(e) => {
                                    setTerms({
                                        ...terms,
                                        currency: e.target.value.toUpperCase(),
                                    });
                                    setVerified(false);
                                }}
                            />
                            <span className="block text-xs text-muted-foreground">
                                {t(
                                    'Use the provider’s currency. No conversion is applied.',
                                    'Use a moeda do provedor. O sistema não converte valores.',
                                )}
                            </span>
                        </label>
                        <label className="space-y-1 text-sm">
                            <span>
                                {t(
                                    'Maximum covered input tokens',
                                    'Máximo de tokens de entrada cobertos',
                                )}
                            </span>
                            <Input
                                type="number"
                                value={terms.input_ceiling}
                                onChange={(e) => {
                                    setTerms({
                                        ...terms,
                                        input_ceiling: e.target.value,
                                    });
                                    setVerified(false);
                                }}
                            />
                            <span className="block text-xs text-muted-foreground">
                                {t(
                                    'Use the pricing tier’s upper bound when it is lower than the model context.',
                                    'Use o limite da faixa de preço quando ele for menor que o contexto do modelo.',
                                )}
                            </span>
                        </label>
                        <label className="space-y-1 text-sm">
                            <span>
                                {t(
                                    'Provider service tier',
                                    'Nível de serviço do provedor',
                                )}
                            </span>
                            <select
                                className={select}
                                value={terms.service_tier}
                                onChange={(e) => {
                                    setTerms({
                                        ...terms,
                                        service_tier: e.target.value,
                                    });
                                    setVerified(false);
                                }}
                            >
                                {[
                                    'standard',
                                    'default',
                                    'priority',
                                    'flex',
                                    'auto',
                                ].map((value) => (
                                    <option key={value}>{value}</option>
                                ))}
                            </select>
                            <span className="block text-xs text-muted-foreground">
                                {t(
                                    'Match the tier listed with the official price.',
                                    'Use o mesmo nível que consta na tabela oficial.',
                                )}
                            </span>
                        </label>
                        <label className="space-y-1 text-sm">
                            <span>
                                {t(
                                    'Effective from / UTC',
                                    'Vigente a partir de / UTC',
                                )}
                            </span>
                            <Input
                                type="datetime-local"
                                value={terms.effective_from}
                                onChange={(e) => {
                                    setTerms({
                                        ...terms,
                                        effective_from: e.target.value,
                                    });
                                    setVerified(false);
                                }}
                            />
                        </label>
                        <label className="space-y-1 text-sm">
                            <span>
                                {t(
                                    'Review or expire at / UTC',
                                    'Revisar ou encerrar em / UTC',
                                )}
                            </span>
                            <Input
                                type="datetime-local"
                                value={terms.effective_until}
                                onChange={(e) => {
                                    setTerms({
                                        ...terms,
                                        effective_until: e.target.value,
                                    });
                                    setVerified(false);
                                }}
                            />
                        </label>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'The guided setup prices text Chat. Transcription, embeddings and other rate versions are in Advanced Configuration.',
                            'O assistente precifica o Chat de texto. Transcrição, embeddings e outras versões ficam na Configuração avançada.',
                        )}
                    </p>
                    <label className="flex items-start gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={verified}
                            onChange={(e) => setVerified(e.target.checked)}
                        />
                        <span>
                            {t(
                                'I verified these prices against the official source for this exact model and tier. Publication records my approval time.',
                                'Conferi os preços na fonte oficial para o modelo e nível exatos. A publicação registra o horário da minha aprovação.',
                            )}
                        </span>
                    </label>
                </div>
            )}
            {step === 2 && (
                <div className="space-y-3">
                    <label className="block max-w-xs space-y-1 text-sm">
                        <span>
                            {t(
                                'Credits per Free user',
                                'Créditos por usuário Free',
                            )}
                        </span>
                        <Input
                            type="number"
                            min={0}
                            max={1000000000}
                            value={credits}
                            onChange={(e) => setCredits(e.target.value)}
                        />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>
                            {t(
                                'Pricing policy for this simulation',
                                'Política de preços para esta simulação',
                            )}
                        </span>
                        <select
                            className={select}
                            value={previewPolicy}
                            onChange={(e) => setPreviewPolicy(e.target.value)}
                        >
                            <option value="">
                                {t(
                                    'Current workspace binding',
                                    'Vínculo atual do workspace',
                                )}
                            </option>
                            {eligiblePolicies.map((policy) => (
                                <option key={policy.id} value={policy.id}>
                                    {policy.name} · v{policy.version}
                                </option>
                            ))}
                        </select>
                    </label>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Select an existing policy to test your draft rate without saving or binding it.',
                            'Selecione uma política existente para testar a tarifa em rascunho sem salvar nem vincular.',
                        )}
                    </p>
                    {eligiblePolicies.length === 0 && (
                        <a
                            href="#advanced-configuration"
                            className="text-sm underline"
                        >
                            {t(
                                'Set up a bounded pricing policy in Advanced Configuration.',
                                'Configure uma política com limites na Configuração avançada.',
                            )}
                        </a>
                    )}
                    <FreeCreditSimulator
                        project={project}
                        credits={credits}
                        onCredits={setCredits}
                        draft={draft}
                    />
                </div>
            )}
            {step === 3 && (
                <div className="space-y-4">
                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="font-semibold">
                                {t('Project', 'Projeto')}
                            </dt>
                            <dd>
                                {
                                    options.projects.find(
                                        (item) => item.id === project,
                                    )?.label
                                }
                            </dd>
                        </div>
                        <div>
                            <dt className="font-semibold">
                                {t(
                                    'Exact model and API',
                                    'Modelo e API exatos',
                                )}
                            </dt>
                            <dd className="break-words">
                                {model?.id} · {model?.api}
                            </dd>
                        </div>
                        <div>
                            <dt className="font-semibold">
                                {t('Starter allowance', 'Franquia inicial')}
                            </dt>
                            <dd>
                                {credits} {t('credits', 'créditos')}
                            </dd>
                        </div>
                        <div>
                            <dt className="font-semibold">
                                {t('Current registration', 'Cadastro atual')}
                            </dt>
                            <dd>
                                {options.registration === 'verified'
                                    ? t(
                                          'Email-verified public registration',
                                          'Cadastro público com verificação de e-mail',
                                      )
                                    : options.registration === 'approval'
                                      ? t(
                                            'Administrator approval',
                                            'Aprovação administrativa',
                                        )
                                      : t('Invitation only', 'Somente convite')}
                            </dd>
                        </div>
                        <div>
                            <dt className="font-semibold">
                                {t('Currency and dates', 'Moeda e vigência')}
                            </dt>
                            <dd>
                                {terms.currency} · {terms.effective_from} →{' '}
                                {terms.effective_until} UTC
                            </dd>
                        </div>
                    </dl>
                    <dl className="grid gap-2 rounded-lg border p-3 text-sm sm:grid-cols-2">
                        {fields.map((field) => (
                            <div key={field}>
                                <dt>
                                    {t(
                                        costFields[field][0],
                                        costFields[field][1],
                                    )}
                                </dt>
                                <dd>
                                    {prices[field]
                                        ? `${terms.currency} ${prices[field]}`
                                        : t('Unknown', 'Desconhecido')}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'BYOK uses the operator’s provider account. A hosted charge requires a separately authorized managed policy. Publishing the rate leaves registration, subscriptions and workspace bindings unchanged.',
                            'BYOK usa a conta do provedor do operador. Cobrança hospedada exige uma política gerenciada com autorização própria. A publicação da tarifa mantém cadastro, assinaturas e vínculos como estão.',
                        )}
                    </p>
                    <label className="flex items-start gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={publication}
                            onChange={(e) => setPublication(e.target.checked)}
                        />
                        <span>
                            {t(
                                'I approve publishing this immutable rate version.',
                                'Aprovo a publicação desta versão imutável da tarifa.',
                            )}
                        </span>
                    </label>
                    <Button
                        type="button"
                        disabled={!ready || !publication || publishing || saved}
                        onClick={publish}
                    >
                        {t(
                            'Publish verified rate',
                            'Publicar tarifa verificada',
                        )}
                    </Button>
                    {saved && (
                        <p role="status">
                            {t(
                                'Rate version published.',
                                'Versão da tarifa publicada.',
                            )}
                        </p>
                    )}
                    {Object.entries(errors).length > 0 && (
                        <div role="alert" className="text-sm text-destructive">
                            {Object.entries(errors).map(([key, message]) => (
                                <p key={key}>{t(message)}</p>
                            ))}
                        </div>
                    )}
                    <ol className="list-decimal space-y-2 ps-5 text-sm">
                        <li>
                            <a
                                href="#advanced-configuration"
                                className="underline"
                            >
                                {t(
                                    'Create or review a bounded pricing policy in Advanced Configuration.',
                                    'Crie ou revise uma política de preços com limites na Configuração avançada.',
                                )}
                            </a>
                        </li>
                        <li>
                            <Link
                                href={`/tenants/${workspace}/administration/credit-economics`}
                                className="underline"
                            >
                                {t(
                                    'Confirm and bind the policy to the chosen workspace.',
                                    'Confirme e vincule a política ao workspace escolhido.',
                                )}
                            </Link>
                        </li>
                        <li>
                            <Link
                                href={`/operator/user-policy?${draftQuery}#public-chat`}
                                className="underline"
                            >
                                {t(
                                    'Review the registration policy and save the selected project and Free allowance.',
                                    'Revise a política de cadastro e salve o projeto e a franquia Free.',
                                )}
                            </Link>
                        </li>
                    </ol>
                </div>
            )}
            <div className="flex flex-wrap gap-2">
                {step > 0 && (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => setStep(step - 1)}
                    >
                        {t('Back', 'Voltar')}
                    </Button>
                )}
                {step < 3 && (
                    <Button
                        type="button"
                        disabled={
                            (step === 0 && !model) || (step === 1 && !ready)
                        }
                        onClick={() => setStep(step + 1)}
                    >
                        {t('Continue', 'Continuar')}
                    </Button>
                )}
            </div>
        </section>
    );
}
