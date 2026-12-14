import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useT } from '@/platform/i18n';
import FreeCreditSimulator, { type StarterOptions } from './free-simulator';
import { starterProjectPath, validStarterCredits } from './public-starter';

/** Guides the existing approved offer form; does not grant access or perform a payment. */
export default function PublicStarterWizard({
    options,
    project,
    credits,
    onProject,
    onCredits,
    onStepChange,
}: {
    options: StarterOptions;
    project: string;
    credits: string;
    onProject: (value: string) => void;
    onCredits: (value: string) => void;
    onStepChange: (step: number) => void;
}) {
    const t = useT();
    const [step, setStep] = useState(0);
    const changeStep = (next: number) => {
        setStep(next);
        onStepChange(next);
    };
    const selected = options.projects.find((item) => item.id === project);
    const readiness = selected?.readiness;
    const target = starterProjectPath(project);
    const labels = [
        t('Access and destination', 'Acesso e destino'),
        t('Allowed models', 'Modelos permitidos'),
        t('Credits and estimates', 'Créditos e estimativas'),
        t('Review starter offer', 'Revisar oferta inicial'),
    ];
    const canContinue = step !== 2 || !project || validStarterCredits(credits);
    return (
        <div className="space-y-5">
            <ol
                className="grid gap-2 text-sm sm:grid-cols-4"
                aria-label={t(
                    'Public Chat configuration steps',
                    'Etapas da configuração do Chat público',
                )}
            >
                {labels.map((label, index) => (
                    <li key={label}>
                        <button
                            type="button"
                            className="w-full rounded-md border p-2 text-left focus-visible:ring-2"
                            aria-current={step === index ? 'step' : undefined}
                            onClick={() => changeStep(index)}
                        >
                            {index + 1}. {label}
                        </button>
                    </li>
                ))}
            </ol>
            <section hidden={step !== 0} className="space-y-4">
                <h3 className="font-medium">{labels[0]}</h3>
                <p className="text-sm">
                    {t(
                        'Email verification and MFA remain required. Choose only a project explicitly intended for public registrations; other private projects remain inaccessible.',
                        'A verificação de e-mail e o MFA continuam obrigatórios. Escolha apenas um projeto destinado explicitamente a cadastros públicos; os demais projetos privados continuam inacessíveis.',
                    )}
                </p>
                <label className="block space-y-2 text-sm">
                    <span>
                        {t('Default starter plan', 'Plano inicial padrão')}
                    </span>
                    <select
                        className="h-10 w-full rounded-md border bg-background px-3"
                        value={options.default_plan?.id ?? ''}
                        disabled
                        aria-describedby="starter-plan-description"
                    >
                        <option value={options.default_plan?.id ?? ''}>
                            {options.default_plan?.name ?? t('Free', 'Free')}
                        </option>
                    </select>
                </label>
                <p
                    id="starter-plan-description"
                    className="text-sm text-muted-foreground"
                >
                    {t(
                        'This journey uses the existing Free plan. Paid plans and verified payment retain their separate authorization; this wizard cannot mark a plan as paid.',
                        'Esta jornada usa o plano Free existente. Planos pagos e pagamentos verificados mantêm sua autorização separada; este assistente não pode marcar um plano como pago.',
                    )}{' '}
                    <Link href="/operator/plans" className="underline">
                        {t('Manage plans', 'Gerenciar planos')}
                    </Link>
                </p>
                <label className="block space-y-2 text-sm">
                    <span>
                        {t(
                            'Starter workspace and project',
                            'Workspace e projeto iniciais',
                        )}
                    </span>
                    <select
                        name="starter_project"
                        className="h-10 w-full rounded-md border bg-background px-3"
                        value={project}
                        onChange={(event) => onProject(event.target.value)}
                    >
                        <option value="">{t('Disabled', 'Desativada')}</option>
                        {options.projects.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.label}
                            </option>
                        ))}
                    </select>
                </label>
                {options.projects.length === 0 && (
                    <p role="status" className="text-sm">
                        {t(
                            'Prepare a published project in an authorized workspace first.',
                            'Prepare primeiro um projeto publicado em um workspace autorizado.',
                        )}{' '}
                        <Link href="/dashboard" className="underline">
                            {t('Open workspaces', 'Abrir workspaces')}
                        </Link>
                    </p>
                )}
                <p className="text-sm text-muted-foreground">
                    {t(
                        'The landing destination is the selected project. It cannot redirect registrations to an arbitrary URL.',
                        'O destino inicial é o projeto selecionado. Ele não pode redirecionar cadastros para uma URL arbitrária.',
                    )}
                </p>
            </section>
            <section hidden={step !== 1} className="space-y-3">
                <h3 className="font-medium">{labels[1]}</h3>
                <p className="text-sm">
                    {t(
                        'Models come from the published project profile and its verified, enabled provider configuration. Review them using the existing project controls; this wizard never enables a model automatically.',
                        'Os modelos vêm do perfil publicado do projeto e da configuração verificada e habilitada do provedor. Revise-os nos controles existentes do projeto; este assistente nunca habilita um modelo automaticamente.',
                    )}
                </p>
                {readiness?.models.length ? (
                    <ul className="space-y-1 text-sm">
                        {readiness.models.map((model) => (
                            <li key={model.provider + ':' + model.id}>
                                {model.provider} · {model.id}
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p role="status" className="text-warning text-sm">
                        {t(
                            'No ready model is available for this selection.',
                            'Nenhum modelo está pronto para esta seleção.',
                        )}
                    </p>
                )}
                {!!readiness?.blocked_models?.length && (
                    <div
                        role="status"
                        className="text-warning space-y-2 text-sm"
                    >
                        <p>
                            {t(
                                'Some configured models need review and are not offered to new users.',
                                'Alguns modelos configurados precisam de revisão e não são oferecidos a novos usuários.',
                            )}
                        </p>
                        <ul className="space-y-1">
                            {readiness.blocked_models.map((model) => (
                                <li
                                    key={`${model.provider}:${model.id}`}
                                    className="break-words"
                                >
                                    {model.provider} · {model.id}:{' '}
                                    {model.reason ===
                                    'model_rate_review_required'
                                        ? t(
                                              'Published pricing changed. Review this model’s metadata and price.',
                                              'O preço publicado mudou. Revise os metadados e o preço deste modelo.',
                                          )
                                        : model.reason ===
                                            'model_rate_not_effective'
                                          ? t(
                                                'The reviewed price is expired or not yet effective.',
                                                'O preço revisado expirou ou ainda não está vigente.',
                                            )
                                          : model.reason ===
                                              'model_rate_components_missing'
                                            ? t(
                                                  'Required price components are missing.',
                                                  'Faltam componentes obrigatórios do preço.',
                                              )
                                            : t(
                                                  'The model approval or price needs verification.',
                                                  'A aprovação ou o preço do modelo precisa de verificação.',
                                              )}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {target && (
                    <Link href={target} className="text-sm underline">
                        {t(
                            'Review selected project and model settings',
                            'Revisar o projeto e as configurações de modelos',
                        )}
                    </Link>
                )}
            </section>
            <section hidden={step !== 2} className="space-y-4">
                <h3 className="font-medium">{labels[2]}</h3>
                {project && (
                    <label className="block space-y-2 text-sm">
                        <span>
                            {t(
                                'Starter credits per user',
                                'Créditos iniciais por usuário',
                            )}
                        </span>
                        <Input
                            name="starter_credits"
                            type="number"
                            min={1}
                            max={1000000000}
                            required
                            value={credits}
                            onChange={(event) => onCredits(event.target.value)}
                        />
                    </label>
                )}
                {project && step === 2 && (
                    <FreeCreditSimulator
                        project={project}
                        credits={credits}
                        onCredits={onCredits}
                    />
                )}
                <p className="text-sm text-muted-foreground">
                    {t(
                        'The estimate uses configured model rates and explicit token assumptions. It is not a guaranteed number of messages. Enrollment grants the bounded allowance once; it does not purchase credits or make a provider request.',
                        'A estimativa usa as tarifas configuradas e premissas explícitas de tokens. Ela não garante uma quantidade de mensagens. A matrícula concede a franquia limitada uma única vez; ela não compra créditos nem faz solicitações a provedores.',
                    )}
                </p>
            </section>
            <section hidden={step !== 3} className="space-y-3">
                <h3 className="font-medium">{labels[3]}</h3>
                <p className="text-sm">
                    {project
                        ? selected?.label
                        : t(
                              'Public starter Chat will be disabled.',
                              'O Chat inicial público ficará desativado.',
                          )}
                </p>
                {project && (
                    <>
                        <p className="text-sm">
                            {t(
                                'Starter credits per user',
                                'Créditos iniciais por usuário',
                            )}
                            : {credits}
                        </p>
                        <p className="text-sm">
                            {t('Default starter plan', 'Plano inicial padrão')}:{' '}
                            {options.default_plan?.name}
                        </p>
                        <p className="text-sm">
                            {t('Landing destination', 'Destino inicial')}:{' '}
                            {t(
                                'Selected starter project',
                                'Projeto inicial selecionado',
                            )}
                        </p>
                        <p role="status" className="text-sm">
                            {readiness?.state === 'ready'
                                ? t(
                                      'Project and model checks are ready. Saving revalidates the complete configuration.',
                                      'As verificações do projeto e dos modelos estão prontas. Salvar revalida a configuração completa.',
                                  )
                                : t(
                                      'This selection has incomplete readiness checks. Resolve them before advertising immediate Chat access.',
                                      'Esta seleção tem verificações de prontidão incompletas. Resolva-as antes de anunciar acesso imediato ao Chat.',
                                  )}
                        </p>
                    </>
                )}
                {options.paid_offer?.state === 'manual_only' && (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'No public paid-plan checkout is configured for this starter journey. No payment or paid entitlement is inferred.',
                            'Nenhum checkout público de plano pago está configurado nesta jornada inicial. Nenhum pagamento ou direito pago é presumido.',
                        )}
                    </p>
                )}
            </section>
            <div className="flex flex-wrap gap-2">
                {step > 0 && (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => changeStep(step - 1)}
                    >
                        {t('Back', 'Voltar')}
                    </Button>
                )}
                {step < 3 && (
                    <Button
                        type="button"
                        disabled={!canContinue}
                        onClick={() => changeStep(step + 1)}
                    >
                        {t('Continue', 'Continuar')}
                    </Button>
                )}
            </div>
        </div>
    );
}
