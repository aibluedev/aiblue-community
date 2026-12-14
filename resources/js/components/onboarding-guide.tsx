import {
    onboardingSteps,
    type OnboardingAudience,
} from '@/lib/onboarding-guide';
import { useT } from '@/platform/i18n';
import { Link } from '@inertiajs/react';

export default function OnboardingGuide({
    audience,
}: {
    audience: OnboardingAudience;
}) {
    const t = useT();
    const operator = audience === 'operator';
    return (
        <details className="surface rounded-lg border p-4 sm:p-5">
            <summary className="cursor-pointer font-semibold">
                {operator
                    ? t('Operator first-use guide', 'Guia inicial do operador')
                    : t(
                          'Before your first response',
                          'Antes da sua primeira resposta',
                      )}
            </summary>
            <div className="mt-4 space-y-4 text-sm leading-relaxed">
                <p className="text-muted-foreground">
                    {operator
                        ? t(
                              'Review these steps; this is guidance, not a record of completed setup. Opening this guide does not enable spending.',
                              'Revise estas etapas; são orientações, não um registro de configuração concluída. Abrir este guia não habilita gastos.',
                          )
                        : t(
                              'Complete the account step shown above, then open a project you can access. Only send a message when you are ready; this guide sends no request.',
                              'Conclua a etapa da conta indicada acima e abra um projeto ao qual você tenha acesso. Envie uma mensagem somente quando estiver pronto; este guia não envia solicitações.',
                          )}
                </p>
                <ol className="list-decimal space-y-4 pl-5">
                    {onboardingSteps(audience).map((step) => (
                        <li key={step.id} className="space-y-1 pl-1">
                            <Link
                                href={step.href}
                                className="font-medium underline underline-offset-4"
                            >
                                {t(step.title[0], step.title[1])}
                            </Link>
                            <p>{t(step.description[0], step.description[1])}</p>
                        </li>
                    ))}
                </ol>
                <section className="space-y-2 border-t pt-3">
                    <h2 className="font-medium">
                        {t(
                            'Understand project boundaries',
                            'Entenda os limites do projeto',
                        )}
                    </h2>
                    <p>
                        {t(
                            'A starter project uses context published by the operator. A project you are allowed to create has its own instructions and settings. Neither path grants access to other projects.',
                            'Um projeto inicial usa o contexto publicado pelo operador. Um projeto que você tem permissão para criar possui suas próprias instruções e configurações. Nenhum desses caminhos dá acesso a outros projetos.',
                        )}
                    </p>
                    <p>
                        {t(
                            'Check sharing before publishing. Conversation attachments, project knowledge and memory have separate scopes; uploading a file does not automatically publish it as project knowledge.',
                            'Confira o compartilhamento antes de publicar. Anexos de conversas, conhecimento do projeto e memória têm escopos separados; enviar um arquivo não o publica automaticamente como conhecimento do projeto.',
                        )}
                    </p>
                </section>
            </div>
        </details>
    );
}
