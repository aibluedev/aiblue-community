export type OnboardingAudience = 'operator' | 'user';
export type OnboardingStep = {
    id: string;
    href: string;
    title: readonly [string, string];
    description: readonly [string, string];
};

// Navigation only. Existing server routes retain every authorization and write guard.
const steps: Record<OnboardingAudience, readonly OnboardingStep[]> = {
    operator: [
        {
            id: 'security',
            href: '/settings/security',
            title: [
                'Protect the operator account',
                'Proteja a conta do operador',
            ],
            description: [
                'Complete email verification and MFA, and store recovery codes safely. Follow the signed installation guide; email delivery and approval requirements still apply.',
                'Conclua a verificação de e-mail e o MFA e guarde os códigos de recuperação com segurança. Siga o guia da instalação assinada; as exigências de entrega de e-mail e aprovação continuam valendo.',
            ],
        },
        {
            id: 'branding',
            href: '/operator/installation',
            title: [
                'Review installation identity and branding',
                'Revise a identidade e a marca da instalação',
            ],
            description: [
                'Review the installation settings before inviting people. Branding does not change tenant permissions or commercial rights.',
                'Revise as configurações da instalação antes de convidar pessoas. A marca não altera permissões de tenants nem direitos comerciais.',
            ],
        },
        {
            id: 'models',
            href: '/dashboard',
            title: [
                'Prepare an authorized workspace and model',
                'Prepare um workspace e um modelo autorizados',
            ],
            description: [
                'Open an authorized workspace, then its integrations. Verify a provider credential, review available models and explicitly configure spending and limits before publishing a starter project.',
                'Abra um workspace autorizado e depois suas integrações. Verifique uma credencial de provedor, revise os modelos disponíveis e configure explicitamente gastos e limites antes de publicar um projeto inicial.',
            ],
        },
        {
            id: 'economics',
            href: '/operator/credit-economics',
            title: [
                'Review rates, units and budgets',
                'Revise tarifas, unidades e orçamentos',
            ],
            description: [
                'Use the existing Free plan simulator to review assumptions and model-specific rates. A credit balance is not a fixed number of messages; configuring a rate does not itself authorize provider spending.',
                'Use o simulador Free existente para revisar premissas e tarifas por modelo. Um saldo de créditos não equivale a um número fixo de mensagens; configurar uma tarifa não autoriza, por si só, gastos no provedor.',
            ],
        },
        {
            id: 'access',
            href: '/operator/user-policy',
            title: [
                'Review registration and starter access',
                'Revise o cadastro e o acesso inicial',
            ],
            description: [
                'Choose the existing registration or invitation policy and explicitly select any starter project and allowance. This guide grants no role, project access, credits or license.',
                'Escolha a política existente de cadastro ou convite e selecione explicitamente um eventual projeto inicial e sua franquia. Este guia não concede função, acesso a projeto, créditos ou licença.',
            ],
        },
    ],
    user: [
        {
            id: 'workspace',
            href: '/dashboard',
            title: [
                'Find your authorized workspace and project',
                'Encontre seu workspace e projeto autorizados',
            ],
            description: [
                'An organization (tenant) contains workspaces; projects organize conversations and content within them. Accept an invitation or ask the administrator if no project is available.',
                'Uma organização (tenant) contém workspaces; os projetos organizam conversas e conteúdo dentro deles. Aceite um convite ou peça acesso ao administrador se nenhum projeto estiver disponível.',
            ],
        },
        {
            id: 'usage',
            href: '/settings/usage',
            title: [
                'Check your allowance before sending',
                'Confira sua franquia antes de enviar',
            ],
            description: [
                'Review the available balance, usage and applicable limits. Consumption depends on the model, input, output and tools; credits do not promise a fixed number of responses. Ask the administrator when the model, pricing or allowance is unavailable.',
                'Revise o saldo disponível, o consumo e os limites aplicáveis. O consumo depende do modelo, da entrada, da saída e das ferramentas; créditos não prometem um número fixo de respostas. Procure o administrador quando o modelo, a tarifa ou a franquia estiver indisponível.',
            ],
        },
    ],
};

export function onboardingSteps(
    audience: OnboardingAudience,
): readonly OnboardingStep[] {
    return audience === 'operator' ? steps.operator : steps.user;
}
